<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class BookDesignApi extends Api
{
    public function __construct(private readonly CatalogueGrants $grants, private readonly PdfTemplates $templates,
        private readonly CoverSources $sources, private readonly PdfWorker $worker, private readonly Repository $cache) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        Input::fields($query, []);
        if (!$this->grants->hasAny($actor)) throw new ApiError('permission_denied',403);
        if ($method === 'POST') return $this->preview($actor, $body);
        Input::fields($body, []);
        return $this->response(['templates' => $this->templates->catalogue(), 'defaults' => PdfTemplates::style([])]);
    }

    private function preview(User $actor, array $body): JsonResponse
    {
        Input::fields($body, ['title','template','style','cover','catalogueId','period','number','label'], ['title','template','cover']);
        $cover = CoverSources::normalize($body['cover']);
        if ($cover['layout'] === 'none') Input::bad('cover');
        $book = isset($body['catalogueId']) ? (int) Input::id($body['catalogueId'], 'catalogueId') : null;
        if (!$actor->isAdmin()) {
            if (!$book) throw new ApiError('permission_denied',403);
            $rights = $this->grants->requireDraft($actor,$book);
            if (!$rights['edit'] && !$rights['publish']) throw new ApiError('permission_denied',403);
        }
        $metadata = ['title' => trim(Input::text($body['title'],'title',200)), 'style' => PdfTemplates::style($body['style'] ?? [])];
        if (isset($body['label'])) {
            $label = trim(Input::text($body['label'],'label',150,true));
            $metadata['number'] = Input::integer($body['number'] ?? 1,'number');
            if ($label !== '') $metadata['issue'] = ['label'=>$label.' · 第'.$metadata['number'].'版'];
        } elseif (isset($body['period'])) {
            $period = Input::text($body['period'], 'period', 7);
            if (!preg_match('/^([0-9]{4})-(0[1-9]|1[0-2])$/D', $period, $parts)) Input::bad('period');
            $metadata['issue'] = ['period' => $period, 'label' => $parts[1].' 年 '.((int) $parts[2]).' 月号'];
        } elseif (isset($body['number'])) {
            $metadata['number'] = Input::integer($body['number'], 'number');
        }
        $template = $this->templates->freeze($body['template']);
        $slot = 'local-ext:wiki:cover-preview:'.$actor->id;
        if (!$this->cache->add($slot.':busy', true, 30)) throw new ApiError('cover_preview_busy', 429, meta: ['retryAfter'=>2]);
        try {
            // A draft for a future period can show today's public board, never a private archive.
            $sample = in_array($cover['source'], ['current','monthly'], true);
            if ($sample) {
                $cover['source'] = 'current';
                $cover = $this->sources->capture($actor, $cover, $book, null);
            }
            $cover = $this->sources->freeze($actor, $cover, $book);
            $digest = hash('sha256', $template['source'].Input::json([$metadata, $cover['layout'], $cover['image']['sha256'] ?? null]));
            // At most the most recent proof per user is cached. Reauthorize the source before every hit.
            $cached = $this->cache->get($slot);
            if (($cached['digest'] ?? null) === $digest) {
                return $this->response(['png' => $cached['png'], 'sample' => $sample]);
            }
            if (!$this->cache->add($slot.':time', true, 2)) throw new ApiError('cover_preview_busy', 429, meta: ['retryAfter'=>2]);
            $file = isset($cover['assetId']) ? $this->sources->open($actor, $cover['assetId'], $book) : null;
            try {
                $png = $this->worker->coverProof($metadata, $cover, $file);
            } finally {
                if ($file && is_resource($file[1])) fclose($file[1]);
            }
            if (strlen($png) < 900000) $this->cache->put($slot, compact('digest', 'png'), 900);
            return $this->response(compact('png', 'sample'));
        } finally {
            $this->cache->forget($slot.':busy');
        }
    }
}

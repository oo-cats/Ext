<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\Attachments;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class BangumiApi extends Api
{
    public function __construct(private readonly Bangumi $bangumi, private readonly Preview $preview,
        private readonly SearchTerms $terms, private readonly Attachments $files,
        private readonly References $references, private readonly Repository $cache) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        $action = $route['action'];
        $allowed = ['q', 'kind', ...Preview::CONTEXT, 'title', 'content'];
        if ($action === 'apply') {
            array_push($allowed, 'selection', 'cite', 'bookOnly', 'expectedCover', 'requestId', ...Bibliography::FIELDS);
        } elseif ($action === 'search') {
            $allowed[] = 'page';
        }
        Input::fields($body, $allowed, ['q', 'kind']);
        $context = $this->preview->context($actor, $body);
        ['category' => $category, 'type' => $type] = $context;
        $q = trim(Input::text($body['q'], 'q', 300));
        $kind = $body['kind'];
        if (!in_array($kind, ['subject', 'character'], true)) {
            Input::bad('kind');
        }
        if ($action === 'search') {
            $keyword = Input::text($q, 'q', 100);
            return $this->response($this->bangumi->search($kind, $keyword,
                Input::integer($body['page'] ?? 0, 'page', 0, 19), (string) $actor->id));
        }
        $source = Bangumi::parseLookup($q, $kind);
        if ($source === null) Input::bad('q', 'bangumi_invalid_source');
        $content = Input::text($body['content'] ?? '', 'content', 63000, true);
        $values = Metadata::read($content) ?? [];
        Input::fields($values, Metadata::FIELDS);
        $record = $this->bangumi->detail($source, (string) $actor->id);
        $proposal = Bangumi::proposal($source['kind'], $record);
        $title = Input::text($body['title'] ?? '', 'title', 200, true);
        if ($action === 'apply') {
            $import = new BangumiImport($proposal, $type, $content, $values, $title, $body);
            if (!isset($body['expectedCover'])) {
                if (empty($body['bookOnly'])) $this->preview->image($actor, $context, Metadata::image($values));
                return $this->response($import->draft());
            }

            return $this->withCover($actor, $import, $body, $proposal['item']);
        }
        $title = trim($title);
        $patch = $proposal['patch'];
        $display = $this->changes($values, $patch, $type, $title === '' ? $proposal['item']['title'] : $title);

        $primary = array_column(KeywordTags::read(['tags' => $proposal['metaTags']]), null, 'key');
        $alternative = array_column(KeywordTags::read(['tags' => $proposal['userTags']]), null, 'key');
        $scope = WikiPost::browsableDiscussions($actor);
        if ($category !== null) {
            $scope->whereHas('tags', static fn ($tags) => $tags->where('tags.id', $category['id']));
        }
        $known = $this->terms->existingTags($scope, array_keys($alternative));

        return $this->response(['item' => $proposal['item'], 'url' => 'https://bgm.tv/'.$source['kind'].'/'.$source['id'], 'patch' => $patch,
            'changes' => $display, 'referenceSummary' => $proposal['referenceSummary'],
            'currentImage' => Metadata::image($values), 'requestId' => (string) Str::uuid(), 'canUpload' => $actor->hasPermission('local-ext.attachments.uploadImage'),
            'suggestedTags' => array_values($primary), 'otherTags' => array_values(array_intersect_key($alternative, $known))]);
    }

    private function withCover(User $actor, BangumiImport $import, array $body, array $item): JsonResponse
    {
        self::authorize($actor, 'attachments.uploadImage');
        if (!is_string($body['expectedCover'])) Input::bad('expectedCover');
        if ($item['cover'] === null || $item['cover'] !== $body['expectedCover']) {
            throw new ApiError('bangumi_cover_changed');
        }
        // Retry only this preview, never infer file identity from a CDN URL alone.
        $key = 'local-ext:wiki:bgm:retry:'.hash('sha256', Input::json([
            $actor->id, $item['kind'], $item['id'], $item['cover'], Input::requestId($body['requestId'] ?? null),
        ]));
        $file = $this->cache->get($key);
        if ($file && $this->references->canUseImage($file['id'], (int) $actor->id, null)) {
            return $this->response($import->draft($file['id']) + ['file' => $file]);
        }

        // Check the exact serialized length, YAML comments and citation capacity before saving.
        // This ID is used for the dry run only. Never substitute text in the author's Markdown.
        $import->draft(bin2hex(random_bytes(16)));
        try {
            $stream = $this->bangumi->cover($item['cover'], (string) $actor->id);
            $name = $item['title'] ?: $item['kind'].'-'.$item['id'];
            $file = $this->files->importImage($stream, (int) $actor->id, $name, 'Bangumi');
        } catch (ApiError $error) {
            throw new ApiError($error->reason, $error->status, $error->pointer, $error->meta + ['stage' => 'cover']);
        } catch (ValidationException $error) {
            throw new ApiError('bangumi_cover_invalid', 422, meta: ['stage' => 'cover', 'detail' => $error->getMessage()]);
        }
        try {
            $this->cache->put($key, $file, 90);
            return $this->response($import->draft($file['id']) + ['file' => $file]);
        } catch (ApiError|ValidationException) {
            throw new ApiError('bangumi_cover_saved', meta: ['file' => $file]);
        }
    }

    private function changes(array $values, array $patch, array $type, string $title): array
    {
        $schema = $type['fieldSchema'];
        $after = Preview::merge($values, $patch, $schema, $title);
        $before = $values['extra'] ?? [];
        $afterExtra = $after['extra'] ?? [];
        $added = [];
        $changed = [];
        $kept = [];
        foreach ($patch['extra'] as $key => $value) {
            if (!isset($schema['properties'][$key]) || !array_key_exists($key, $afterExtra)) {
                continue;
            }
            $label = $schema['properties'][$key]['title'] ?? $key;
            if (($before[$key] ?? null) === $value) {
                $kept[] = $label;
            } elseif (($before[$key] ?? null) === $afterExtra[$key]) {
                $changed[] = compact('key', 'label', 'value') + ['before' => $before[$key]];
            } else {
                $added[] = compact('key', 'label', 'value');
            }
        }

        return ['added' => $added, 'changed' => $changed, 'kept' => $kept,
            'aliases' => array_values(array_diff(EntryFields::strings($after, 'aliases'), EntryFields::strings($values, 'aliases'))),
            'existingTags' => array_column(KeywordTags::read($values), 'key')];
    }
}

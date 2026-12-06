<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\FileBody;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class Assets implements RequestHandlerInterface
{
    public function __construct(private Board $boards, private Room $rooms, private Artwork $art, private CanvasApi $api,
        private Periods $periods, private ArchiveAccess $archives) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $route = $request->getAttribute('routeParameters');
        $query = $request->getQueryParams();
        $actor = RequestUtil::getActor($request);
        $admin = isset($route['admin']);
        $post = $route['post'] ?? null;
        $private = $admin || $post !== null;
        if ($admin) {
            Board::require($actor, 'manage');
        }
        $board = $this->boards->get($route['board'], $actor, disabled: $admin);
        $action = $route['assetAction'];
        if ($action === 'media') {
            return $this->image($request, $this->draftMedia($board, $actor, $route['media']), true);
        }
        if ($action === 'thumb' && isset($route['draft'])) {
            Board::require($actor, 'draw');
            $draft = $this->boards->draft($board, $route['draft'], $actor);
            if ((string) $draft->revision !== Input::id($query['revision'] ?? null, 'revision')) {
                throw new ApiError('draft_unavailable', 404);
            }
            return $this->image($request, $this->art->draftThumbnail($draft, Input::decode($board->settings)), true);
        }
        $period = isset($route['period']) ? ($admin ? $this->periods->period($board, $route['period'])
            : $this->archives->period($board, $actor, $route['period'], $post)) : null;
        $requested = $route['version'] ?? $query['version'] ?? null;
        if ($period !== null) {
            $revision = $this->periods->revision($board, $period, $requested, $admin);
        } elseif ($admin) {
            $revision = $this->boards->revision($board, $requested);
            $target = $this->periods->period($board, (string) $revision->period_id);
            if ($target->closed_at !== null) {
                $period = $target;
                $revision = $this->periods->revision($board, $period, $requested);
            }
            if ($this->periods->hasRemovedLayers($revision)) {
                throw new ApiError('board_revision_unavailable', 404);
            }
        } else {
            $revision = $this->boards->visible($board, $requested);
        }
        $items = Input::decode($revision->manifest);
        $settings = Input::decode($revision->settings);
        $archived = $period?->closed_at !== null;
        if ($action === 'hit') {
            try {
                return $this->hit($board, $revision, $actor, $items, $settings, $query, $route['period'] ?? null, $post);
            } catch (ApiError $error) {
                if ($archived && $error->reason === 'renderer_pending') {
                    $this->periods->requestRender($period);
                }
                throw $error;
            }
        }
        if ($action === 'segments') {
            $summary = $this->rooms->summary($board, $actor);
            $seat = $summary['seat'] ?? null;
            if (!$seat || !Board::allow($actor, 'draw')) {
                throw new ApiError('permission_denied', 403);
            }
            $active = $summary['shared'] ? array_column($this->rooms->snapshot($board), 'layerId') : [$seat['layerId']];
            $groups = [];
            $entries = [];
            foreach ($items as $item) {
                if (in_array($item['layerId'], $active, true)) {
                    $groups[] = ['entries' => $entries, 'nextLayer' => $item['layerId']];
                    $entries = [];
                } else {
                    $entries[] = $item;
                }
            }
            $groups[] = ['entries' => $entries, 'nextLayer' => null];
            $plan = hash('sha256', Input::json([$revision->revision, $groups]));
            if (isset($route['segment'])) {
                if (!hash_equals($plan, $query['plan'] ?? '') || !isset($groups[(int) $route['segment']])) {
                    throw new ApiError('segment_plan_changed');
                }
                return $this->image($request, $this->art->segment($revision, $groups[(int) $route['segment']]['entries'], $items), true);
            }
            $base = 'ext/canvas/boards/'.$board->id.'/view/assets/';
            return new JsonResponse(['data' => ['background' => $base.$revision->revision.'/background', 'segments' => array_map(
                fn ($group, $index) => ['nextLayer' => $group['nextLayer'], 'url' => $group['entries'] ? 'ext/canvas/boards/'.$board->id
                    .'/view/segments/'.$revision->revision.'/'.$index.'?plan='.$plan : null], $groups, array_keys($groups))]], 200,
                ['Cache-Control' => 'private, no-store']);
        }
        if ($action === 'stickers') {
            $layer = $this->entry($items, $route['layer']);
            [, $content] = $this->art->original($layer);
            $stickers = array_column($content['stickers'], 'attachmentId', 'id');
            $id = $stickers[$route['media']] ?? throw new ApiError('media_unavailable', 404);
            return $this->image($request, $this->art->derivative('canvas.layer_revision', $layer['layerId'].':'.$layer['layerRevision'], $id), $private);
        }
        if ($action === 'thumb' || $action === 'raster') {
            $entry = $this->entry($items, $route['layer']);
            $path = $action === 'thumb' ? $this->art->thumbnail($entry, $settings) : $this->art->layer($entry, $settings);
            return $this->image($request, $path, $private);
        }
        if ($action === 'focus') {
            return $this->focus($request, $route, $revision, $items, $private);
        }
        $format = $action === 'export' ? Input::option($query['format'] ?? 'png', 'format', ['png', 'json']) : 'png';
        if ($format === 'json') {
            if (!$admin) {
                Board::require($actor, 'draw');
            }
            return $this->exportJson($items, $revision, $settings, $admin, $route['period'] ?? null);
        }
        $variant = $route['variant'] ?? 'full';
        if ($variant === 'hover') {
            return $this->image($request, $this->art->hoverMask($revision, $items, $settings), $private);
        }
        $path = $this->art->file(Artwork::key($revision, $variant));
        if ($path === null) {
            if ($archived) {
                $this->periods->requestRender($period);
            } elseif ($admin) {
                $this->art->render($revision);
                $path = $this->art->file(Artwork::key($revision, $variant));
            }
        } elseif ($archived) {
            $this->periods->noteArchiveAccess($period);
        }
        return $this->image($request, $path, $private, $action === 'export');
    }

    private function entry(array $items, string $layer): array
    {
        foreach ($items as $item) {
            if ($item['layerId'] === $layer) {
                return $item;
            }
        }
        throw new ApiError('layer_unavailable', 404);
    }

    private function focus(ServerRequestInterface $request, array $route, object $revision, array $items, bool $private): ResponseInterface
    {
        $position = array_search($route['layer'], array_column($items, 'layerId'), true);
        if ($position === false) {
            throw new ApiError('layer_unavailable', 404);
        }
        if (isset($route['side'])) {
            $entries = $route['side'] === 'below' ? array_slice($items, 0, $position) : array_slice($items, $position + 1);
            if ($entries === []) {
                throw new ApiError('layer_unavailable', 404);
            }
            return $this->image($request, $this->art->segment($revision, $entries, $items), $private);
        }

        $version = $revision->revision;
        $post = $route['post'] ?? null;
        $base = $post === null ? 'ext/canvas/boards/'.$revision->board_id.'/view'
            : ArchiveAccess::postPath($post, (string) $revision->board_id, (string) $revision->period_id);
        $layer = $base.($post === null ? '/'.$version : '').'/layers/'.$route['layer'];
        $suffix = $post === null ? '' : '?version='.$version;

        return new JsonResponse(['data' => [
            'background' => $base.'/assets/'.$version.'/background',
            'below' => $position > 0 ? $layer.'/focus/below'.$suffix : null,
            'selected' => $layer.'/raster'.$suffix,
            'above' => $position < count($items) - 1 ? $layer.'/focus/above'.$suffix : null,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function exportJson(array $items, object $revision, array $settings, bool $admin, ?string $period): ResponseInterface
    {
        $settings['background']['attachmentId'] = null;
        $base = 'ext/'.($admin ? 'admin/' : '').'canvas/boards/'.$revision->board_id.'/';
        $base .= $period === null ? ($admin ? 'history/' : 'view/').$revision->revision : 'periods/'.$period;
        $suffix = $period === null ? '' : '?version='.$revision->revision;
        $response = (new Response())->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Disposition', 'attachment; filename="canvas.json"');
        $body = $response->getBody();
        $body->write('{"schemaVersion":1,"settings":'.Input::json($settings).',"layers":[');
        foreach ($items as $index => $item) {
            [, $content] = $this->art->original($item);
            foreach ($content['stickers'] as &$sticker) {
                unset($sticker['attachmentId']);
                $sticker['image'] = $base.'/layers/'.$item['layerId'].'/stickers/'.$sticker['id'].$suffix;
            }
            unset($sticker);
            $body->write(($index ? ',' : '').Input::json([...$item, 'content' => $content]));
        }
        $body->write(']}');
        $body->rewind();
        return $response;
    }

    private function draftMedia(object $board, User $actor, string $id): string
    {
        $media = $this->boards->currentDrafts($board)->join('ext_canvas_media as m', 'm.draft_id', '=', 'd.id')
            ->where('m.id', $id)->where('m.board_id', $board->id)->first(['m.*', 'd.author_id']);
        if (!$media || $actor->isGuest()) {
            throw new ApiError('media_unavailable', 404);
        }
        if ((int) $actor->id !== (int) $media->author_id) {
            $session = $this->rooms->summary($board, $actor);
            $ownerPresent = $session && $this->boards->table('seats')->where('draft_id', $media->draft_id)
                ->where('session_id', $session['id'])->where('expires_at', '>', Board::now())->where('activity_at', '>', Board::now(-300))->exists();
            if (!$session || !$session['shared'] || !$session['seat'] || !$media->shared || !$ownerPresent || !Board::allow($actor, 'draw')) {
                throw new ApiError('media_unavailable', 404);
            }
        }
        return $this->art->derivative('canvas.draft', $media->draft_id, $media->attachment_id);
    }

    private function hit(object $board, object $revision, User $actor, array $items, array $settings, array $query,
        ?string $period, ?string $post): JsonResponse
    {
        $x = isset($query['x']) && is_numeric($query['x']) ? (float) $query['x'] : -1;
        $y = isset($query['y']) && is_numeric($query['y']) ? (float) $query['y'] : -1;
        if ($x < 0 || $x >= $settings['width'] || $y < 0 || $y >= $settings['height']) {
            Input::bad('coordinates');
        }
        $index = $this->art->hitIndex($revision);
        $candidates = $index[(int) floor($y / Artwork::HIT_TILE).':'.(int) floor($x / Artwork::HIT_TILE)] ?? [];
        $positions = array_flip($candidates);
        $hits = [];
        $offset = max(0, (int) ($query['cursor'] ?? 0));
        for ($i = count($items) - 1 - $offset; $i >= 0 && count($hits) < 24; --$i) {
            $item = $items[$i];
            if (isset($positions[$item['layerId']])) {
                $image = imagecreatefrompng($this->art->layer($item, $settings));
                if ($image && ((imagecolorat($image, (int) $x, (int) $y) >> 24) & 127) < Artwork::HIT_ALPHA_LIMIT) {
                    $hits[] = $item;
                }
            }
        }
        return new JsonResponse(['data' => $this->api->projectLayers($board, $hits, $actor, (string) $revision->revision, period: $period, post: $post),
            'meta' => ['nextCursor' => $i >= 0 ? (string) (count($items) - 1 - $i) : null]], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function image(ServerRequestInterface $request, ?string $file, bool $private, bool $attachment = false): ResponseInterface
    {
        if ($file === null || !is_file($file) || !($stream = fopen($file, 'rb'))) {
            throw new ApiError('renderer_pending');
        }
        $tag = '"'.hash_file('sha256', $file).'"';
        $headers = ['Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $private ? 'private, no-store' : 'private, no-cache, must-revalidate', 'ETag' => $tag];
        if (!$private && $request->getHeaderLine('If-None-Match') === $tag) {
            fclose($stream);
            return new Response('php://memory', 304, $headers);
        }
        if ($attachment) {
            $headers['Content-Disposition'] = 'attachment; filename="canvas.png"';
        }
        return new Response(new FileBody($stream), 200, [...$headers, 'Content-Length' => (string) filesize($file)]);
    }
}

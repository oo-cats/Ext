<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class CanvasApi extends Api
{
    public function __construct(private readonly Board $boards, private readonly Room $rooms,
        private readonly Live $live, private readonly Administration $admin, private readonly CanvasFacts $facts,
        private readonly Artwork $art, private readonly Periods $periods, private readonly Danmaku $danmaku,
        private readonly ArchiveAccess $archives) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $action = match ($route['action'] ?? (isset($route['board']) ? 'board' : 'boards')) {
            'drafts' => isset($route['draft']) ? 'draft' : 'drafts',
            'sessions' => isset($route['session']) ? 'session' : 'sessions',
            'seats' => isset($route['seat']) ? 'seat' : 'seats',
            'history' => isset($route['version']) ? 'history-item' : 'history',
            'layers' => $method === 'DELETE' ? (isset($route['admin']) ? 'remove' : 'remove-own') : 'layers',
            'like' => isset($route['seq']) ? 'danmaku-like' : 'like',
            default => $route['action'] ?? (isset($route['board']) ? 'board' : 'boards'),
        };
        if ($action === 'boards') {
            $admin = isset($route['admin']);
            if ($admin) {
                Board::require($actor, 'manage');
            }
            if (!$actor->hasPermission('viewForum')) {
                throw new ApiError('permission_denied', 403);
            }
            return $this->response($this->boards->table('boards')->get()->filter(
                fn ($row) => $admin || Input::decode($row->settings)['enabled'])->map(
                fn ($board) => $this->boards->summary($board, $actor))->values());
        }
        $id = Input::id($route['board'] ?? null, 'boardId');
        if (isset($route['admin']) && $action !== 'facts') {
            Board::require($actor, 'manage');
            if ($method === 'GET') {
                $board = $this->boards->get($id, $actor, disabled: true);
                if ($action === 'periods' || (isset($route['period']) && in_array($action, ['layers', 'danmaku'], true))) {
                    return $this->readPeriod($board, $actor, $action, $route, $query, true);
                }
                if ($action === 'layers') {
                    $version = (string) $board->head_revision;
                    if (isset($query['version']) && $query['version'] !== $version) {
                        throw new ApiError('board_revision_conflict');
                    }
                    $revision = $this->boards->revision($board, $version);
                    return $this->layerPage($board, $actor, $version, Input::decode($revision->manifest), $query, true);
                }
                $data = $this->admin->read($board, $action, $query, $route);
                if ($action === 'history') {
                    $more = count($data) > 30;
                    return $this->response(array_slice($data, 0, 30), meta: ['nextCursor' => $more ? $data[29]['revision'] : null]);
                }
                return $this->response($data);
            }
            return $this->response($this->boards->db->transaction(function () use ($id, $actor, $action, $route, $body) {
                $board = $this->boards->get($id, $actor, true, true);
                return $action === 'moderation'
                    ? $this->danmaku->moderate($board, $actor, $route['period'], $route['seq'], $body)
                    : $this->admin->write($board, $actor, $action, $route, $body);
            }, 3));
        }
        if ($action === 'facts') {
            return $this->response($this->facts->inspect($id, $actor, $query, $body, isset($route['admin'])));
        }
        if ($method === 'GET') {
            return $this->boards->db->transaction(fn () => $this->read($this->boards->get($id, $actor), $actor, $action, $route, $query));
        }
        if ($action === 'danmaku' && $method === 'POST' && !isset($route['period'])) {
            return $this->response($this->danmaku->send($this->boards->get($id, $actor), $actor, $body));
        }
        if ($action === 'withdraw') {
            self::authorize($actor);
            return $this->response($this->boards->db->transaction(function () use ($id, $actor, $route, $body) {
                $board = $this->boards->get($id, $actor, true);
                $this->archives->period($board, $actor, $route['period'], $route['post'] ?? null);
                return $this->danmaku->withdraw($board, $actor, $route['period'], $route['seq'], $body);
            }, 3));
        }
        if ($action === 'danmaku-like') {
            Board::require($actor, 'like');
        } elseif (!in_array($action, ['tickets', 'like'], true)) {
            Board::require($actor, 'draw');
        }
        $result = $this->boards->db->transaction(function () use ($id, $actor, $action, $method, $route, $body) {
            $board = $this->boards->get($id, $actor, true);
            if (!in_array($action, ['drafts', 'publications', 'tickets', 'danmaku-like'], true) && $method !== 'DELETE') {
                $this->boards->assertWritable($board);
            }
            $session = $route['session'] ?? null;
            $draftId = $route['draft'] ?? null;
            return match ($action) {
                'drafts' => $this->createDraft($board, $actor, $body),
                'draft' => $this->writeDraft($board, $actor, $method, $draftId, $body),
                'publications' => $this->boards->receipt($board, $actor, 'publish', [...$body, 'draftId' => $draftId],
                    fn () => $this->publish($board, $actor, $draftId, $body)),
                'sessions' => $this->rooms->enter($board, $this->boards->draft($board, Content::token($body['draftId'] ?? null), $actor), $actor, $body),
                'session' => $this->rooms->update($board, $actor, $session, $body),
                'removals', 'restrictions' => $this->rooms->moderate($board, $actor, $session, $body, $route['restriction'] ?? null),
                'seats' => $this->rooms->enter($board, $this->boards->draft($board, Content::token($body['draftId'] ?? null), $actor), $actor, $body, $session),
                'seat' => $this->rooms->changeSeat($board, $actor, $method, $route, $body),
                'tickets' => $this->live->ticket($board, $actor, $body),
                'like' => $this->like($board, $actor, $route['layer'], $body),
                'danmaku-like' => $this->danmaku->like($board, $actor, $route['period'], $route['seq'], $body),
                'remove-own' => $this->admin->removeOwn($board, $actor, $route['layer'], $body),
                'media' => $this->media($board, $actor, $this->boards->draft($board, $draftId, $actor), $method, $route['media'] ?? null, $body),
                default => throw new ApiError('route_unavailable', 404),
            };
        }, 3);
        return $this->response($result);
    }

    private function read(object $board, User $actor, string $action, array $route, array $query): JsonResponse
    {
        if ($action === 'periods' || isset($route['period'])) {
            return $this->readPeriod($board, $actor, $action, $route, $query);
        }
        if ($action === 'board') {
            return $this->response($this->boards->summary($board, $actor));
        }
        if ($action === 'draft') {
            Board::require($actor, 'draw');
            return $this->response($this->boards->draftView($this->boards->draft($board, $route['draft'], $actor)));
        }
        if ($action === 'members') {
            Board::require($actor, 'draw');
            return $this->response($this->rooms->members($board, $actor, $route['session'], $query));
        }
        if ($action === 'snapshot') {
            $room = $this->rooms->summary($board, $actor);
            if (!$room || !$room['shared'] || $room['id'] !== $route['session'] || !$room['seat'] || !Board::allow($actor, 'draw')) {
                throw new ApiError('session_conflict');
            }
            return $this->response($this->boards->db->transaction(fn () => $this->rooms->snapshot($board)));
        }
        if ($action === 'workspace') {
            $summary = $this->boards->summary($board, $actor);
            $settings = Input::decode($board->settings);
            $session = $this->rooms->summary($board, $actor);
            $mine = !$summary['canDraw'] ? [] : $this->ownActiveLayers($board, $actor)->orderByDesc('position')
                ->pluck('active_revision', 'id')->map(static fn ($revision) => (string) $revision)->all();
            $drafts = !$summary['canDraw'] ? [] : $this->boards->draftSummaries($board, $actor);
            $manifest = $board->visible_revision === null ? [] : Input::decode($this->boards->visible($board)->manifest);
            return $this->response([...$summary, 'generation' => (int) $board->generation, 'headRevision' => (string) $board->head_revision,
                'editWidth' => $settings['width'], 'editHeight' => $settings['height'], 'backgroundColor' => $settings['background']['color'],
                'maxEditors' => $settings['maxEditors'], 'session' => $session,
                'myLayers' => array_map('strval', array_keys($mine)), 'myLayerRevisions' => (object) $mine,
                'drafts' => $drafts, 'manifest' => $manifest]);
        }
        if ($action === 'layers' && ($query['mine'] ?? null) === '1') {
            $version = (string) $board->head_revision;
            if (isset($query['version']) && $query['version'] !== $version) {
                throw new ApiError('board_revision_conflict');
            }
            $manifest = !Board::allow($actor, 'draw') ? [] : $this->ownActiveLayers($board, $actor)->orderBy('position')
                ->get(['id', 'active_revision'])->map(static fn ($layer) =>
                    ['layerId' => (string) $layer->id, 'layerRevision' => (string) $layer->active_revision])->all();
            return $this->layerPage($board, $actor, $version, $manifest, $query, ownHead: true);
        }
        $visible = $this->boards->visible($board, $query['version'] ?? null);
        $manifest = Input::decode($visible->manifest);
        if ($action === 'view') {
            $variant = Input::option($query['variant'] ?? 'desktop', 'variant', ['desktop', 'mobile']);
            return $this->response(['version' => (string) $visible->revision, 'image' => 'ext/canvas/boards/'.$board->id.'/assets/'.$visible->revision.'/'.$variant]);
        }
        if ($action === 'layers') {
            return $this->layerPage($board, $actor, (string) $visible->revision, $manifest, $query);
        }
        throw new ApiError('route_unavailable', 404);
    }

    private function readPeriod(object $board, User $actor, string $action, array $route, array $query, bool $admin = false): JsonResponse
    {
        if (!isset($route['period'])) {
            if (!$admin && !Board::allow($actor, 'manage')) {
                throw new ApiError('period_unavailable', 404);
            }
            [$data, $meta] = $this->periods->list($board, $actor, $query);
            return $this->response($data, meta: $meta);
        }
        $id = (string) $route['period'];
        $post = $route['post'] ?? null;
        $period = $admin ? $this->periods->period($board, $id) : $this->archives->period($board, $actor, $id, $post);
        if ($action === 'danmaku') {
            $page = $admin
                ? $this->boards->db->transaction(fn () => $this->danmaku->managementPage($actor, $id, $query))
                : $this->danmaku->page($board, $actor, $period, $query);
            return $this->response($page['data'], meta: $page['meta']);
        }
        if ($action === 'periods') {
            $summary = $this->periods->summary($board, $period, $actor);
            if ($post !== null && $summary['preview'] !== null) {
                $summary['preview'] = ArchiveAccess::postPath($post, (string) $board->id, $id)
                    .'/assets/'.$summary['visibleRevision'].'/desktop';
            }
            return $this->response($summary);
        }
        $revision = $this->periods->revision($board, $period, $query['version'] ?? null, $admin);
        return $this->layerPage($board, $actor, (string) $revision->revision, Input::decode($revision->manifest), $query, $admin, $id, $post);
    }

    private function ownActiveLayers(object $board, User $actor): \Illuminate\Database\Query\Builder
    {
        return $this->boards->table('layers')->where('board_id', $board->id)->where('author_id', $actor->id)
            ->where('period_id', $board->current_period_id)->whereNotNull('active_revision');
    }

    private function layerPage(object $board, User $actor, string $version, array $manifest, array $query, bool $admin = false,
        ?string $period = null, ?string $post = null, bool $ownHead = false): JsonResponse
    {
        $index = max(0, (int) ($query['cursor'] ?? 0));
        $limit = max(1, min(50, (int) ($query['limit'] ?? 30)));
        $slice = array_slice(array_reverse($manifest), $index, $limit);
        $items = $this->projectLayers($board, $slice, $actor, $version, $admin, $period, $post);
        if ($ownHead && $items && $version !== (string) $board->visible_revision) {
            $visible = $board->visible_revision === null ? [] : array_column(
                Input::decode($this->boards->visible($board)->manifest), 'layerRevision', 'layerId');
            foreach ($items as &$item) {
                $base = ($visible[$item['layerId']] ?? null) === $item['layerRevision']
                    ? 'ext/canvas/boards/'.$board->id.'/view/'.$board->visible_revision.'/layers/'.$item['layerId'].'/' : null;
                $item['thumbnail'] = $base === null ? null : $base.'thumb';
                $item['raster'] = $base === null ? null : $base.'raster';
            }
            unset($item);
        }
        return $this->response($items,
            meta: ['version' => $version, 'nextCursor' => $index + $limit < count($manifest) ? (string) ($index + $limit) : null]);
    }

    public function projectLayers(object $board, array $items, User $actor, string $version, bool $admin = false,
        ?string $period = null, ?string $post = null): array
    {
        if (!$items) {
            return [];
        }
        $ids = array_column($items, 'layerId');
        $stats = $this->boards->table('layer_revisions as r')->join('ext_canvas_contents as c', 'c.digest', '=', 'r.digest')
            ->where(function ($q) use ($items) {
                foreach ($items as $entry) {
                    $q->orWhere(fn ($pair) => $pair->where('r.layer_id', $entry['layerId'])->where('r.revision', $entry['layerRevision']));
                }
            })->get(['r.layer_id', 'c.strokes', 'c.stickers'])->keyBy('layer_id');
        $rows = $this->boards->table('layers')->whereIn('id', $ids)->where('board_id', $board->id)->get()->keyBy('id');
        $authors = User::query()->whereVisibleTo($actor)->whereIn('id', $rows->pluck('author_id')->filter())->get()->keyBy('id');
        $counts = $this->boards->table('likes')->whereIn('layer_id', $ids)->select('layer_id')->selectRaw('count(*) as total')
            ->groupBy('layer_id')->pluck('total', 'layer_id');
        $liked = $this->boards->table('likes')->whereIn('layer_id', $ids)->where('user_id', $actor->id ?? 0)->pluck('layer_id')->map(fn ($id) => (string) $id)->all();
        $base = $admin ? 'ext/admin/canvas/boards/'.$board->id.'/history/'.$version.'/layers/'
            : 'ext/canvas/boards/'.$board->id.'/view/'.$version.'/layers/';
        if ($period !== null) {
            $base = ($post === null ? 'ext/'.($admin ? 'admin/' : '').'canvas/boards/'.$board->id.'/periods/'.$period
                : ArchiveAccess::postPath($post, (string) $board->id, $period)).'/layers/';
        }
        $suffix = $period === null ? '' : '?version='.$version;
        $current = $period === null || $period === (string) $board->current_period_id;
        return array_map(fn ($item) => [...$item, 'thumbnail' => $base.$item['layerId'].'/thumb'.$suffix,
            ...($admin ? [] : ['raster' => $base.$item['layerId'].'/raster'.$suffix]),
            'strokeCount' => (int) $stats[$item['layerId']]->strokes, 'stickerCount' => (int) $stats[$item['layerId']]->stickers,
            'author' => isset($authors[$rows[$item['layerId']]->author_id])
            ? $authors[$rows[$item['layerId']]->author_id]->display_name : null,
            'authorUsername' => $authors[$rows[$item['layerId']]->author_id]->username ?? null,
            'count' => (int) ($counts[$item['layerId']] ?? 0), 'liked' => $current && in_array($item['layerId'], $liked, true),
            'isAuthor' => !$actor->isGuest() && (int) ($rows[$item['layerId']]->author_id ?? 0) === (int) $actor->id,
            'canLike' => $current && Board::allow($actor, 'like') && (int) ($rows[$item['layerId']]->author_id ?? 0) !== (int) $actor->id,
            'canEdit' => $current && Board::allow($actor, 'draw') && (int) ($rows[$item['layerId']]->author_id ?? 0) === (int) $actor->id], $items);
    }

    private function createDraft(object $board, User $actor, array $body): array
    {
        $receipt = $this->boards->receipt($board, $actor, 'draft.create', $body, function () use ($board, $actor, $body) {
            $this->boards->assertWritable($board);
            if (isset($body['periodId']) && $body['periodId'] !== (string) $board->current_period_id) {
                throw new ApiError('period_changed');
            }
            return ['draftId' => $this->boards->createDraft($board, $actor, $body['layerId'] ?? null)];
        });
        return $this->boards->draftView($this->boards->draft($board, $receipt['draftId'], $actor));
    }

    private function writeDraft(object $board, User $actor, string $method, string $id, array $body): ?array
    {
        $draft = $this->boards->draft($board, $id, $actor);
        $expected = Input::id($body['expectedDraftRevision'] ?? null, 'expectedDraftRevision');
        if ($method === 'DELETE') {
            if ((string) $draft->revision !== $expected) {
                throw new ApiError('draft_revision_conflict');
            }
            if (isset($body['leaseId']) || $this->boards->table('seats')->where('session_id', $board->session_id)->where('draft_id', $id)
                ->where('expires_at', '>', Board::now())->where('activity_at', '>', Board::now(-300))->exists()) {
                if (!isset($body['leaseId'], $body['leaseRevision'], $body['clientId'])) {
                    throw new ApiError('draft_in_use');
                }
                $seat = $this->rooms->seat($board, $actor, $body, $id);
                if ($seat->client_id !== Content::token($body['clientId'])) {
                    throw new ApiError('draft_in_use');
                }
                $this->rooms->release($board, $seat->id);
            }
            $this->boards->deleteDraft($draft);
            return null;
        }
        if (($body['generation'] ?? null) !== (int) $board->generation) {
            throw new ApiError('generation_changed');
        }
        $seat = $this->rooms->seat($board, $actor, $body, $id);
        $settings = Input::decode($board->settings);
        $content = Content::normalize($body['content'] ?? null, $settings['width'], $settings['height']);
        if (array_diff(Content::assets($content), array_keys($this->boards->mediaMap($id, false)))) {
            throw new ApiError('media_unavailable', 422);
        }
        $through = Input::integer($body['throughOpSeq'] ?? null, 'throughOpSeq', 0);
        $digest = hash('sha256', Input::json($content));
        if ((string) $draft->revision !== $expected) {
            if ((int) $draft->revision === (int) $expected + 1 && $draft->digest === $digest
                && $draft->saved_lease === $seat->id && (int) $draft->saved_lease_revision === (int) $seat->revision
                && (int) $draft->saved_op_seq === $through) {
                return $this->boards->draftReceipt($draft);
            }
            throw new ApiError('draft_revision_conflict');
        }
        $this->live->verify($board, $seat, $draft, $body, $content);
        $this->boards->table('drafts')->where('id', $id)->update(['digest' => $this->boards->store($content),
            'revision' => (int) $draft->revision + 1, 'saved_lease' => $seat->id, 'saved_lease_revision' => $seat->revision,
            'saved_op_seq' => $through, 'updated_at' => Board::now()]);
        $this->boards->table('seats')->where('id', $seat->id)->update(['activity_at' => Board::now(), 'expires_at' => Board::now(120)]);
        return $this->boards->draftReceipt($this->boards->draft($board, $id, $actor));
    }

    private function publish(object $board, User $actor, string $id, array $body): array
    {
        $this->boards->assertWritable($board);
        $draft = $this->boards->draft($board, $id, $actor);
        $seat = $this->rooms->seat($board, $actor, $body, $id);
        if (($body['generation'] ?? null) !== (int) $board->generation) {
            throw new ApiError('generation_changed');
        }
        if ((string) $draft->revision !== ($body['expectedDraftRevision'] ?? null)) {
            throw new ApiError('draft_revision_conflict');
        }
        $result = $this->boards->publish($board, $draft, $actor);
        $this->rooms->release($board, $seat->id);
        return $result;
    }

    private function like(object $board, User $actor, string $id, array $body): array
    {
        Board::require($actor, 'like');
        $layer = $this->boards->layer($board, $id);
        $visible = $this->boards->visible($board);
        if ($layer->active_revision === null || !in_array($id, array_column(Input::decode($visible->manifest), 'layerId'), true)) {
            throw new ApiError('layer_unavailable', 404);
        }
        if ((int) $layer->author_id === (int) $actor->id) {
            throw new ApiError('self_like', 422);
        }
        $liked = Input::flag($body['liked'] ?? null, 'liked');
        $likes = $this->boards->table('likes')->where('layer_id', $id)->where('user_id', $actor->id);
        $changed = $liked ? $likes->insertOrIgnore(['layer_id' => $id, 'user_id' => $actor->id, 'created_at' => Board::now()]) : $likes->delete();
        if ($changed && $layer->author_id) {
            $revision = $this->boards->factsChanged($board, [(int) $layer->author_id]);
            $this->boards->event($board, $actor, 'canvas.layer.like_changed', $revision, (string) $layer->author_id,
                ['layer_id' => $id, 'liked' => $liked, 'facts_revision' => $revision]);
        }
        return ['liked' => $liked, 'count' => $this->boards->table('likes')->where('layer_id', $id)->count()];
    }

    private function media(object $board, User $actor, object $draft, string $method, ?string $id, array $body): ?array
    {
        $this->rooms->seat($board, $actor, $body, $draft->id);
        $media = $this->boards->table('media')->where('draft_id', $draft->id);
        if ($method !== 'POST' && ($body['expectedMediaRevision'] ?? null) !== (int) $draft->media_revision) {
            throw new ApiError('media_revision_conflict');
        }
        if ($method === 'POST') {
            $attachment = Content::token($body['attachmentId'] ?? null);
            if (!$this->boards->refs->canUseImage($attachment, (int) $actor->id, null)) {
                throw new ApiError('media_unavailable', 404);
            }
            $row = (clone $media)->where('attachment_id', $attachment)->first();
        } else {
            $row = (clone $media)->where('id', $id)->first() ?? throw new ApiError('media_unavailable', 404);
            $attachment = $row->attachment_id;
        }
        if ($method === 'DELETE') {
            if (in_array($attachment, Content::assets($this->boards->readContent($draft->digest)), true)) {
                throw new ApiError('media_in_use');
            }
            $media->where('id', $row->id)->delete();
            $this->boards->syncDraftRefs($draft, $actor);
            $this->boards->table('drafts')->where('id', $draft->id)->increment('media_revision');
            return null;
        }
        $shared = Input::flag($body['shareWithSession'] ?? null, 'shareWithSession');
        $id = $row?->id ?? Board::token();
        if (!$row || (bool) $row->shared !== $shared) {
            $this->boards->table('media')->updateOrInsert(['id' => $id], ['board_id' => $board->id,
                'draft_id' => $draft->id, 'attachment_id' => $attachment, 'shared' => $shared]);
            $this->boards->syncDraftRefs($draft, $actor);
            $this->boards->table('drafts')->where('id', $draft->id)->increment('media_revision');
        }
        $this->art->derivative('canvas.draft', $draft->id, $attachment);
        return ['mediaId' => $id, 'state' => 'ready', 'previewUrl' => 'ext/canvas/boards/'.$board->id.'/media/'.$id,
            'mediaRevision' => (int) $draft->media_revision + (int) (!$row || (bool) $row->shared !== $shared)];
    }
}

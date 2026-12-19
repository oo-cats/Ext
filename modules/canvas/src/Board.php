<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Lua\V2\Events;

final readonly class Board
{
    public function __construct(public ConnectionInterface $db, public References $refs, private RevisionHistory $history) {}

    public function table(string $name): Builder
    {
        return $this->db->table('ext_canvas_'.$name);
    }

    public static function now(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    public function databaseNow(): string
    {
        return $this->db->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc')->now_utc;
    }

    public function assertWritable(object $board, ?string $now = null): void
    {
        if ($board->next_rollover_at !== null && $board->next_rollover_at <= ($now ?? $this->databaseNow())) {
            throw new ApiError('period_rollover_due', meta: ['retryAfter' => 5]);
        }
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function allow(User $actor, string $action): bool
    {
        return !$actor->isGuest() && ($actor->isAdmin() || $actor->hasPermission('local-ext.canvas.'.$action));
    }

    public static function require(User $actor, string $action): void
    {
        Api::authorize($actor);
        if (!self::allow($actor, $action)) {
            throw new ApiError('permission_denied', 403);
        }
    }

    public function get(string $id, User $actor, bool $lock = false, bool $disabled = false): object
    {
        $query = $this->table('boards')->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null || !$actor->hasPermission('viewForum') || (!$disabled && !Input::decode($row->settings)['enabled'])) {
            throw new ApiError('board_unavailable', 404);
        }
        return $row;
    }

    public function revision(object $board, mixed $version): object
    {
        $row = $this->table('board_revisions')->where('board_id', $board->id)->where('revision', $version)->first();
        return $row ?? throw new ApiError('board_revision_unavailable', 404);
    }

    public function visible(object $board, mixed $requested = null): object
    {
        if ($board->visible_revision === null) {
            throw new ApiError('renderer_pending');
        }
        if ($requested !== null && (string) $requested !== (string) $board->visible_revision) {
            throw new ApiError('visible_version_changed');
        }
        $revision = $this->revision($board, $board->visible_revision);
        if ((string) $revision->period_id !== (string) $board->current_period_id) {
            throw new ApiError('board_revision_unavailable', 404);
        }
        return $revision;
    }

    public function summary(object $board, User $actor): array
    {
        $settings = Input::decode($board->settings);
        $period = $this->table('periods')->where('board_id', $board->id)->where('id', $board->current_period_id)->first()
            ?? throw new ApiError('period_unavailable', 404);
        $visible = $board->visible_revision === null ? null : $this->revision($board, $board->visible_revision);
        $size = $visible ? Input::decode($visible->settings) : $settings;
        return ['id' => (string) $board->id, 'key' => $board->key, 'title' => $settings['title'],
            'boardId' => (string) $board->id, 'currentPeriodId' => (string) $period->id, 'periodId' => (string) $period->id,
            'currentPeriodNumber' => (string) $period->number, 'number' => (string) $period->number,
            'openedAt' => Input::iso($period->opened_at), 'closedAt' => null, 'nextRolloverAt' => Input::iso($board->next_rollover_at),
            'danmakuSeq' => (string) $period->last_danmaku_seq, 'danmakuOrder' => $settings['danmakuOrder'] ?? 'newest',
            'danmakuVisibilityRevision' => (string) $period->danmaku_visibility_revision,
            'danmakuDensity' => $settings['danmakuDensity'] ?? 'medium', 'settingsRevision' => (int) $board->settings_revision,
            'width' => $size['width'], 'height' => $size['height'], 'displayOn' => $settings['displayOn'],
            'headRevision' => (string) $board->head_revision, 'renderState' => $visible && (string) $visible->revision === (string) $board->head_revision
                ? 'ready' : ($board->render_error && (string) $board->render_revision === (string) $board->head_revision ? 'failed' : 'pending'),
            'visibleRevision' => $visible ? (string) $visible->revision : null,
            'layerCount' => $visible ? count(Input::decode($visible->manifest)) : 0,
            'preview' => $visible ? 'ext/canvas/boards/'.$board->id.'/assets/'.$visible->revision.'/desktop' : null,
            'canDraw' => self::allow($actor, 'draw'), 'canLike' => self::allow($actor, 'like'),
            'canDanmaku' => $settings['danmakuEnabled'] && self::allow($actor, 'danmaku'),
            'danmakuEnabled' => $settings['danmakuEnabled']];
    }

    public function layer(object $board, string $id, ?User $author = null): object
    {
        $row = $this->table('layers')->where('board_id', $board->id)->where('id', $id)
            ->when($author, fn ($q) => $q->where('author_id', $author->id))->first();
        return $row ?? throw new ApiError('layer_unavailable', 404);
    }

    public function draft(object $board, string $id, User $author): object
    {
        $row = $this->currentDrafts($board)->where('d.id', $id)->where('d.author_id', $author->id)->first(['d.*']);
        return $row ?? throw new ApiError('draft_unavailable', 404);
    }

    public function readContent(string $digest): array
    {
        $value = $this->table('contents')->where('digest', $digest)->value('payload');
        $encoded = is_string($value) ? base64_decode($value, true) : false;
        $raw = $encoded === false ? false : gzdecode($encoded, Content::MAX_BYTES + 1);
        if ($raw === false) {
            throw new ApiError('canvas_content_unavailable', 503);
        }
        return Input::decode($raw);
    }

    public function store(array $content): string
    {
        $raw = Input::json($content);
        $digest = hash('sha256', $raw);
        $this->table('contents')->insertOrIgnore(['digest' => $digest, 'payload' => base64_encode(gzencode($raw)),
            'strokes' => count($content['strokes']), 'points' => array_sum(array_map(fn ($s) => count($s['points']), $content['strokes'])),
            'stickers' => count($content['stickers'])]);
        return $digest;
    }

    public function draftReceipt(object $draft): array
    {
        return ['draftId' => $draft->id, 'layerId' => (string) $draft->layer_id, 'generation' => (int) $draft->generation,
            'periodId' => (string) $draft->period_id,
            'baseLayerRevision' => (string) $draft->base_revision, 'draftRevision' => (string) $draft->revision,
            'hasChanges' => $draft->digest !== $this->draftBaseDigest($draft),
            'mediaRevision' => (int) $draft->media_revision, 'savedOpSeq' => (int) $draft->saved_op_seq,
            'savedAt' => Input::iso($draft->updated_at), 'contentDigest' => $draft->digest];
    }

    public function draftView(object $draft): array
    {
        return [...$this->draftReceipt($draft), 'content' => $this->readContent($draft->digest),
            'media' => (object) $this->mediaMap($draft->id, false), 'sharedMedia' => (object) $this->mediaMap($draft->id)];
    }

    public function mediaMap(string $draft, bool $shared = true): array
    {
        return $this->table('media')->where('draft_id', $draft)->when($shared, fn ($q) => $q->where('shared', true))
            ->pluck('id', 'attachment_id')->all();
    }

    private static function emptyDigest(): string
    {
        return hash('sha256', Input::json(Content::empty()));
    }

    private function draftBaseDigest(object $draft): ?string
    {
        return (int) $draft->base_revision === 0 ? self::emptyDigest() : $this->table('layer_revisions')
            ->where('layer_id', $draft->layer_id)->where('revision', $draft->base_revision)->value('digest');
    }

    public function currentDrafts(object $board): Builder
    {
        return $this->table('drafts as d')->join('ext_canvas_layers as l', 'l.id', '=', 'd.layer_id')
            ->where('d.board_id', $board->id)->where('d.period_id', $board->current_period_id)->where('d.generation', $board->generation)
            ->where(static fn ($q) => $q->whereColumn('d.base_revision', 'l.active_revision')
                ->orWhere(static fn ($new) => $new->whereNull('l.active_revision')->where('l.latest_revision', 0)
                    ->where('d.base_revision', 0)));
    }

    private function draftsWithBase(object $board, User $actor): Builder
    {
        return $this->currentDrafts($board)->where('d.author_id', $actor->id)
            ->leftJoin('ext_canvas_layer_revisions as base', static fn ($join) =>
                $join->on('base.layer_id', '=', 'd.layer_id')->on('base.revision', '=', 'd.base_revision'));
    }

    public function draftSummaries(object $board, User $actor): array
    {
        return $this->draftsWithBase($board, $actor)
            ->where(static fn ($q) => $q->whereColumn('d.digest', '<>', 'base.digest')
                ->orWhere(static fn ($new) => $new->where('d.base_revision', 0)->where('d.digest', '<>', self::emptyDigest())))
            ->orderByDesc('d.updated_at')->orderByDesc('d.id')->limit(50)
            ->get(['d.id', 'd.layer_id', 'd.revision', 'd.updated_at'])
            ->map(static fn (object $draft): array => ['id' => $draft->id, 'layerId' => (string) $draft->layer_id,
                'draftRevision' => (string) $draft->revision, 'updatedAt' => Input::iso($draft->updated_at),
                'thumbnail' => 'ext/canvas/boards/'.$board->id.'/drafts/'.$draft->id.'/thumb?revision='.$draft->revision])->all();
    }

    public function createDraft(object $board, User $actor, mixed $layerId): string
    {
        $layer = $layerId === null ? null : $this->layer($board, Input::id($layerId, 'layerId'), $actor);
        if ($layer !== null) {
            if ((string) $layer->period_id !== (string) $board->current_period_id) {
                throw new ApiError('period_changed');
            }
            if ($layer->active_revision === null && $layer->latest_revision > 0) {
                throw new ApiError('layer_revision_conflict');
            }
            $current = $this->table('drafts')->where('layer_id', $layer->id)->where('generation', $board->generation)->value('id');
            if ($current !== null) {
                return $current;
            }
        }
        $drafts = $this->currentDrafts($board)->where('d.author_id', $actor->id);
        if ($drafts->count() >= 50) {
            $this->clearIdleCopies($board, $actor);
            if ($drafts->count() >= 50) {
                throw new ApiError('canvas_draft_limit', 422);
            }
        }
        if ($layer === null) {
            $layerId = (string) $this->table('layers')->insertGetId(['board_id' => $board->id,
                'period_id' => $board->current_period_id, 'author_id' => $actor->id]);
            $layer = $this->layer($board, $layerId, $actor);
        }
        $id = self::token();
        $digest = $layer->active_revision === null ? $this->store(Content::empty())
            : $this->table('layer_revisions')->where('layer_id', $layer->id)->where('revision', $layer->active_revision)->value('digest');
        $this->table('drafts')->insert(['id' => $id, 'board_id' => $board->id, 'layer_id' => $layer->id, 'author_id' => $actor->id,
            'period_id' => $board->current_period_id,
            'generation' => $board->generation, 'base_revision' => $layer->active_revision ?? 0, 'digest' => $digest, 'updated_at' => self::now()]);
        foreach (Content::assets($this->readContent($digest)) as $attachment) {
            $this->table('media')->insert(['id' => self::token(), 'board_id' => $board->id, 'draft_id' => $id,
                'attachment_id' => $attachment, 'shared' => true]);
        }
        $this->syncDraftRefs($this->draft($board, $id, $actor), $actor);

        return $id;
    }

    public function syncDraftRefs(object $draft, User $actor): void
    {
        $this->refs->replace('canvas.draft', $draft->id, Kind::Image, array_keys($this->mediaMap($draft->id, false)), (int) $actor->id);
    }

    public function deleteDraft(object $draft): void
    {
        $this->refs->replace('canvas.draft', $draft->id, Kind::Image, [], null);
        $this->table('media')->where('draft_id', $draft->id)->delete();
        $this->table('drafts')->where('id', $draft->id)->delete();
        $this->table('layers')->where('id', $draft->layer_id)->where('latest_revision', 0)
            ->whereNotExists($this->table('drafts')->where('layer_id', $draft->layer_id)->selectRaw('1'))->delete();
    }

    public function discardCurrentDrafts(object $board, ?string $layer = null): void
    {
        $this->currentDrafts($board)->when($layer !== null, fn ($q) => $q->where('d.layer_id', $layer))
            ->select(['d.id', 'd.layer_id'])->chunkById(100, function ($drafts): void {
                foreach ($drafts as $draft) {
                    $this->deleteDraft($draft);
                }
            }, 'd.id', 'id');
    }

    public function discardUnchangedDraft(object $draft): void
    {
        if ($draft->digest === $this->draftBaseDigest($draft)) {
            $this->deleteDraft($draft);
        }
    }

    private function clearIdleCopies(object $board, User $actor): void
    {
        $live = $this->table('seats as s')->selectRaw('1')->whereColumn('s.draft_id', 'd.id')
            ->where('s.session_id', $board->session_id)->where('s.expires_at', '>', self::now());
        $unchanged = $this->draftsWithBase($board, $actor)->where('d.updated_at', '<=', self::now(-600))
            ->whereNotExists($live)->where(static fn ($q) => $q->whereColumn('d.digest', '=', 'base.digest')
                ->orWhere(static fn ($empty) => $empty->where('d.base_revision', 0)->where('d.digest', self::emptyDigest())))
            ->limit(50)->get(['d.id', 'd.layer_id']);
        foreach ($unchanged as $draft) {
            $this->deleteDraft($draft);
        }
    }

    public function receipt(object $board, User $actor, string $operation, array $body, callable $write): array
    {
        $key = hash('sha256', Input::json([$board->id, $actor->id, $operation, Input::requestId($body['requestId'] ?? null)]));
        ksort($body);
        $digest = hash('sha256', Input::json($body));
        $row = $this->table('receipts')->where('key', $key)->first();
        if ($row !== null) {
            if (!hash_equals($row->digest, $digest)) {
                throw new ApiError('request_id_conflict');
            }
            return Input::decode($row->receipt);
        }
        $result = $write();
        $this->table('receipts')->insert(['key' => $key, 'digest' => $digest, 'receipt' => Input::json($result), 'created_at' => self::now()]);
        return $result;
    }

    public function active(object $board): array
    {
        return $this->table('layers')->where('board_id', $board->id)->where('period_id', $board->current_period_id)
            ->whereNotNull('active_revision')->orderBy('position')
            ->get()->map(fn ($layer) => ['layerId' => (string) $layer->id, 'layerRevision' => (string) $layer->active_revision])->all();
    }

    public function recordRevision(object $board, ?User $actor, string $operation, array $settings, array $manifest,
        string $periodId, int $generation, ?string $source = null, ?string $at = null): string
    {
        $version = (int) $board->revision_seq + 1;
        $this->table('board_revisions')->insert(['board_id' => $board->id, 'revision' => $version, 'generation' => $generation,
            'period_id' => $periodId, 'operation' => $operation, 'actor_id' => $actor?->id, 'source_revision' => $source,
            'settings' => Input::json($settings), 'manifest' => Input::json($manifest), 'created_at' => $at ?? self::now()]);
        $background = $settings['background']['attachmentId'];
        $this->refs->replace('canvas.board_revision', $board->id.':'.$version, Kind::Image, $background === null ? [] : [$background], null);
        $this->table('boards')->where('id', $board->id)->update(['revision_seq' => $version]);
        $board->revision_seq = $version;
        return (string) $version;
    }

    public function saveRevision(object $board, ?User $actor, string $operation, array $settings, array $manifest,
        bool $newGeneration = false, bool $hide = false, ?string $source = null, ?string $periodId = null, ?string $at = null): string
    {
        $generation = (int) $board->generation + (int) $newGeneration;
        $version = $this->recordRevision($board, $actor, $operation, $settings, $manifest,
            $periodId ?? (string) $board->current_period_id, $generation, $source, $at);
        $update = ['head_revision' => $version, 'generation' => $generation, 'settings' => Input::json($settings)];
        if ($hide) {
            $update['visible_revision'] = null;
        }
        if ($periodId !== null) {
            $update['current_period_id'] = $periodId;
        }
        if ($newGeneration && $board->session_id !== null) {
            $this->table('seats')->where('session_id', $board->session_id)->delete();
            $this->table('sessions')->where('id', $board->session_id)->update(['ended_at' => $at ?? self::now()]);
            $update['session_id'] = null;
        }
        $this->table('boards')->where('id', $board->id)->update($update);
        $this->history->publish('canvas.board', (string) $board->id, ['revision' => (int) $version], $actor?->id, $at);
        return $version;
    }

    public function publish(object $board, object $draft, User $actor): array
    {
        $layer = $this->layer($board, (string) $draft->layer_id, $actor);
        if ((string) $draft->period_id !== (string) $board->current_period_id || (string) $layer->period_id !== (string) $draft->period_id) {
            throw new ApiError('period_changed');
        }
        $first = $layer->first_published_at === null;
        if ((int) ($layer->active_revision ?? 0) !== (int) $draft->base_revision || (!$first && $layer->active_revision === null)) {
            throw new ApiError('layer_revision_conflict');
        }
        $content = $this->readContent($draft->digest);
        if ($first && !$content['stickers'] && !array_any($content['strokes'], fn ($stroke) => $stroke['tool'] !== 'eraser')) {
            throw new ApiError('canvas_publication_empty', 422);
        }
        $layers = $this->table('layers')->where('board_id', $board->id)->where('period_id', $board->current_period_id)->whereNotNull('active_revision');
        $position = $first ? (int) (clone $layers)->max('position') + 1 : (int) $layer->position;
        $revision = (int) $layer->latest_revision + 1;
        $this->table('layer_revisions')->insert(['layer_id' => $layer->id, 'revision' => $revision,
            'actor_id' => $actor->id, 'digest' => $draft->digest, 'created_at' => self::now()]);
        $this->history->publish('canvas.layer', (string) $layer->id, [
            'revision' => $revision, 'baseRevision' => (int) $draft->base_revision,
        ], (int) $actor->id);
        $this->refs->replace('canvas.layer_revision', $layer->id.':'.$revision, Kind::Image,
            Content::assets($content), (int) $actor->id);
        $this->table('layers')->where('id', $layer->id)->update(['latest_revision' => $revision, 'active_revision' => $revision,
            'first_published_at' => $layer->first_published_at ?? self::now(), 'position' => $position]);
        $manifest = $this->active($board);
        $grammar = $this->db->getQueryGrammar();
        $strokes = $grammar->wrap('c.strokes');
        $points = $grammar->wrap('c.points');
        $budget = $this->table('layer_revisions as r')->join('ext_canvas_layers as l', function ($join) {
            $join->on('l.id', '=', 'r.layer_id')->on('l.active_revision', '=', 'r.revision');
        })->join('ext_canvas_contents as c', 'c.digest', '=', 'r.digest')->where('l.board_id', $board->id)
            ->selectRaw("SUM($strokes) AS strokes, SUM($points) AS points")->first();
        if (count($manifest) > 500 || $budget->strokes > 20000 || $budget->points > 600000) {
            throw new ApiError('canvas_board_budget', 413);
        }
        $version = $this->saveRevision($board, $actor, 'publish', Input::decode($board->settings), $manifest);
        if ($first) {
            $this->factsChanged($board, [(int) $actor->id]);
        }
        $id = $layer->id.':'.$revision;
        $this->event($board, $actor, 'canvas.layer.published', $id, (string) $actor->id, [
            'board_revision' => $version, 'layer_id' => (string) $layer->id, 'layer_revision' => (string) $revision, 'first_publication' => $first,
        ]);
        $this->deleteDraft($draft);
        return ['publicationId' => $id, 'boardRevision' => $version, 'layerId' => (string) $layer->id,
            'layerRevision' => (string) $revision, 'renderState' => 'pending'];
    }

    public function factsChanged(object $board, array $users): string
    {
        $revision = (int) $board->facts_revision + 1;
        $this->table('boards')->where('id', $board->id)->update(['facts_revision' => $revision]);
        $occurred = self::now();
        foreach (array_chunk(array_unique(array_filter($users)), 200) as $batch) {
            $this->table('fact_changes')->insertOrIgnore(array_map(static fn ($user) => ['board_id' => $board->id, 'user_id' => $user,
                'revision' => $revision, 'occurred_at' => $occurred], $batch));
        }
        return (string) $revision;
    }

    public function event(object $board, ?User $actor, string $kind, string $id, ?string $subject, array $data): void
    {
        Events::record($this->db, $kind, $board->id.':'.$id, (string) ($actor?->id ?? 0), $subject, 'canvas:'.$board->id,
            ['board_id' => (string) $board->id, ...$data]);
    }
}

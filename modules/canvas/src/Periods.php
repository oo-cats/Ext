<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use DateTimeImmutable;
use DateTimeZone;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

final readonly class Periods
{
    public function __construct(private Board $boards, private SettingsRepositoryInterface $siteSettings, private RevisionHistory $history) {}

    public function period(object $board, string $id, bool $lock = false): object
    {
        $query = $this->boards->table('periods')->where('board_id', $board->id)->where('id', $id);
        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('period_unavailable', 404);
    }

    public function current(object $board, bool $lock = false): object
    {
        return $this->period($board, (string) $board->current_period_id, $lock);
    }

    public function list(object $board, User $actor, array $query): array
    {
        $periods = $this->boards->table('periods')->where('board_id', $board->id)->whereNotNull('closed_at');
        if (isset($query['number'])) {
            $periods->where('number', Input::id($query['number'], 'number'));
        }
        if (isset($query['cursor'])) {
            $anchor = $this->period($board, Input::id($query['cursor'], 'cursor'));
            if ($anchor->closed_at === null) {
                Input::bad('cursor');
            }
            $periods->where(fn ($q) => $q->where('closed_at', '<', $anchor->closed_at)->orWhere(
                fn ($tie) => $tie->where('closed_at', $anchor->closed_at)->where('id', '<', $anchor->id)));
        }
        $limit = Input::integer(isset($query['limit']) && is_string($query['limit']) && ctype_digit($query['limit'])
            ? (int) $query['limit'] : ($query['limit'] ?? 30), 'limit', 1, 50);
        $entries = $periods->orderByDesc('closed_at')->orderByDesc('id')->limit($limit + 1)->get();
        $next = $entries->count() > $limit ? (string) $entries[$limit - 1]->id : null;
        $entries = $entries->take($limit);
        $heads = $this->boards->table('board_revisions')->where('board_id', $board->id)
            ->whereIn('revision', $entries->pluck('archive_head_revision'))->get()->keyBy('revision');
        $current = $this->boards->summary($board, $actor);
        if (Board::allow($actor, 'manage')) {
            $current['headLayerCount'] = $this->boards->table('layers')->where('board_id', $board->id)
                ->where('period_id', $board->current_period_id)->whereNotNull('active_revision')->count();
        }
        return [$entries->map(fn ($period) => $this->summary($board, $period, $actor, $heads->get($period->archive_head_revision)))->all(),
            ['nextCursor' => $next, 'current' => $current]];
    }

    public function summary(object $board, object $period, User $actor, ?object $head = null): array
    {
        if ($period->closed_at === null) {
            return $this->boards->summary($board, $actor);
        }
        $head ??= $this->boards->revision($board, $period->archive_head_revision);
        $settings = Input::decode($head->settings);
        $current = Input::decode($board->settings);
        $visible = $period->archive_visible_revision === null ? null : (string) $period->archive_visible_revision;
        $base = 'ext/canvas/boards/'.$board->id.'/periods/'.$period->id;
        return ['id' => (string) $board->id, 'boardId' => (string) $board->id, 'periodId' => (string) $period->id,
            'currentPeriodId' => (string) $board->current_period_id, 'number' => (string) $period->number,
            'title' => $settings['title'], 'key' => $board->key, 'displayOn' => $current['displayOn'],
            'openedAt' => Input::iso($period->opened_at), 'closedAt' => Input::iso($period->closed_at),
            'closeKind' => $period->close_kind, 'sealedRevision' => (string) $period->sealed_revision,
            'headRevision' => (string) $head->revision, 'visibleRevision' => $visible,
            'width' => $settings['width'], 'height' => $settings['height'], 'layerCount' => count(Input::decode($head->manifest)),
            'danmakuSeq' => (string) $period->last_danmaku_seq, 'danmakuOrder' => $current['danmakuOrder'] ?? 'newest',
            'danmakuVisibilityRevision' => (string) $period->danmaku_visibility_revision,
            'danmakuDensity' => $current['danmakuDensity'] ?? 'medium', 'danmakuEnabled' => $current['danmakuEnabled'],
            'settingsRevision' => (int) $board->settings_revision, 'canEdit' => false, 'canDraw' => false, 'canLike' => false,
            'canDanmaku' => false, 'preview' => $visible === null ? null : $base.'/assets/'.$visible.'/desktop',
            'renderState' => $visible !== null ? 'ready' : ($period->archive_render_error ? 'failed' : 'pending')];
    }

    public function revision(object $board, object $period, mixed $requested = null, bool $head = false): object
    {
        $archived = $period->closed_at !== null;
        if (!$archived && (string) $board->current_period_id !== (string) $period->id) {
            throw new ApiError('period_unavailable', 404);
        }
        if (!$archived && !$head) {
            return $this->boards->visible($board, $requested);
        }
        $revision = $archived ? $period->archive_head_revision : $board->head_revision;
        if ($requested !== null && (string) $requested !== (string) $revision) {
            throw new ApiError($head ? 'board_revision_conflict' : 'board_revision_unavailable', $head ? 409 : 404);
        }
        if (!$head && (string) $period->archive_visible_revision !== (string) $revision) {
            throw new ApiError('renderer_pending');
        }
        $row = $this->boards->revision($board, $revision);
        if ((string) $row->period_id !== (string) $period->id) {
            throw new ApiError('board_revision_unavailable', 404);
        }
        return $row;
    }

    public function hasRemovedLayers(object $revision): bool
    {
        $layers = array_column(Input::decode($revision->manifest), 'layerId');
        return $layers && $this->boards->table('period_layer_removals')->where('period_id', $revision->period_id)
            ->whereIn('layer_id', $layers)->exists();
    }

    public function archive(object $board, ?User $actor, ?string $boundary = null): array
    {
        $period = $this->current($board, true);
        if ($period->closed_at !== null) {
            throw new ApiError('period_changed');
        }
        $settings = Input::decode($board->settings);
        $now = $this->boards->databaseNow();
        $ready = (string) $board->head_revision === (string) $board->visible_revision;
        $new = (string) $this->boards->table('periods')->insertGetId(['board_id' => $board->id,
            'number' => (int) $period->number + 1, 'opened_at' => $now]);
        $this->boards->table('periods')->where('id', $period->id)->update(['closed_at' => $now, 'closed_by' => $actor?->id,
            'close_kind' => $boundary === null ? 'manual' : 'scheduled', 'scheduled_boundary_at' => $boundary,
            'sealed_revision' => $board->head_revision, 'archive_head_revision' => $board->head_revision,
            'archive_visible_revision' => $ready ? $board->head_revision : null, 'archive_render_due' => $ready ? null : $now]);
        $this->history->publish('canvas.archive', (string) $period->id, [
            'boardId' => (string) $board->id, 'revision' => (int) $board->head_revision,
        ], $actor?->id, $now);
        $layers = $this->boards->table('layers')->where('board_id', $board->id)->where('period_id', $period->id)->whereNotNull('active_revision');
        $authors = (clone $layers)->distinct()->pluck('author_id')->all();
        $danmakuAuthors = $this->boards->table('danmaku')->where('period_id', $period->id)->whereNotNull('author_id')
            ->where('visibility', 'visible')
            ->distinct()->pluck('author_id')->all();
        $this->boards->discardCurrentDrafts($board);
        $layers->update(['active_revision' => null, 'position' => null]);
        $this->boards->factsChanged($board, [...$authors, ...$danmakuAuthors]);
        $revision = $this->boards->saveRevision($board, $actor, 'archive', $settings, [], true, true,
            periodId: $new, at: $now);
        $next = $this->nextBoundary($this->schedule($settings), $now);
        $this->boards->table('boards')->where('id', $board->id)->update(['next_rollover_at' => $next,
            'render_revision' => null, 'render_token' => null, 'render_due' => null, 'render_error' => null]);
        $generation = (int) $board->generation + 1;
        $this->boards->event($board, $actor, 'canvas.board.changed', $revision, null,
            ['board_revision' => $revision, 'operation' => 'archive', 'generation' => $generation]);
        return ['archivedPeriodId' => (string) $period->id, 'sealedRevision' => (string) $board->head_revision,
            'currentPeriodId' => $new, 'headRevision' => $revision, 'boardRevision' => $revision, 'generation' => $generation,
            'settingsRevision' => (int) $board->settings_revision, 'nextRolloverAt' => Input::iso($next)];
    }

    public function recordRemoval(object $period, string $layer, User $actor, string $revision, ?string $at = null): void
    {
        $this->boards->table('period_layer_removals')->insert(['period_id' => $period->id, 'layer_id' => $layer,
            'actor_id' => $actor->id, 'board_revision' => $revision, 'removed_at' => $at ?? $this->boards->databaseNow()]);
    }

    public function removeArchived(object $board, object $period, User $actor, string $layer, string $expected): array
    {
        $revision = $this->revision($board, $period, $expected, true);
        $before = Input::decode($revision->manifest);
        $manifest = array_values(array_filter($before, fn ($entry) => $entry['layerId'] !== $layer));
        if (count($before) === count($manifest)) {
            throw new ApiError('layer_unavailable', 404);
        }
        $now = $this->boards->databaseNow();
        $target = $this->boards->recordRevision($board, $actor, 'archive_remove', Input::decode($revision->settings), $manifest,
            (string) $period->id, (int) $revision->generation, (string) $revision->revision, $now);
        $this->history->publish('canvas.archive', (string) $period->id, [
            'boardId' => (string) $board->id, 'revision' => (int) $target,
        ], (int) $actor->id, $now);
        $this->recordRemoval($period, $layer, $actor, $target, $now);
        $author = $this->boards->table('layers')->where('id', $layer)->value('author_id');
        $this->boards->factsChanged($board, [(int) $author]);
        $this->boards->table('periods')->where('id', $period->id)->update(['archive_head_revision' => $target,
            'archive_visible_revision' => null, 'archive_render_due' => $now, 'archive_render_error' => null, 'archive_render_token' => null]);
        return ['periodId' => (string) $period->id, 'headRevision' => $target, 'boardRevision' => $target, 'renderState' => 'pending'];
    }

    public function requestRender(object $period): void
    {
        $this->boards->table('periods')->where('id', $period->id)->where('archive_head_revision', $period->archive_head_revision)
            ->whereNull('archive_render_due')->update(['archive_render_due' => $this->boards->databaseNow(),
                'archive_visible_revision' => null, 'archive_render_error' => null]);
    }

    public function noteArchiveAccess(object $period): void
    {
        $yesterday = Board::now(-86400);
        if ($period->archive_accessed_at !== null && $period->archive_accessed_at >= $yesterday) {
            return;
        }
        $this->boards->table('periods')->where('id', $period->id)->where('archive_head_revision', $period->archive_head_revision)
            ->where(fn ($query) => $query->whereNull('archive_accessed_at')->orWhere('archive_accessed_at', '<', $yesterday))
            ->update(['archive_accessed_at' => Board::now()]);
    }

    public function rolloverDue(): int
    {
        $closed = 0;
        $this->boards->table('boards')->whereNotNull('next_rollover_at')->where('next_rollover_at', '<=', $this->boards->databaseNow())
            ->select('id')->chunkById(50, function ($rows) use (&$closed): void {
                foreach ($rows as $candidate) {
                    $closed += (int) $this->boards->db->transaction(function () use ($candidate): bool {
                        $board = $this->boards->table('boards')->where('id', $candidate->id)->lockForUpdate()->first();
                        if ($board === null || $board->next_rollover_at === null || $board->next_rollover_at > $this->boards->databaseNow()) {
                            return false;
                        }
                        $settings = Input::decode($board->settings);
                        if (!$settings['enabled'] || $this->schedule($settings)['mode'] === 'manual') {
                            return false;
                        }
                        $this->archive($board, null, $board->next_rollover_at);
                        return true;
                    }, 3);
                }
            });
        return $closed;
    }

    public function schedule(array $settings): array
    {
        $tz = $this->siteSettings->get('timezone', 'UTC');
        $tz = in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
        return array_replace(['mode' => 'manual', 'timezone' => $tz], $settings['periodSchedule'] ?? []);
    }

    public function nextBoundary(array $schedule, string $now): ?string
    {
        if ($schedule['mode'] === 'manual') {
            return null;
        }
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone($schedule['timezone']);
        $clock = new DateTimeImmutable($now, $utc);
        $date = new DateTimeImmutable($clock->setTimezone($zone)->format('Y-m-d'), $utc);
        $monthly = $schedule['mode'] === 'monthly';
        $boundary = $date->modify($monthly ? 'first day of this month' : 'monday this week');
        $next = $this->localMidnight($boundary, $zone);
        if ($next <= $clock->getTimestamp()) {
            $next = $this->localMidnight($boundary->modify($monthly ? '+1 month' : '+1 week'), $zone);
        }
        return gmdate('Y-m-d H:i:s', $next).'.000000';
    }

    private function localMidnight(DateTimeImmutable $date, DateTimeZone $zone): int
    {
        $wall = $date->getTimestamp();
        $offsets = $zone->getTransitions($wall - 172800, $wall + 172800);
        $prior = $offsets[0]['offset'];
        $candidates = [];
        foreach ($offsets as $item) {
            $start = $item['ts'];
            $offset = $item['offset'];
            if ($start + $prior <= $wall && $wall < $start + $offset) {
                return $start;
            }
            $instant = $wall - $offset;
            if ($zone->getOffset(new DateTimeImmutable('@'.$instant)) === $offset) {
                $candidates[] = $instant;
            }
            $prior = $offset;
        }
        return min($candidates);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Local\Ext\Attachments\Kind;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Canvas owns the published revision, period boundaries, layers and source dependencies. */
final readonly class CoverArtwork
{
    public function __construct(private Board $boards, private Periods $periods, private Artwork $art) {}

    private function community(User $actor): object
    {
        $id = $this->boards->table('boards')->where('key', 'community')->value('id');
        return $this->boards->get((string) $id, $actor);
    }

    public function grant(User $actor, int $catalogue, bool $allow): void
    {
        Board::require($actor, 'manage');
        $id = $this->boards->table('boards')->where('key', 'community')->value('id');
        if (!$id) throw new ApiError('board_unavailable', 404);
        $key = ['board_id' => $id, 'catalogue_id' => $catalogue];
        $table = $this->boards->table('cover_grants');
        if ($allow) {
            $table->insertOrIgnore($key + ['granted_by' => $actor->id, 'granted_at' => Board::now()]);
        } else {
            $table->where($key)->delete();
        }
    }

    private function granted(string $id, ?int $catalogue): bool
    {
        return $catalogue !== null && $this->boards->table('cover_grants')
            ->where(['board_id' => $id, 'catalogue_id' => $catalogue])->exists();
    }

    public function requireUse(User $actor, string $id, ?int $catalogue): void
    {
        if ($actor->isGuest() || ($catalogue !== null && !Board::allow($actor, 'manage') && !$this->granted($id, $catalogue))) {
            throw new ApiError('cover_board_forbidden', 403);
        }
    }

    private static function describe(array $data): array
    {
        return array_intersect_key($data, array_flip(['boardId', 'periodId', 'number', 'width', 'height', 'openedAt', 'closedAt']))
            + ['revision' => $data['visibleRevision'], 'preview' => $data['closedAt'] ? null : $data['preview']];
    }

    public function choices(User $actor, ?int $catalogue, ?string $cursor): array
    {
        $board = $this->community($actor);
        $manager = Board::allow($actor, 'manage');
        $granted = $this->granted((string) $board->id, $catalogue);
        $schedule = $this->periods->schedule(Input::decode($board->settings));
        $current = $this->boards->summary($board, $actor);
        $items = $page = [];
        if ($manager) {
            [$items, $page] = $this->periods->list($board, $actor, ['cursor' => $cursor, 'limit' => 20]);
        }
        return ['current' => $current['visibleRevision'] ? self::describe($current) : null,
            'periods' => array_map(self::describe(...), $items), 'nextCursor' => $page['nextCursor'] ?? null,
            'monthly' => $schedule['mode'] === 'monthly', 'timezone' => $schedule['timezone'],
            'granted' => $granted, 'canManage' => $manager, 'canUse' => !$catalogue || $manager || $granted];
    }

    /** A delegate can resolve only the scheduled boundary supplied by the publication service.
     *  The public picker for arbitrary archived periods stays restricted to board managers.
     */
    public function choose(User $actor, string $boardId, ?int $catalogue, ?string $periodId = null,
        ?string $revision = null, ?string $boundaryUtc = null): array
    {
        $this->requireUse($actor, $boardId, $catalogue);
        $board = $this->boards->get($boardId, $actor);
        if ($boundaryUtc !== null) {
            if (!$catalogue) throw new ApiError('cover_board_forbidden', 403);
            $period = $this->boards->table('periods')->where(['board_id' => $boardId, 'close_kind' => 'scheduled',
                'scheduled_boundary_at' => $boundaryUtc])->whereNotNull('closed_at')->first();
            if (!$period) {
                if ($board->next_rollover_at && substr($board->next_rollover_at, 0, 19) === substr($boundaryUtc, 0, 19)) {
                    throw new ApiError('renderer_pending');
                }
                throw new ApiError('cover_archive_missing', 409);
            }
        } else {
            $period = $periodId === null ? $this->periods->current($board) : $this->periods->period($board, $periodId);
            if ($period->closed_at !== null && !Board::allow($actor, 'manage')) throw new ApiError('cover_board_forbidden', 403);
        }
        $head = $this->periods->revision($board, $period, $revision);
        if ($this->periods->hasRemovedLayers($head)) throw new ApiError('cover_unavailable', 404);
        $settings = Input::decode($head->settings);
        $info = ['boardId' => $boardId, 'periodId' => (string) $period->id, 'number' => (string) $period->number,
            'revision' => (string) $head->revision, 'width' => $settings['width'], 'height' => $settings['height']];
        return [$info, $period, $head];
    }

    /** Resolve only the public composite and its provenance. Never expose draft/individual layers to an editor. */
    public function snapshot(array $choice): array
    {
        [$info, $period, $head] = $choice;
        $path = $this->art->file(Artwork::key($head, 'full'));
        if (!$path) {
            if ($period->closed_at !== null) $this->periods->requestRender($period);
            throw new ApiError('renderer_pending');
        }
        $manifest = Input::decode($head->manifest);
        $keys = array_map(static fn ($item) => $item['layerId'].':'.$item['layerRevision'], $manifest);
        $assets = $this->boards->refs->forSubjects('canvas.layer_revision', $keys)[Kind::Image->value] ?? [];
        $background = Input::decode($head->settings)['background']['attachmentId'] ?? null;
        if ($background) $assets[] = $background;
        $info['layers'] = array_column($manifest, 'layerId');
        $info['dependencies'] = array_values(array_unique($assets));
        return [$info, $path];
    }

    /** A later painting does not invalidate a signed edition. A moderation removal always does. */
    public function valid(array $sources, array $active): array
    {
        if (!$sources) return [];
        $removed = $this->boards->table('period_layer_removals')
            ->whereIntegerInRaw('period_id', array_unique(array_column($sources, 'periodId')))->pluck('layer_id')->flip()->all();
        $valid = [];
        foreach ($sources as $key => $source) {
            foreach ($source['layers'] as $layer) if (isset($removed[$layer])) continue 2;
            foreach ($source['dependencies'] as $id) if (!isset($active[$id])) continue 2;
            $valid[$key] = true;
        }
        return $valid;
    }
}

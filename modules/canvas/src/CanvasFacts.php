<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class CanvasFacts
{
    public const DANMAKU_LIKERS = 'canvas.current_danmaku_likers';
    public const NAMES = ['canvas.current_publications', 'canvas.current_likes_received', self::DANMAKU_LIKERS];

    public function __construct(private Board $boards) {}

    public function read(string $name, User $actor, array $subjects, string $boardId, array $window,
        string $asOf, bool $formal = false): array
    {
        $subjects = array_values(array_unique(array_map('strval', $subjects)));
        if ($subjects === []) {
            return [];
        }
        if (!$formal && $this->boards->db->transactionLevel() === 0) {
            return $this->boards->db->transaction(fn () => $this->read($name, $actor, $subjects, $boardId, $window, $asOf));
        }
        try {
            $board = $this->boards->get($boardId, $actor, $formal);
        } catch (ApiError) {
            return array_fill_keys($subjects, ['state' => 'unknown', 'reason' => 'fact_unavailable']);
        }
        if (!$board->facts_ready) {
            return array_fill_keys($subjects, ['state' => 'unknown', 'reason' => 'history_coverage_unverified']);
        }
        $period = $name === self::DANMAKU_LIKERS ? (string) $board->current_period_id : null;
        $result = [];
        foreach (array_chunk($subjects, 100) as $ids) {
            $visible = User::query()->whereVisibleTo($actor)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $counts = $period === null
                ? $this->layerCounts($name, $boardId, $visible, $window, $asOf, $formal)
                : $this->danmakuLikerCounts($period, $visible, $window, $asOf, $formal);
            foreach ($ids as $id) {
                if (!in_array($id, $visible, true)) {
                    $result[$id] = ['state' => 'unknown', 'reason' => 'subject_unavailable'];
                    continue;
                }
                $amount = (int) ($counts[$id] ?? 0);
                $result[$id] = ['state' => 'known', 'value' => $amount, 'proof' => ['boardId' => $boardId,
                    'factsRevision' => (string) $board->facts_revision, 'version' => 1, 'window' => $window, 'asOf' => $asOf, 'count' => $amount,
                    ...($period === null ? [] : ['periodId' => $period])]];
            }
        }
        return $result;
    }

    private function layerCounts(string $name, string $board, array $authors, array $window, string $asOf, bool $formal): array
    {
        $query = $this->boards->table('layers as layer')->where('layer.board_id', $board)
            ->whereNotNull('layer.active_revision')->whereIn('layer.author_id', $authors);
        $field = 'layer.first_published_at';
        if ($name === self::NAMES[1]) {
            $query->join('ext_canvas_likes as likes', 'likes.layer_id', '=', 'layer.id')
                ->whereColumn('likes.user_id', '!=', 'layer.author_id')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('users')->whereColumn('users.id', 'likes.user_id'));
            $field = 'likes.created_at';
        }
        self::during($query, $field, $window, $asOf);
        return $formal ? $query->select('layer.author_id')->sharedLock()->get()->countBy('author_id')->all()
            : $query->select('layer.author_id')->selectRaw('count(*) as total')->groupBy('layer.author_id')->pluck('total', 'author_id')->all();
    }

    private function danmakuLikerCounts(string $period, array $authors, array $window, string $asOf, bool $formal): array
    {
        $query = $this->boards->table('danmaku as message')->where('message.period_id', $period)
            ->where('message.visibility', 'visible')
            ->whereIn('message.author_id', $authors)
            ->join('ext_canvas_danmaku_likes as likes', fn ($join) => $join->on('likes.period_id', '=', 'message.period_id')
                ->on('likes.seq', '=', 'message.seq'))
            ->join('users as voter', 'voter.id', '=', 'likes.user_id')
            ->whereColumn('likes.user_id', '!=', 'message.author_id');
        self::during($query, 'likes.created_at', $window, $asOf);

        // Formal counts must read current rows even if the surrounding task transaction has an older snapshot.
        if ($formal) {
            $query->sharedLock();
        }
        $voter = $query->getGrammar()->wrap('likes.user_id');
        return $query->select('message.author_id')->selectRaw("count(distinct $voter) as total")
            ->groupBy('message.author_id')->pluck('total', 'author_id')->all();
    }

    private static function during(Builder $query, string $field, array $window, string $asOf): void
    {
        $query->where($field, '<=', self::sql($asOf))
            ->when($window['from'] ?? null, fn ($q, $from) => $q->where($field, '>=', self::sql($from)))
            ->when($window['until'] ?? null, fn ($q, $until) => $q->where($field, '<', self::sql($until)));
    }

    private static function sql(string $utc): string
    {
        return str_replace('T', ' ', rtrim($utc, 'Z'));
    }

    public function inspect(string $board, User $actor, array $query, array $body, bool $admin): array
    {
        Api::authorize($actor);
        if ($admin && !Board::allow($actor, 'manage') && !$actor->hasPermission('local-ext.tasks.manage')) {
            throw new ApiError('permission_denied', 403);
        }
        $ids = $admin ? array_map(fn ($id) => Input::id($id, 'subjectIds'), Input::list($body['subjectIds'] ?? null, 'subjectIds', 100))
            : [(string) $actor->id];
        $args = $admin ? $body : $query;
        $window = ['from' => Input::time($args['from'] ?? null, 'from'), 'until' => Input::time($args['until'] ?? null, 'until')];
        if ($window['from'] !== null && $window['until'] !== null && $window['from'] >= $window['until']) {
            Input::bad('until');
        }
        $asOf = Input::iso(Board::now());
        $rows = [];
        $this->boards->db->transaction(function () use ($actor, $ids, $board, $window, $asOf, &$rows) {
            foreach (self::NAMES as $name) {
                foreach ($this->read($name, $actor, $ids, $board, $window, $asOf) as $id => $value) {
                    unset($value['proof']);
                    $rows[$id][$name] = $value;
                }
            }
        });
        return ['boardId' => $board, ...$window, 'asOf' => $asOf, 'rows' => (object) $rows];
    }
}

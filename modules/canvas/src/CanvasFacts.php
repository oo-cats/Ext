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
        [$art, $metric] = match ($name) {
            self::NAMES[0] => [true, 'published'],
            self::NAMES[1] => [true, 'likes'],
            self::DANMAKU_LIKERS => [false, 'likers'],
        };
        return $this->counts($art, ['boardId' => $boardId, 'edition' => 'current', 'metric' => $metric],
            $actor, $subjects, $window, $asOf, $formal);
    }

    public function counts(bool $art, array $params, User $actor, array $subjects, array $window,
        string $asOf, bool $formal): array
    {
        $boardId = $params['boardId'];
        $subjects = array_values(array_unique(array_map('strval', $subjects)));
        if ($subjects === []) {
            return [];
        }
        if (!$formal && $this->boards->db->transactionLevel() === 0) {
            return $this->boards->db->transaction(fn () => $this->counts($art, $params, $actor, $subjects, $window, $asOf, false));
        }
        try {
            $board = $this->boards->get($boardId, $actor, $formal);
        } catch (ApiError) {
            return array_fill_keys($subjects, ['state' => 'unknown', 'reason' => 'fact_unavailable']);
        }
        if (!$board->facts_ready) {
            return array_fill_keys($subjects, ['state' => 'unknown', 'reason' => 'history_coverage_unverified']);
        }
        $period = $params['edition'] === 'current' ? (string) $board->current_period_id : null;
        if ($params['edition'] === 'number') {
            $period = $this->boards->table('periods')->where('board_id', $boardId)->where('number', $params['number'])->value('id');
            if ($period === null) {
                return array_fill_keys($subjects, ['state' => 'unknown', 'reason' => 'canvas_period_unavailable']);
            }
            $period = (string) $period;
        }
        $result = [];
        foreach (array_chunk($subjects, 100) as $ids) {
            $visible = User::query()->whereVisibleTo($actor)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $counts = $this->aggregate($art, $params, $period, $visible, $window, $asOf, $formal);
            $visible = array_fill_keys($visible, true);
            foreach ($ids as $id) {
                if (!isset($visible[$id])) {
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

    private function aggregate(bool $art, array $params, ?string $period, array $authors, array $window,
        string $asOf, bool $formal): array
    {
        $query = $this->boards->table(($art ? 'layers' : 'danmaku').' as item')
            ->whereIn('item.author_id', $authors);
        if ($period !== null) {
            $query->where('item.period_id', $period);
        }
        if ($params['edition'] !== 'current') {
            $query->join('ext_canvas_periods as p', 'p.id', '=', 'item.period_id')->where('p.board_id', $params['boardId']);
        }
        if ($art) {
            $query->where('item.board_id', $params['boardId'])->whereNotNull('item.first_published_at');
            if ($params['edition'] === 'current') {
                $query->whereNotNull('item.active_revision');
            } else {
                // A rolled-back or moderated layer may have been published but absent at archive time.
                $grammar = $query->getGrammar();
                $manifest = $grammar->wrap('r.manifest');
                $id = $grammar->wrap('item.id');
                $query->leftJoin('ext_canvas_board_revisions as r', fn ($join) => $join->on('r.board_id', '=', 'p.board_id')
                    ->on('r.period_id', '=', 'p.id')->on('r.revision', '=', 'p.archive_head_revision'))
                    ->where(fn ($q) => $q->whereNotNull('item.active_revision')
                        ->orWhereRaw("JSON_CONTAINS($manifest, JSON_OBJECT('layerId', CAST($id AS CHAR)))"));
            }
        } else {
            $query->where('item.visibility', 'visible');
        }

        $likes = $art ? 'ext_canvas_likes as vote' : 'ext_canvas_danmaku_likes as vote';
        $match = static fn ($q) => $art ? $q->whereColumn('vote.layer_id', 'item.id')
            : $q->whereColumn('vote.period_id', 'item.period_id')->whereColumn('vote.seq', 'item.seq');
        $eligible = static fn ($q) => $q->join('users as voter', 'voter.id', '=', 'vote.user_id')
            ->whereColumn('vote.user_id', '<>', 'item.author_id');
        $count = 'COUNT(*)';
        if ($params['metric'] === 'published') {
            self::during($query, $art ? 'item.first_published_at' : 'item.sent_at', $window, $asOf, !$art);
            if (isset($params['minimumLikes'])) {
                $query->where(function ($sub) use ($likes, $match, $eligible, $asOf, $formal) {
                    $match($sub->from($likes));
                    $eligible($sub)->where('vote.created_at', '<=', self::sql($asOf))->selectRaw('COUNT(*)');
                    if ($formal) {
                        $sub->sharedLock();
                    }
                }, '>=', $params['minimumLikes']);
            }
        } else {
            $query->join($likes, $match);
            $eligible($query);
            self::during($query, 'vote.created_at', $window, $asOf);
            if ($params['metric'] === 'likers') {
                $count = 'COUNT(DISTINCT '.$query->getGrammar()->wrap('vote.user_id').')';
            }
        }
        if ($formal) {
            $query->sharedLock();
        }
        return $query->select('item.author_id')->selectRaw($count.' AS total')
            ->groupBy('item.author_id')->pluck('total', 'author_id')->all();
    }

    private static function during(Builder $query, string $field, array $window, string $asOf, bool $micros = false): void
    {
        $query->where($field, '<=', self::sql($asOf).($micros ? '.999999' : ''))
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

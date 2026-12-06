<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Http\SlugManager;
use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Danmaku
{
    private const AUTHOR_INTERVAL = 3_000_000;
    private const BOARD_INTERVAL = 150_000;

    public function __construct(private Board $boards, private Periods $periods, private SlugManager $slugs) {}

    public function send(object $board, User $actor, array $body): array
    {
        Board::require($actor, 'danmaku');
        Input::fields($body, ['periodId', 'requestId', 'text'], ['periodId', 'requestId', 'text']);
        $periodId = Input::id($body['periodId'], 'periodId');
        $requestId = str_replace('-', '', Input::requestId($body['requestId']));
        $text = self::normalizeText($body['text']);

        return $this->boards->db->transaction(function () use ($board, $actor, $periodId, $requestId, $text): array {
            $board = $this->boards->get((string) $board->id, $actor, true);
            Board::require($actor, 'danmaku');
            $period = $this->periods->period($board, $periodId, true);
            $rows = $this->boards->table('danmaku')->where('period_id', $periodId);
            $authored = (clone $rows)->where('author_id', $actor->id);
            $prior = (clone $authored)->where('request_id', $requestId)->lockForUpdate()->first();
            if ($prior !== null) {
                if ($prior->text !== $text) {
                    throw new ApiError('request_id_conflict');
                }
                return self::receipt($periodId, (string) $prior->seq, $prior->sent_at);
            }
            if ((string) $board->current_period_id !== $periodId || $period->closed_at !== null) {
                throw new ApiError('period_changed');
            }
            if (!Input::decode($board->settings)['danmakuEnabled']) {
                throw new ApiError('stream_unavailable', 403);
            }
            $now = $this->boards->databaseNow();
            $this->boards->assertWritable($board, $now);
            $clock = self::micros($now);
            $last = (clone $rows)->where('seq', $period->last_danmaku_seq)->value('sent_at');
            $lastByAuthor = $authored->orderByDesc('seq')->value('sent_at');
            $remaining = max(
                $last === null ? 0 : self::micros($last) + self::BOARD_INTERVAL - $clock,
                $lastByAuthor === null ? 0 : self::micros($lastByAuthor) + self::AUTHOR_INTERVAL - $clock,
            );
            if ($remaining > 0) {
                throw new ApiError('rate_limited', 429, meta: ['retryAfter' => (int) ceil($remaining / 1_000_000)]);
            }

            $seq = (int) $period->last_danmaku_seq + 1;
            $this->boards->table('danmaku')->insert(['period_id' => $periodId, 'seq' => $seq, 'author_id' => $actor->id,
                'request_id' => $requestId, 'text' => $text, 'sent_at' => $now, 'shuffle_key' => random_int(0, PHP_INT_MAX)]);
            $this->boards->table('periods')->where('id', $periodId)->update(['last_danmaku_seq' => $seq]);
            return self::receipt($periodId, (string) $seq, $now);
        }, 3);
    }

    /** The caller authorizes the actor and holds the board lock for the write. */
    public function like(object $board, User $actor, string $periodId, string $seq, array $body): array
    {
        Input::fields($body, ['liked'], ['liked']);
        $liked = Input::flag($body['liked'], 'liked');
        $seq = Input::id($seq, 'seq');
        if ((string) $board->current_period_id !== $periodId || $this->periods->period($board, $periodId, true)->closed_at !== null) {
            throw new ApiError('period_changed');
        }
        if (!Input::decode($board->settings)['danmakuEnabled']) {
            throw new ApiError('stream_unavailable', 403);
        }
        $now = $this->boards->databaseNow();
        $this->boards->assertWritable($board, $now);
        $author = $this->boards->table('danmaku')->where('period_id', $periodId)->where('seq', $seq)
            ->where('visibility', 'visible')->sharedLock()->value('author_id');
        if ($author === null) {
            throw new ApiError('danmaku_unavailable', 404);
        }
        if ((int) $author === (int) $actor->id) {
            throw new ApiError('self_like', 422);
        }
        if (!$this->boards->db->table('users')->where('id', $actor->id)->sharedLock()->first(['id'])) {
            throw new ApiError('authentication_required', 401);
        }

        $target = ['period_id' => $periodId, 'seq' => $seq];
        $vote = $target + ['user_id' => $actor->id];
        $likes = $this->boards->table('danmaku_likes');
        $changed = $liked ? $likes->insertOrIgnore($vote + ['created_at' => substr($now, 0, 19)]) : $likes->where($vote)->delete();
        if ($changed) {
            $this->boards->factsChanged($board, [(int) $author]);
        }
        return ['id' => $periodId.':'.$seq, 'periodId' => $periodId, 'seq' => $seq,
            'likeCount' => $this->boards->table('danmaku_likes')->where($target)->sharedLock()->count(), 'likedByMe' => $liked, 'canLike' => true];
    }

    /** The caller holds the board lock and verifies access to the archived post, if any. */
    public function withdraw(object $board, User $actor, string $periodId, string $seq, array $body): array
    {
        Input::fields($body, []);
        return $this->changeVisibility($board, $actor, $periodId, $seq, 'withdrawn', null);
    }

    /** The caller verifies the management permission and holds the board lock. */
    public function moderate(object $board, User $actor, string $periodId, string $seq, array $body): array
    {
        Input::fields($body, ['visible', 'reason'], ['visible', 'reason']);
        $visible = Input::flag($body['visible'], 'visible');
        $reason = Input::text(is_string($body['reason']) ? trim($body['reason']) : $body['reason'], 'reason', 240);
        $result = $this->changeVisibility($board, $actor, $periodId, $seq, $visible ? 'visible' : 'hidden', $reason);
        $result['reason'] = $result['change'] !== null ? $reason : $this->boards->table('danmaku_actions')
            ->where(['period_id' => $periodId, 'seq' => $result['seq']])->orderByDesc('id')->value('reason');

        return $result;
    }

    private function changeVisibility(object $board, User $actor, string $periodId, string $seq, string $visibility, ?string $reason): array
    {
        $period = $this->periods->period($board, $periodId, true);
        $seq = Input::id($seq, 'seq');
        $target = ['period_id' => $periodId, 'seq' => $seq];
        $query = $this->boards->table('danmaku')->where($target);
        $row = $query->lockForUpdate()->first();
        if (!$row || ($visibility === 'withdrawn' && (int) $row->author_id !== (int) $actor->id)) {
            throw new ApiError('danmaku_unavailable', 404);
        }
        if ($row->visibility === 'withdrawn' && $visibility !== 'withdrawn') {
            throw new ApiError('danmaku_withdrawn');
        }

        $revision = (int) $period->danmaku_visibility_revision;
        $change = null;
        if ($row->visibility !== $visibility) {
            $now = $this->boards->databaseNow();
            $wasVisible = $row->visibility === 'visible';
            $visible = $visibility === 'visible';
            $query->update(['visibility' => $visibility]);
            if ($wasVisible !== $visible) {
                ++$revision;
                $this->boards->table('periods')->where('id', $periodId)->update(['danmaku_visibility_revision' => $revision]);
                $change = ['seq' => $seq, 'visible' => $visible];
                if ($period->closed_at === null && (string) $board->current_period_id === $periodId && $row->author_id !== null) {
                    $this->boards->factsChanged($board, [(int) $row->author_id]);
                }
            }
            $this->boards->table('danmaku_actions')->insert($target + [
                'visibility_revision' => $change === null ? null : $revision,
                'actor_id' => $actor->id, 'reason' => $reason, 'visibility' => $visibility, 'created_at' => $now,
            ]);
        }

        return ['id' => $periodId.':'.$seq, 'periodId' => $periodId, 'seq' => $seq, 'visibility' => $visibility,
            'visibilityRevision' => (string) $revision, 'change' => $change];
    }

    public function managementPage(User $actor, string $periodId, array $query): array
    {
        Input::fields($query, ['cursor', 'limit', 'visibility', 'author', 'seq']);
        $limit = isset($query['limit']) ? min(50, Input::amount($query['limit'], 'limit')) : 30;
        $rows = $this->boards->table('danmaku')->where('period_id', $periodId);
        if (isset($query['visibility'])) {
            $rows->where('visibility', Input::option($query['visibility'], 'visibility', ['visible', 'hidden', 'withdrawn']));
        }
        if (isset($query['author'])) {
            $rows->where('author_id', Input::id($query['author'], 'author'));
        }
        if (isset($query['seq'])) {
            $rows->where('seq', Input::id($query['seq'], 'seq'));
        }
        if (isset($query['cursor'])) {
            $rows->where('seq', '<', Input::id($query['cursor'], 'cursor'));
        }
        $batch = $rows->orderByDesc('seq')->limit($limit + 1)->get()->all();
        $page = array_slice($batch, 0, $limit);
        $data = $this->project($page, $periodId, $actor, false, false);
        if ($page !== []) {
            $actions = $this->boards->table('danmaku_actions');
            $latest = (clone $actions)->where('period_id', $periodId)->whereIn('seq', array_column($page, 'seq'))
                ->groupBy('seq')->selectRaw('MAX(id)');
            $bySeq = $actions->whereIn('id', $latest)->get()->keyBy('seq');
            foreach ($page as $index => $row) {
                $action = $bySeq[$row->seq] ?? null;
                $data[$index] += [
                    'authorId' => $row->author_id === null ? null : (string) $row->author_id,
                    'visibility' => $row->visibility,
                    'lastAction' => $action === null ? null : ['reason' => $action->reason,
                        'actorId' => (string) $action->actor_id, 'at' => Input::iso($action->created_at)],
                ];
            }
        }
        return ['data' => $data, 'meta' => ['nextCursor' => count($batch) > $limit ? (string) $page[$limit - 1]->seq : null]];
    }

    public function page(object $board, User $actor, object $period, array $query): array
    {
        if (!$actor->hasPermission('viewForum')) {
            throw new ApiError('board_unavailable', 404);
        }
        $settings = Input::decode($board->settings);
        if (!$settings['danmakuEnabled']) {
            throw new ApiError('stream_unavailable', 403);
        }
        if (isset($query['mine'])) {
            return $this->ownPage($actor, $period, $query);
        }
        $periodId = (string) $period->id;
        Input::fields($query, ['afterSeq', 'cursor', 'limit', 'includeLikes', 'seq']);
        $limit = isset($query['limit']) ? min(50, Input::amount($query['limit'], 'limit')) : 30;
        $rows = $this->boards->table('danmaku')->where('period_id', $periodId)->where('visibility', 'visible');
        $head = (int) $period->last_danmaku_seq;
        $meta = ['periodId' => $periodId, 'visibilityRevision' => (string) $period->danmaku_visibility_revision];
        $includeLikes = Input::option($query['includeLikes'] ?? '0', 'includeLikes', ['0', '1']) === '1';
        $canLike = $includeLikes && $period->closed_at === null && (string) $board->current_period_id === $periodId
            && Board::allow($actor, 'like');

        if (isset($query['seq'])) {
            if (!$includeLikes || isset($query['afterSeq']) || isset($query['cursor'])) {
                Input::bad('seq');
            }
            $entry = $rows->where('seq', Input::id($query['seq'], 'seq'))->where('seq', '<=', $head)->first();
            return ['data' => $this->project($entry === null ? [] : [$entry], $periodId, $actor, true, $canLike),
                'meta' => $meta];
        }

        if (isset($query['afterSeq'])) {
            if (isset($query['cursor'])) {
                Input::bad('cursor');
            }
            $after = Input::amount($query['afterSeq'], 'afterSeq', true);
            if ($after > $head) {
                Input::bad('afterSeq');
            }
            $batch = $rows->where('seq', '>', $after)->where('seq', '<=', $head)->orderBy('seq')->limit($limit + 1)->get()->all();
            $page = array_slice($batch, 0, $limit);
            $more = count($batch) > $limit;
            return ['data' => $this->project($page, $periodId, $actor, $includeLikes, $canLike), 'meta' => $meta + [
                'throughSeq' => (string) ($more ? $page[$limit - 1]->seq : $head), 'hasMore' => $more]];
        }

        $order = $settings['danmakuOrder'] ?? 'newest';
        $binding = [(string) $board->id, $periodId, (string) $board->settings_revision, $order];
        $cursor = $query['cursor'] ?? null;
        [$through, $last, $pivot, $lastKey] = $cursor === null
            ? [$head, null, $order === 'random' ? random_int(0, PHP_INT_MAX) : null, null]
            : self::parseCursor($cursor, $binding, $head, $order === 'random');
        $rows->where('seq', '<=', $through);
        if ($order === 'random') {
            $batch = self::randomPage($rows, $pivot, $lastKey, $last, $limit + 1);
        } else {
            $oldest = $order === 'oldest';
            $batch = $rows->when($last !== null, fn (Builder $builder) => $builder->where('seq', $oldest ? '>' : '<', $last))
                ->orderBy('seq', $oldest ? 'asc' : 'desc')->limit($limit + 1)->get()->all();
        }
        $page = array_slice($batch, 0, $limit);
        $next = null;
        if (count($batch) > $limit) {
            $tail = $page[array_key_last($page)];
            $next = rtrim(strtr(base64_encode(Input::json([...$binding, (string) $through, (string) $tail->seq,
                $pivot === null ? null : (string) $pivot, $pivot === null ? null : (string) $tail->shuffle_key])), '+/', '-_'), '=');
        }
        return ['data' => $this->project($page, $periodId, $actor, $includeLikes, $canLike), 'meta' => $meta + [
            'roundThroughSeq' => (string) $through, 'order' => $order, 'nextCursor' => $next]];
    }

    private function ownPage(User $actor, object $period, array $query): array
    {
        Api::authorize($actor);
        Input::fields($query, ['mine', 'cursor', 'limit'], ['mine']);
        Input::option($query['mine'], 'mine', ['1']);
        $periodId = (string) $period->id;
        $limit = isset($query['limit']) ? min(50, Input::amount($query['limit'], 'limit')) : 30;
        $rows = $this->boards->table('danmaku')->forceIndex('ext_canvas_danmaku_author')
            ->where('author_id', $actor->id)->where('period_id', $periodId);
        if (isset($query['cursor'])) {
            $rows->where('seq', '<', Input::id($query['cursor'], 'cursor'));
        }
        $batch = $rows->select('seq', 'sent_at', 'visibility')
            ->selectRaw("CASE WHEN visibility = 'visible' THEN text END AS visible_text")
            ->orderByDesc('seq')->limit($limit + 1)->get()->all();
        $page = array_slice($batch, 0, $limit);

        return ['data' => array_map(static fn (object $row) => [
            'id' => $periodId.':'.$row->seq, 'seq' => (string) $row->seq, 'sentAt' => Input::iso($row->sent_at),
            'visibility' => $row->visibility, ...($row->visibility === 'visible' ? ['text' => $row->visible_text] : []),
        ], $page), 'meta' => [
            'periodId' => $periodId, 'visibilityRevision' => (string) $period->danmaku_visibility_revision,
            'nextCursor' => count($batch) > $limit ? (string) $page[$limit - 1]->seq : null,
        ]];
    }

    private static function randomPage(Builder $rows, int $pivot, ?int $lastKey, ?int $last, int $limit): array
    {
        $read = static function (string $operator, int $take, ?int $resumeKey, ?int $resumeSeq) use ($rows, $pivot): array {
            return (clone $rows)->forceIndex('ext_canvas_danmaku_visible_shuffle')->where('shuffle_key', $operator, $pivot)
                ->when($resumeKey !== null, fn (Builder $builder) => $builder->where(fn (Builder $key) => $key
                    ->where('shuffle_key', '>', $resumeKey)
                    ->orWhere(fn (Builder $tie) => $tie->where('shuffle_key', $resumeKey)->where('seq', '>', $resumeSeq))))
                ->orderBy('shuffle_key')->orderBy('seq')->limit($take)->get()->all();
        };
        if ($lastKey !== null && $lastKey < $pivot) {
            return $read('<', $limit, $lastKey, $last);
        }
        $first = $read('>=', $limit, $lastKey, $last);
        return count($first) === $limit ? $first : [...$first, ...$read('<', $limit - count($first), null, null)];
    }

    private static function parseCursor(mixed $cursor, array $binding, int $head, bool $random): array
    {
        if (!is_string($cursor) || strlen($cursor) > 256 || !preg_match('/^[A-Za-z0-9_-]+$/D', $cursor)) {
            Input::bad('cursor');
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        try {
            $entry = $decoded === false ? [] : Input::decode($decoded);
        } catch (\JsonException | \TypeError) {
            Input::bad('cursor');
        }
        if (!array_is_list($entry) || count($entry) !== 8) {
            Input::bad('cursor');
        }
        if (array_slice($entry, 0, 4) !== $binding) {
            throw new ApiError('danmaku_cursor_changed');
        }
        $through = Input::amount($entry[4], 'cursor');
        $last = Input::amount($entry[5], 'cursor');
        if ($last > $through || $through > $head || (!$random && ($entry[6] !== null || $entry[7] !== null))) {
            Input::bad('cursor');
        }
        return [$through, $last, $random ? Input::amount($entry[6], 'cursor', true) : null,
            $random ? Input::amount($entry[7], 'cursor', true) : null];
    }

    private function project(array $rows, string $periodId, User $actor, bool $includeLikes, bool $canLike): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'author_id'))));
        $authors = $ids === [] ? [] : User::query()->whereVisibleTo($actor)->whereIn('id', $ids)->get()->keyBy('id')->all();
        $slugger = $this->slugs->forResource(User::class);
        $likes = $includeLikes && $rows !== [] ? $this->boards->table('danmaku_likes')->where('period_id', $periodId)
            ->whereIn('seq', array_column($rows, 'seq'))->groupBy('seq')->select('seq')
            ->selectRaw('COUNT(*) AS total, MAX(CASE WHEN user_id = ? THEN 1 ELSE 0 END) AS liked', [$actor->id ?? 0])
            ->get()->keyBy('seq')->all() : [];
        return array_map(static function (object $row) use ($periodId, $authors, $slugger, $actor, $includeLikes, $canLike, $likes): array {
            $author = $authors[$row->author_id] ?? null;
            return ['id' => $periodId.':'.$row->seq, 'seq' => (string) $row->seq, 'text' => $row->text,
                'sentAt' => Input::iso($row->sent_at), 'author' => $author === null ? null :
                    ['displayName' => $author->display_name, 'username' => $slugger->toSlug($author)],
                'canWithdraw' => !$actor->isGuest() && $row->author_id !== null && (int) $row->author_id === (int) $actor->id,
                ...($includeLikes ? ['likeCount' => (int) ($likes[$row->seq]->total ?? 0), 'likedByMe' => (bool) ($likes[$row->seq]->liked ?? false),
                    'canLike' => $canLike && $row->author_id !== null && (int) $row->author_id !== (int) $actor->id] : [])];
        }, $rows);
    }

    private static function receipt(string $periodId, string $seq, string $sentAt): array
    {
        return ['periodId' => $periodId, 'id' => $periodId.':'.$seq, 'seq' => $seq, 'sentAt' => Input::iso($sentAt)];
    }

    private static function micros(string $time): int
    {
        return (int) (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->format('Uu');
    }

    private static function normalizeText(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 640 || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value)) {
            Input::bad('text', 'invalid_danmaku');
        }
        $text = preg_replace('/^[\p{Z}\x{FEFF}]+|[\p{Z}\x{FEFF}]+$/u', '', $value);
        if ($text === '' || mb_strlen($text, 'UTF-8') > 80) {
            Input::bad('text', 'invalid_danmaku');
        }
        return $text;
    }
}

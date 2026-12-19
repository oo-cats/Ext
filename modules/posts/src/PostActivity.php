<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Wiki\WikiPost;

final readonly class PostActivity
{
    public function __construct(private ConnectionInterface $db, private Tokens $tokens) {}

    public function find(User $actor, string $id, bool $lock = false): CommentPost
    {
        $query = Post::query()->whereVisibleTo($actor)->where('posts.type', CommentPost::$type)->whereNull('posts.hidden_at');
        $post = ($lock ? $query->lockForUpdate() : $query)->find($id);
        if (!$post instanceof CommentPost) {
            throw new ApiError('post_not_found', 404);
        }

        return $post;
    }

    public static function isWiki(CommentPost $post): bool
    {
        return WikiPost::isWikiPost($post);
    }

    public static function allowed(User $actor, CommentPost $post, string $action): bool
    {
        return !$actor->isGuest() && $post->user_id !== null && (int) $actor->id !== (int) $post->user_id
            && $actor->hasPermission('local-ext.posts.'.$action);
    }

    public static function contentHash(CommentPost $post): string
    {
        return hash('sha256', (string) $post->parsed_content);
    }

    public function metrics(string|int $id): ?object
    {
        return $this->db->table('ext_post_activity')->where('post_id', $id)->first();
    }

    /** The caller locks the parent post before changing its aggregate. */
    public function storeMetrics(string|int $id, array $values): void
    {
        $this->db->table('ext_post_activity')->upsert([['post_id' => $id, ...$values]], ['post_id'], array_keys($values));
    }

    public function decorate(User $actor, iterable $posts): void
    {
        $comments = [];
        $firsts = [];
        foreach ($posts as $post) {
            if ($post instanceof CommentPost && $post->hidden_at === null) {
                $comments[$post->id] = $post;
                if ((int) $post->number === 1) {
                    $firsts[] = $post->discussion_id;
                }
            }
        }
        if ($comments === []) {
            return;
        }
        $wiki = $firsts === [] ? [] : WikiPost::discussions()->whereIntegerInRaw('discussions.id', $firsts)
            ->pluck('id')->flip()->all();
        $metrics = $this->db->table('ext_post_activity')->whereIntegerInRaw('post_id', array_keys($comments))->get()->keyBy('post_id');
        $saved = $actor->isGuest() ? [] : $this->db->table('ext_post_bookmarks')->where('user_id', $actor->id)
            ->whereIntegerInRaw('post_id', array_keys($comments))->pluck('post_id')->flip()->all();
        foreach ($comments as $post) {
            if (!$actor->isGuest()) $post->setAttribute('ext_bookmarked', isset($saved[$post->id]));
            $isWiki = (int) $post->number === 1 && isset($wiki[$post->discussion_id]);
            $post->setAttribute('ext_post_activity', self::counts($metrics->get($post->id), $isWiki) + [
                'canTip' => self::allowed($actor, $post, 'tip'),
                'contentHash' => $isWiki || $actor->isGuest() ? null : self::contentHash($post),
            ]);
        }
    }

    private static function counts(?object $counts, bool $isWiki): array
    {
        $count = $isWiki ? 0 : (int) ($counts->rating_count ?? 0);

        return ['postRating' => !$isWiki, 'count' => $count, 'tipCount' => (int) ($counts->tip_count ?? 0),
            'average' => $count === 0 ? null : round((int) $counts->rating_sum / $count / 100, 2)];
    }

    public function summary(User $actor, CommentPost $post): array
    {
        $wiki = self::isWiki($post);
        $hash = $wiki || $actor->isGuest() ? null : self::contentHash($post);
        $vote = $hash === null ? null : $this->db->table('ext_post_ratings')->where(['post_id' => $post->id, 'user_id' => $actor->id])->first();

        return self::counts($this->metrics($post->id), $wiki) + [
            'contentHash' => $hash, 'canRate' => !$wiki && self::allowed($actor, $post, 'rate'),
            'canTip' => self::allowed($actor, $post, 'tip'), 'myScore' => $vote ? self::score((int) $vote->score) : null,
            'myReason' => $vote->reason ?? '', 'needsReview' => $vote !== null && $vote->content_hash !== $hash,
        ];
    }

    public static function score(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    public function read(User $actor, string $id, array $query): array
    {
        Input::fields($query, ['limit', 'cursor']);
        $limit = $query['limit'] ?? '5';
        if (!is_string($limit) || !preg_match('/^(?:[1-9]|1[0-9]|20)$/D', $limit)) {
            Input::bad('limit');
        }
        $limit = (int) $limit;
        $scope = 'post-activity:'.$id.':'.$actor->id;
        $cursor = isset($query['cursor']) ? $this->tokens->unpack($scope, $query['cursor'], 'cursor', 'invalid_cursor') : null;

        return $this->db->transaction(function () use ($actor, $id, $limit, $scope, $cursor): array {
            $post = $this->find($actor, $id);
            $summary = $this->summary($actor, $post);
            $tips = $this->page('ext_post_tips', $id, 'created_at', 'id', 1, $limit, $cursor);
            $ratings = $summary['postRating'] ? $this->page('ext_post_ratings', $id, 'updated_at', 'user_id', 0, $limit, $cursor) : [];
            $items = [...$tips, ...$ratings];
            usort($items, static fn ($a, $b) => strcmp($b->time, $a->time) ?: ($b->kind <=> $a->kind) ?: ($b->entry <=> $a->entry));
            $page = array_slice($items, 0, $limit);
            $last = end($page);
            $next = count($items) > $limit ? $this->tokens->pack($scope, [
                'time' => $last->time, 'kind' => (int) $last->kind, 'id' => (string) $last->entry,
            ]) : null;

            return [['summary' => $summary, 'items' => $this->project($actor, $page)], $next];
        });
    }

    private function page(string $table, string $post, string $time, string $id, int $kind, int $limit, ?array $cursor): array
    {
        $query = $this->db->table($table)->where('post_id', $post);
        if ($cursor !== null) {
            if ($kind === $cursor['kind']) {
                $query->where(fn ($rows) => $rows->where($time, '<', $cursor['time'])->orWhere(
                    fn ($same) => $same->where($time, $cursor['time'])->where($id, '<', $cursor['id'])));
            } else {
                $query->where($time, $kind < $cursor['kind'] ? '<=' : '<', $cursor['time']);
            }
        }

        return $query->select('*', $time.' as time', $id.' as entry')->selectRaw($kind.' as kind')
            ->orderByDesc($time)->orderByDesc($id)->limit($limit + 1)->get()->all();
    }

    private function project(User $actor, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $users = User::query()->whereVisibleTo($actor)->whereIntegerInRaw('id', array_unique(array_map(
            static fn ($row) => $row->sender_id ?? $row->user_id, $rows,
        )))->get()->keyBy('id');
        $currencyIds = array_unique(array_column($rows, 'currency_id'));
        $currencies = $currencyIds === [] ? [] : $this->db->table('ext_currencies')->whereIn('id', $currencyIds)->get()->keyBy('id')->all();

        return array_map(static function ($row) use ($users, $currencies) {
            $user = $users->get($row->sender_id ?? $row->user_id);
            $item = ['id' => (string) $row->entry, 'author' => $user?->display_name, 'occurredAt' => Input::iso($row->time), 'reason' => $row->reason_hidden ? '' : $row->reason];
            if (!$row->reason_hidden && $row->reason !== '') {
                $item['reasonVersion'] = $row->kind ? (string) $row->id : ReasonModeration::version($row);
            }
            if (!$row->kind) {
                return $item + ['kind' => 'rating', 'score' => self::score((int) $row->score)];
            }
            $currency = $currencies[$row->currency_id] ?? null;

            return $item + ['kind' => 'tip', 'amount' => (string) $row->amount, 'currency' => [
                'id' => (string) $row->currency_id, 'name' => $currency->name ?? '', 'scale' => (int) ($currency->scale ?? 0),
            ]];
        }, $rows);
    }
}

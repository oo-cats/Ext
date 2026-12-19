<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;
use Local\Ext\Common\Operations;
use Local\Ext\Common\Tokens;

final readonly class PostMoves
{
    public const PERMISSION = 'posts.move';
    private const MAX_POSTS = 256;
    private const RESERVATION = 'extMoved';

    public function __construct(private ConnectionInterface $db, private Tokens $tokens) {}

    public function redirect(User $actor, int $discussion, int $number): ?array
    {
        if (!$actor->can('viewForum')) return null;
        $source = Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->where('discussions.is_private', false)->whereKey($discussion)->select('discussions.id');
        $id = $this->db->table('ext_post_redirects')->where('number', $number)
            ->whereIn('discussion_id', $source)->value('post_id');
        if (!$id) return null;

        // Look up the post's current location directly, including after repeated moves.
        $post = Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')->where('posts.is_private', false)
            ->whereRelation('discussion', 'discussions.hidden_at', null)
            ->whereRelation('discussion', 'discussions.is_private', false)
            ->find($id, ['posts.id', 'posts.type', 'posts.discussion_id', 'posts.number']);
        return $post ? ['discussionId' => (string) $post->discussion_id, 'number' => (int) $post->number] : null;
    }

    public function preview(User $actor, int $root, int $target, string $reason): array
    {
        return $this->db->transaction(function () use ($actor, $root, $target, $reason): array {
            $source = Post::query()->whereVisibleTo($actor)->whereKey($root)->value('discussion_id');
            if (!$source || (int) $source === $target) throw new ApiError('move_unavailable');
            $source = (int) $source;
            [$from, $to, $posts, $first, $digest] = $this->plan($actor, $root, $source, $target, false);
            $token = $this->tokens->pack('move:'.$actor->id.':'.$root, compact('source', 'target', 'digest', 'reason') + [
                'request' => bin2hex(random_bytes(16)), 'expires' => time() + 600,
            ]);
            return compact('token', 'reason') + ['source' => $from->title, 'target' => $to->title,
                'tags' => $from->tags->pluck('name')->values()->all(), 'detach' => $posts->first()->ext_parent_post_id !== null,
                'items' => $posts->map(static fn (Post $post, int $i) => [
                    'id' => (string) $post->id, 'number' => (int) $post->number, 'newNumber' => $first + $i,
                ])->values()->all()];
        });
    }

    public function apply(User $actor, int $root, string $token): array
    {
        $input = $this->tokens->unpack('move:'.$actor->id.':'.$root, $token, 'token', 'invalid_preview');
        if ($input['expires'] < time()) throw new ApiError('target_changed');

        return $this->db->transaction(function () use ($actor, $root, $input): array {
            $source = $input['source'];
            $target = $input['target'];
            $identity = ['request_id' => $input['request'], 'actor_id' => $actor->id];
            $discussions = $this->discussions($actor, $source, $target, true);
            if ($prior = $this->db->table('ext_post_moves')->where($identity)->lockForUpdate()->first()) {
                return ['discussionId' => (string) $target, 'number' => (int) $prior->first_number, 'count' => (int) $prior->quantity];
            }

            [$from, $to, $posts, $first, $digest] = $this->plan($actor, $root, $source, $target, true, $discussions);
            if (!hash_equals($input['digest'], $digest)) throw new ApiError('target_changed');

            $event = $this->db->table('ext_post_moves')->insertGetId($identity + [
                'source_id' => $source, 'target_id' => $target, 'root_id' => $root, 'quantity' => $posts->count(),
                'first_number' => $first, 'reason' => $input['reason'], 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->transfer($from, $to, $posts, $first, (int) $event);
            Operations::record($this->db, $actor, self::PERMISSION, 'post.move', 'post', (string) $root,
                'success', (string) $posts->first()->user_id, (string) $event);
            $notified = [];
            foreach ($posts as $i => $post) {
                if (isset($notified[$post->user_id])) continue;
                $notified[$post->user_id] = true;
                MemberNotices::record($this->db, $post->user_id, 'report', 'move:'.$event, [
                    'title' => '你的回复已移至讨论 #'.$target, 'detail' => $input['reason'],
                    'route' => 'discussion.near', 'routeParams' => ['id' => $target, 'near' => $first + $i],
                ]);
            }
            return ['discussionId' => (string) $target, 'number' => $first, 'count' => $posts->count()];
        }, 3);
    }

    private function discussions(User $actor, int $source, int $target, bool $lock): array
    {
        $query = Discussion::query()->whereVisibleTo($actor)->whereIntegerInRaw('discussions.id', [$source, $target])
            ->whereNull('discussions.hidden_at')->where('discussions.is_private', false)->whereNull('discussions.ext_document_type')
            ->orderBy('discussions.id')->with('tags');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        if ($rows->count() !== 2) throw new ApiError('move_unavailable');
        $lockedTags = $lock ? $this->db->table('discussion_tag')->whereIn('discussion_id', [$source, $target])
            ->orderBy('discussion_id')->orderBy('tag_id')->lockForUpdate()->get()->groupBy('discussion_id') : null;
        $tags = [];
        foreach ($rows as $discussion) {
            if ($discussion->is_locked || !($discussion->is_approved ?? true)
                || !$actor->can('hidePosts', $discussion) || !$actor->can('editPosts', $discussion)
                || !$actor->can('reply', $discussion)) throw new ApiError('move_unavailable');
            $current = $discussion->tags->pluck('id')->sort()->values()->all();
            if ($lock && $current !== ($lockedTags[$discussion->id] ?? collect())->pluck('tag_id')->all()) {
                throw new ApiError('target_changed');
            }
            $tags[] = $current;
        }
        if ($tags[0] !== $tags[1] || $this->db->table('ext_bounties')->whereIn('discussion_id', [$source, $target])->exists()) {
            throw new ApiError('move_unavailable');
        }
        return [$rows[$source], $rows[$target]];
    }

    /** Traverse the complete adjacency list before filtering visibility. Missing children must veto the entire operation. */
    private function branch(User $actor, int $root, int $source, bool $lock): Collection
    {
        $seen = [$root => true];
        $level = [$root];
        while ($level) {
            $children = $this->db->table('posts')->whereIntegerInRaw('ext_parent_post_id', $level)
                ->limit(self::MAX_POSTS - count($seen) + 1);
            $level = ($lock ? $children->lockForUpdate() : $children)->pluck('id')->all();
            foreach ($level as $id) {
                if (isset($seen[$id]) || count($seen) === self::MAX_POSTS) throw new ApiError('move_unavailable');
                $seen[$id] = true;
            }
        }
        $ids = array_keys($seen);
        $query = Post::query()->whereVisibleTo($actor)->whereIntegerInRaw('posts.id', $ids)
            ->where('posts.discussion_id', $source)->where('posts.type', CommentPost::$type)->where('posts.number', '>', 1)
            ->whereNull('posts.hidden_at')->where('posts.is_private', false)->whereNotNull('posts.user_id')->orderBy('posts.number');
        $posts = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($posts->count() !== count($ids) || (int) $posts->first()->id !== $root) throw new ApiError('move_unavailable');
        $ordered = [];
        foreach ($posts as $post) {
            if (!($post->is_approved ?? true) || ((int) $post->id !== $root && !isset($ordered[$post->ext_parent_post_id]))) {
                throw new ApiError('move_unavailable');
            }
            $ordered[$post->id] = true;
        }
        $tips = $this->db->table('ext_post_tips')->whereIntegerInRaw('post_id', $ids);
        $cases = $this->db->table('ext_report_cases')->whereIntegerInRaw('post_id', $ids)
            ->whereIn('status', ['open', 'assigned', 'appealed']);
        if (($lock ? $tips->lockForUpdate() : $tips)->first(['id'])
            || ($lock ? $cases->lockForUpdate() : $cases)->first(['id'])
            || $this->db->table('ext_bounties')->whereIntegerInRaw('winner_post_id', $ids)->exists()) {
            throw new ApiError('move_unavailable');
        }
        return $posts;
    }

    private function plan(User $actor, int $root, int $source, int $target, bool $lock, ?array $discussions = null): array
    {
        [$from, $to] = $discussions ?? $this->discussions($actor, $source, $target, $lock);
        $posts = $this->branch($actor, $root, $source, $lock);
        if ($root === (int) $from->first_post_id || !$from->first_post_id || !$to->first_post_id) {
            throw new ApiError('move_unavailable');
        }
        $tail = $this->db->table('posts')->where('discussion_id', $target)->orderByDesc('number');
        $first = (int) ($lock ? $tail->lockForUpdate() : $tail)->value('number') + 1;
        if ($first < 2 || $first + $posts->count() - 1 > 4294967295) throw new ApiError('move_unavailable');

        $digest = hash('sha256', Input::json([$from->title, $to->title, $first, $from->tags->pluck('id')->sort()->values()->all(),
            $posts->map(static fn ($post) => [$post->id, $post->number, $post->user_id, $post->ext_parent_post_id,
                hash('sha256', (string) $post->parsed_content)])->all()]));
        return [$from, $to, $posts, $first, $digest];
    }

    private function transfer(Discussion $from, Discussion $to, Collection $posts, int $first, int $event): void
    {
        $root = (int) $posts->first()->id;
        $numbers = [];
        $redirects = [];
        foreach ($posts as $i => $post) {
            $numbers[] = 'WHEN '.(int) $post->id.' THEN '.($first + $i);
            $redirects[] = ['discussion_id' => $from->id, 'number' => $post->number, 'post_id' => $post->id, 'move_id' => $event];
        }
        $ids = $posts->pluck('id')->all();
        $count = $this->db->table('posts')->where('discussion_id', $from->id)->whereIntegerInRaw('id', $ids)->update([
            'discussion_id' => $to->id, 'number' => $this->db->raw('CASE id '.implode(' ', $numbers).' END'),
            'ext_parent_post_id' => $this->db->raw("CASE WHEN id = $root THEN NULL ELSE ext_parent_post_id END"),
        ]);
        if ($count !== count($ids)) throw new ApiError('target_changed');
        $this->db->table('ext_post_redirects')->insert($redirects);
        $this->reserve($from, (int) $posts->last()->number);
        $this->db->table('ext_post_drafts')->where('discussion_id', $from->id)->whereIntegerInRaw('post_id', $ids)
            ->whereIn('scene', ['short', 'reply', 'edit'])->update(['discussion_id' => $to->id, 'revision' => $this->db->raw('revision + 1')]);

        foreach ([$from, $to] as $discussion) {
            $last = $discussion->comments()->orderByDesc('number')->first() ?? throw new ApiError('move_unavailable');
            $discussion->refreshCommentCount()->refreshParticipantCount()->setLastPost($last)->save();
        }
        $this->db->table('discussion_user')->where('discussion_id', $from->id)
            ->where('last_read_post_number', '>', $from->last_post_number)->update(['last_read_post_number' => $from->last_post_number]);
        foreach ($from->tags as $tag) $tag->refreshLastPostedDiscussion()->save();
    }

    /** Core assigns MAX(number)+1 over the raw table. One private, unregistered marker per source
     * preserves the highest vacated number even after later replies are deleted. It contains no author or text. */
    private function reserve(Discussion $source, int $number): void
    {
        if ((int) $source->ext_moved_through >= $number) return;
        $marker = ['type' => self::RESERVATION, 'discussion_id' => $source->id];
        if ($source->ext_moved_through) {
            $updated = $this->db->table('posts')->where($marker)->update(['number' => $number]);
            if ($updated !== 1) throw new ApiError('target_changed');
        } else {
            $this->db->table('posts')->insert($marker + ['number' => $number, 'is_private' => true,
                'created_at' => gmdate('Y-m-d H:i:s'), 'hidden_at' => gmdate('Y-m-d H:i:s')]);
        }
        $source->ext_moved_through = $number;
    }
}

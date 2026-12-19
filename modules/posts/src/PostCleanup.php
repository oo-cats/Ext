<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Api\Client;
use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Hidden;
use Flarum\Post\Event\Restored;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;
use Local\Ext\Common\Operations;
use Local\Ext\Common\Tokens;
use Psr\Log\LoggerInterface;

final readonly class PostCleanup
{
    public const PERMISSION = 'posts.cleanup';
    private const EVENTS = 'ext_post_cleanup_events';

    public function __construct(private ConnectionInterface $db, private Tokens $tokens, private Client $api,
        private LoggerInterface $log) {}

    /** Any native moderation supersedes our earlier decision, even within the same second. */
    public function visibilityChanged(Hidden|Restored $event): void
    {
        $this->db->table(self::EVENTS)->where('active_post_id', $event->post->id)->update(['active_post_id' => null]);
    }

    private function eligible(User $actor, string $action): Builder
    {
        $last = $this->db->table(self::EVENTS)->whereColumn('post_id', 'posts.id')->orderByDesc('id')->limit(1);
        $query = Post::query()->whereVisibleTo($actor)->with('discussion.tags')->select('posts.*')
            ->selectSub((clone $last)->select('id'), 'last_cleanup_event')
            ->where('posts.type', CommentPost::$type)->where('posts.number', '>', 1)
            ->where('posts.is_private', false)->whereNotNull('posts.user_id')
            ->whereIn('posts.discussion_id', Discussion::query()->whereVisibleTo($actor, 'discussion.hidePosts')
                ->whereNull('discussions.hidden_at')->whereNull('discussions.ext_document_type')
                ->where('discussions.is_private', false)->select('discussions.id'));

        if ($action === 'hide') return $query->whereNull('posts.hidden_at');

        return $query->selectSub($last->select('reason'), 'cleanup_reason')->whereNotNull('posts.hidden_at')->whereIn('posts.id',
            $this->db->table(self::EVENTS)->whereNotNull('active_post_id')->select('active_post_id'));
    }

    private static function allowed(User $actor, CommentPost $post): bool
    {
        return $post->discussion && $actor->can('hidePosts', $post->discussion) && $actor->can('hide', $post);
    }

    public function page(User $actor, array $query): array
    {
        $rows = $this->eligible($actor, Input::option($query['action'], 'action', ['hide', 'restore']));
        foreach (['userId' => 'posts.user_id', 'discussionId' => 'posts.discussion_id'] as $key => $column) {
            if (isset($query[$key])) $rows->where($column, Input::id($query[$key], $key));
        }
        [$page, $next] = $this->tokens->page($rows, $query, 'post-cleanup:'.$actor->id, true, 'posts.id');
        $visible = $page->filter(static fn ($post) => self::allowed($actor, $post));

        return [$visible->map(self::summary(...))->values()->all(), $next];
    }

    private static function summary(CommentPost $post): array
    {
        $discussion = $post->discussion;
        return ['id' => (string) $post->id, 'number' => (int) $post->number, 'discussionId' => (string) $discussion->id,
            'title' => $discussion->title, 'tags' => $discussion->tags->pluck('name')->values()->all(),
            'userId' => (string) $post->user_id, 'reason' => $post->cleanup_reason,
            'excerpt' => mb_strimwidth(trim((string) $post->content), 0, 200, '…')];
    }

    private static function version(CommentPost $post): string
    {
        return hash('sha256', Input::json([$post->discussion_id, $post->number, $post->user_id, $post->ext_parent_post_id,
            $post->discussion->title, $post->discussion->tags->pluck('id')->sort()->values()->all(),
            $post->last_cleanup_event, $post->hidden_at, $post->hidden_user_id, $post->edited_at, $post->parsed_content]));
    }

    public function preview(User $actor, string $action, array $ids, string $reason): array
    {
        $posts = $this->eligible($actor, $action)->whereIntegerInRaw('posts.id', $ids)->orderBy('posts.id')->get();
        if ($posts->count() !== count($ids)) throw new ApiError('target_changed');
        $items = $versions = [];
        foreach ($posts as $post) {
            if (!self::allowed($actor, $post)) throw new ApiError('target_changed');
            $items[] = self::summary($post);
            $versions[] = [(string) $post->id, (int) $post->discussion_id, self::version($post)];
        }

        $token = $this->tokens->pack('cleanup:'.$actor->id, compact('action', 'versions', 'reason') + [
            'request' => bin2hex(random_bytes(16)), 'expires' => time() + 600,
        ]);
        return compact('items', 'reason', 'action', 'token');
    }

    public function apply(User $actor, string $token): array
    {
        $decision = $this->tokens->unpack('cleanup:'.$actor->id, $token, 'token', 'invalid_preview');
        if ($decision['expires'] < time()) throw new ApiError('target_changed');

        $items = [];
        foreach ($decision['versions'] as [$id, $discussion, $version]) {
            try {
                $status = $this->db->transaction(
                    fn () => $this->change($actor, $decision, $id, $discussion, $version), 3);
            } catch (\Throwable $error) {
                // Each reply is independent. A failing notification or listener rolls back this reply only.
                $this->log->warning('Reply moderation failed.', ['exceptionType' => $error::class]);
                $status = 'failed';
            }
            $items[] = compact('id', 'status');
        }
        return $items;
    }

    private function change(User $actor, array $decision, string $id, int $discussion, string $version): string
    {
        $identity = ['actor_id' => $actor->id, 'request_id' => $decision['request'], 'post_id' => $id];
        if (!Discussion::query()->whereKey($discussion)->lockForUpdate()->first(['id'])) return 'changed';
        if ($this->db->table(self::EVENTS)->where($identity)->lockForUpdate()->first(['id'])) return 'already';
        $action = $decision['action'];
        $post = $this->eligible($actor, $action)->where('posts.discussion_id', $discussion)
            ->lockForUpdate()->find($id);
        if (!$post || !self::allowed($actor, $post) || !hash_equals($version, self::version($post))) return 'changed';

        $hide = $action === 'hide';
        $response = $this->api->withoutErrorHandling()->withActor($actor)->withBody(['data' => [
            'type' => 'posts', 'id' => $id, 'attributes' => ['isHidden' => $hide],
        ]])->send('PATCH', '/posts/'.$id);
        if ($response->getStatusCode() !== 200 ||
            ($this->db->table('posts')->where('id', $id)->value('hidden_at') !== null) !== $hide) {
            throw new ApiError('target_changed');
        }

        $event = $this->db->table(self::EVENTS)->insertGetId($identity + [
            'active_post_id' => $hide ? $id : null, 'action' => $action, 'version' => $version,
            'reason' => $decision['reason'], 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        Operations::record($this->db, $actor, self::PERMISSION, 'post.'.$action, 'post', $id,
            'success', (string) $post->user_id, (string) $event);
        MemberNotices::record($this->db, $post->user_id, 'report', 'cleanup:'.$event, [
            'title' => '你在讨论 #'.$discussion.' 的第 '.$post->number.' 楼回复'.($hide ? '已隐藏' : '已恢复'),
            'detail' => $decision['reason'], 'route' => 'discussion.near',
            'routeParams' => ['id' => $discussion, 'near' => (int) $post->number],
        ]);
        return 'success';
    }
}

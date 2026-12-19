<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\WikiPost;

final readonly class DraftTargets
{
    public function __construct(private ExtensionManager $extensions, private ShortReply $replies) {}

    public function views(User $actor, Collection $rows, bool $checkParents = false): array
    {
        $discussions = $this->discussions($actor)->whereIn('discussions.id', $rows->pluck('discussion_id')->filter()->unique()->all())
            ->get()->keyBy('id');
        $posts = self::posts($actor)->whereIn('posts.id', $rows->pluck('post_id')->filter()->unique()->all())
            ->get(['posts.id', 'posts.discussion_id', 'posts.number', 'posts.type', 'posts.created_at', 'posts.user_id',
                'posts.hidden_at', 'posts.hidden_user_id', 'posts.ext_parent_post_id'])
            ->keyBy('id');

        $targets = [];
        foreach ($rows as $row) {
            $discussion = $discussions->get($row->discussion_id);
            $post = $posts->get($row->post_id);
            if ($post !== null && $discussion !== null && (int) $post->discussion_id === (int) $discussion->id) {
                $post->setRelation('discussion', $discussion);
            } else {
                $post = null;
            }
            $reply = in_array($row->scene, ['reply', 'short'], true);
            $canReply = $reply && $discussion !== null && $actor->can('reply', $discussion);
            $state = match (true) {
                $row->scene === 'discussion' => 'ready',
                $discussion === null => 'discussion_unavailable',
                $reply && !$canReply => 'reply_unavailable',
                $row->post_id !== null && $post === null => 'target_unavailable',
                $reply => 'ready',
                default => $this->editState($actor, $row->scene, $post, $discussion),
            };
            if ($checkParents && $state === 'ready' && $row->scene === 'short' && $post !== null) {
                try {
                    $this->replies->assertTarget($actor, (int) $discussion->id, (int) $post->id);
                } catch (ValidationException) {
                    $state = 'target_unavailable';
                }
            }
            $targets[$row->id] = ['state' => $state, 'title' => $discussion?->title, 'number' => $post?->number,
                'canConvert' => $canReply && $row->post_id !== null, 'revision' => match ($row->scene) {
                    'wiki' => isset($discussion->ext_wiki_revision) ? (int) $discussion->ext_wiki_revision : null,
                    'playlist' => isset($discussion->ext_music_playlist_revision) ? (int) $discussion->ext_music_playlist_revision : null,
                    default => null,
                }];
        }

        return $targets;
    }

    private function editState(User $actor, string $scene, ?Post $post, Discussion $discussion): string
    {
        if (!$post || !$actor->can('edit', $post)) return 'edit_unavailable';
        $expected = match (true) {
            (int) $post->number !== 1 => 'edit',
            WikiPost::isCollaborative($discussion) => 'wiki',
            $discussion->ext_music_playlist_revision !== null => 'playlist',
            default => 'edit',
        };

        return $scene === $expected ? 'ready' : 'edit_unavailable';
    }

    public function assertCanConvert(User $actor, object $draft): void
    {
        $discussion = $this->discussions($actor)->find($draft->discussion_id);
        if ($draft->post_id === null || !in_array($draft->scene, ['reply', 'short'], true)
            || !$discussion || !$actor->can('reply', $discussion)) {
            throw new ApiError('draft_reply_unavailable', 422);
        }
    }

    public function validateReply(Saving $event): void
    {
        $target = $event->data['attributes']['extDraftReplyToPostId'] ?? null;
        if ($event->post->exists || $target === null) {
            return;
        }
        if (!self::posts($event->actor)->where('posts.discussion_id', $event->post->discussion_id)->whereKey($target)->exists()) {
            Input::bad('extDraftReplyToPostId', 'draft_target_unavailable');
        }
    }

    private function discussions(User $actor): Builder
    {
        $query = Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at');
        if ($this->extensions->isEnabled('flarum-tags')) {
            $query->with('tags');
        }

        return $query;
    }

    private static function posts(User $actor): Builder
    {
        return Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')->where('posts.type', CommentPost::$type);
    }
}

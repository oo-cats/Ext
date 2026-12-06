<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Event\Started;
use Flarum\Extension\ExtensionManager;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Restored;
use Flarum\Post\Event\Revised;
use Flarum\Post\Post;
use s9e\TextFormatter\Utils;

final readonly class PostRechecks
{
    public const SOURCE = 'post_fact';
    private const AUTHORED = '1';
    private const RECEIVED_REPLY = '2';
    private const RECEIVED_LIKE = '3';

    public function __construct(private Rechecks $rechecks, private ExtensionManager $extensions) {}

    public static function sources(array $condition): array
    {
        if ($condition['typeVersion'] !== 1) {
            return [];
        }

        return match ($condition['typeKey']) {
            PostCount::TYPE, 'posts.reply_count' => [self::AUTHORED],
            ReceivedReplyCount::TYPE => [self::RECEIVED_REPLY],
            ReceivedLikeCount::TYPE => [self::RECEIVED_LIKE],
            'conditions.combine' => array_values(array_unique(array_merge(...array_map(
                static fn ($child) => self::sources((array) $child), ((array) $condition['params'])['conditions'])))),
            default => [],
        };
    }

    public function started(Started $event): void
    {
        $post = $event->discussion->firstPost;
        if ($post instanceof CommentPost) {
            $this->authored($post, Progress::now());
        }
    }

    public function post(Posted|Restored|Revised|PostWasApproved $event): void
    {
        $post = $event->post;
        if (!$post instanceof CommentPost || ($event instanceof Posted && (int) $post->number <= 1)
            || !$post->user_id || $post->is_private || $post->hidden_at !== null) {
            return;
        }
        $now = Progress::now();
        $this->authored($post, $now);
        if ($event instanceof Restored || $event instanceof PostWasApproved) {
            $this->rechecks->notify(self::SOURCE, self::RECEIVED_LIKE, (string) $post->user_id, $now);
        }
        if ((int) $post->number <= 1) {
            return;
        }
        // The task facts count both the structural parent and explicit post references. Mentions
        // may not have synced its relations yet when an event is dispatched.
        $targets = [$post->discussion?->first_post_id, $post->ext_parent_post_id];
        if ($this->extensions->isEnabled('flarum-mentions')) {
            $targets = [...$targets, ...Utils::getAttributeValues($post->parsed_content ?? '', 'POSTMENTION', 'id')];
        }
        $subjects = Post::query()->where('discussion_id', $post->discussion_id)->whereIn('id', array_unique(array_filter($targets)))
            ->where('type', CommentPost::$type)->where('is_private', false)->whereNull('hidden_at')
            ->where('user_id', '<>', $post->user_id)->distinct()->pluck('user_id')->map('strval')->all();
        $this->rechecks->notify(self::SOURCE, self::RECEIVED_REPLY, $subjects, $now);
    }

    public function liked(PostWasLiked $event): void
    {
        $post = $event->post;
        if ($post instanceof CommentPost && $post->user_id && (int) $post->user_id !== (int) $event->user->id
            && !$post->is_private && $post->hidden_at === null) {
            $this->rechecks->notify(self::SOURCE, self::RECEIVED_LIKE, (string) $post->user_id, Progress::now());
        }
    }

    private function authored(CommentPost $post, string $now): void
    {
        if ($post->user_id && !$post->is_private && $post->hidden_at === null) {
            $this->rechecks->notify(self::SOURCE, self::AUTHORED, (string) $post->user_id, $now);
        }
    }
}

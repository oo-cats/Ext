<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Saving;
use Local\Ext\Lua\Workflow;

final readonly class ReplyGuard
{
    public function __construct(private Workflow $workflow) {}

    public function handle(Saving $event): void
    {
        $post = $event->post;
        if (!$post instanceof CommentPost || $post->exists || $post->discussion?->first_post_id === null) {
            return;
        }

        $result = $this->workflow->decide('posts.before_save', $event->actor, (string) $event->actor->id, 'topic:'.$post->discussion_id, [
            'discussion_id' => (string) $post->discussion_id,
            'is_nested' => $post->ext_parent_post_id !== null,
        ]);
        if ($result !== null && ($result['verdict']['state'] ?? null) !== 'met') {
            throw new ValidationException(['content' => ($result['verdict']['state'] ?? null) === 'unmet'
                ? '当前账号尚未满足此主题的回复条件。'
                : '暂时无法确认回复条件，请稍后再试。']);
        }
    }
}

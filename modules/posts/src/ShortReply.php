<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Flarum\Mentions\Notification\PostMentionedBlueprint;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use s9e\TextFormatter\Utils;

final readonly class ShortReply
{
    public function __construct(
        private SettingsRepositoryInterface $settings,
        private NotificationSyncer $notifications,
        private ExtensionManager $extensions,
    ) {}

    public static function allowedDepth(mixed $value): int
    {
        return $value === 0 || $value === '0' ? 0 : max(1, (int) $value);
    }

    public function validate(Saving $event): void
    {
        $post = $event->post;
        if ($post->exists || $post->ext_parent_post_id === null) {
            return;
        }

        $this->assertTarget($event->actor, (int) $post->discussion_id, (int) $post->ext_parent_post_id);
    }

    public function assertTarget(User $actor, int $discussionId, int $parentId): void
    {
        $maxDepth = self::allowedDepth($this->settings->get('local-ext.shortReplyDepth', '1'));
        if ($maxDepth === 0) {
            throw new ValidationException(['extParentPostId' => '论坛已关闭新增嵌套回复。']);
        }
        for ($depth = 1; $depth <= $maxDepth; $depth++) {
            $parent = Post::query()
                ->where('discussion_id', $discussionId)
                ->whereNull('hidden_at')
                ->whereVisibleTo($actor)
                ->find($parentId, ['id', 'type', 'ext_parent_post_id']);

            if (!$parent instanceof CommentPost) {
                throw new ValidationException(['extParentPostId' => '该回复目标不可用。']);
            }
            if ($parent->ext_parent_post_id === null) {
                return;
            }
            $parentId = (int) $parent->ext_parent_post_id;
        }

        throw new ValidationException(['extParentPostId' => '已达到嵌套回复深度上限。']);
    }

    public function notify(Posted $event): void
    {
        $reply = $event->post;
        if ($reply->ext_parent_post_id === null) {
            return;
        }

        $mentionsEnabled = $this->extensions->isEnabled('flarum-mentions');
        $content = $reply->parsed_content ?? '';
        if ($mentionsEnabled && (Utils::getAttributeValues($content, 'POSTMENTION', 'id') !== []
            || Utils::getAttributeValues($content, 'USERMENTION', 'id') !== [])) {
            // An explicit recipient in the body is handled by Mentions.
            return;
        }

        $parent = Post::find($reply->ext_parent_post_id);
        $recipient = $parent?->user;
        $author = $event->actor ?? $reply->user;
        if (!$recipient || $recipient->id === $author?->id || !$reply->isVisibleTo($recipient)) {
            return;
        }

        // A reply created through the API can have a parent without a text mention.
        $notification = $mentionsEnabled ? new PostMentionedBlueprint($parent, $reply) : new ShortReplyNotification($reply, $author);
        $this->notifications->sync($notification, [$recipient]);
    }
}

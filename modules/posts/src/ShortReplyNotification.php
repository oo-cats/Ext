<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Database\AbstractModel;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Post\Post;
use Flarum\User\User;

final readonly class ShortReplyNotification implements BlueprintInterface, AlertableInterface
{
    public function __construct(private Post $post, private ?User $author) {}

    public static function getType(): string
    {
        return 'extShortReply';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }

    public function getFromUser(): ?User
    {
        return $this->author;
    }

    public function getSubject(): AbstractModel
    {
        return $this->post;
    }

    public function getData(): array
    {
        return ['discussionId' => (int) $this->post->discussion_id, 'number' => (int) $this->post->number];
    }
}

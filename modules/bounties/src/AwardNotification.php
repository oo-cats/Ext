<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\Database\AbstractModel;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Post\Post;
use Flarum\User\User;

final readonly class AwardNotification implements BlueprintInterface, AlertableInterface
{
    public function __construct(private Post $post, private ?User $sponsor, private string $bountyId, private array $details = []) {}

    public static function fromQueuedNotice(User $recipient, array $content): ?self
    {
        $post = Post::query()->whereVisibleTo($recipient)->whereNull('posts.hidden_at')
            ->where('posts.user_id', $recipient->id)->find($content['postId']);
        if ($post === null) {
            return null;
        }

        return new self($post, User::query()->find($content['sponsorId']), $content['bountyId'], [
            'amount' => $content['amount'], 'transactionId' => $content['routeParams']['transactionId'],
        ]);
    }

    public static function getType(): string
    {
        return 'extBountyAward';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }

    public function getFromUser(): ?User
    {
        return $this->sponsor;
    }

    public function getSubject(): AbstractModel
    {
        return $this->post;
    }

    public function getData(): array
    {
        // Link via the notification's visible post subject, never through unfiltered private IDs.
        return ['bountyId' => $this->bountyId] + $this->details;
    }
}

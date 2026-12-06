<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Notification;
use Flarum\User\User;

final readonly class WorkflowNotice implements BlueprintInterface, AlertableInterface
{
    public function __construct(private Discussion $discussion, private ?User $author, private string $delivery) {}

    public static function getType(): string
    {
        return 'extLuaWorkflow';
    }

    public static function getSubjectModel(): string
    {
        return Discussion::class;
    }

    public function getFromUser(): ?User
    {
        return $this->author;
    }

    public function getSubject(): AbstractModel
    {
        return $this->discussion;
    }

    public function getData(): array
    {
        return ['discussionId' => (string) $this->discussion->id, 'delivery' => $this->delivery];
    }

    public static function deliver(object $item, array $data): void
    {
        $recipient = User::query()->find($item->subject_id);
        if ($recipient === null || !$recipient->getPreference(User::getNotificationPreferenceKey(self::getType(), 'alert'))) {
            return;
        }
        $discussion = Discussion::query()->whereVisibleTo($recipient)->find($data['discussion_id']);
        if ($discussion !== null) {
            Notification::notify([$recipient], new self($discussion, User::query()->find($item->actor_id), $item->producer_key));
        }
    }
}

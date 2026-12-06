<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;

abstract readonly class MemberNoticeBlueprint implements BlueprintInterface, AlertableInterface
{
    public function __construct(private MemberNotice $notice, private array $content) {}

    public static function getSubjectModel(): string
    {
        return MemberNotice::class;
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): MemberNotice
    {
        return $this->notice;
    }

    public function getData(): array
    {
        return $this->content;
    }
}

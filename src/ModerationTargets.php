<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\AttachmentModeration;
use Local\Ext\Posts\ReasonModeration;
use Local\Ext\Profile\ProfileModeration;
use Local\Ext\Style\StyleModeration;

final readonly class ModerationTargets
{
    public const PERMISSIONS = [
        'rating' => 'posts.moderateReasons', 'tip' => 'posts.moderateReasons',
        'attachment' => 'attachments.restrict', 'profile' => 'profile.moderate',
        'tab' => 'profile.moderate', 'card' => 'profile.moderate', 'style' => 'style.suspend',
    ];

    public function __construct(private ConnectionInterface $db, private ReasonModeration $reasons,
        private AttachmentModeration $attachments, private ProfileModeration $profiles, private StyleModeration $styles) {}

    public function read(User $actor, string $type, string $id, bool $moderator = false, bool $lock = false): array
    {
        $permission = self::PERMISSIONS[$type] ?? throw new ApiError('target_not_found', 404);
        Api::authorize($actor, $moderator ? $permission : null);
        if (!$actor->can('viewForum')) {
            throw new ApiError('permission_denied', 403);
        }
        $target = match ($type) {
            'rating', 'tip' => $this->reasons->read($actor, $type, $id, $moderator, $lock),
            'attachment' => $this->attachments->read($actor, $id, $moderator, $lock),
            'profile', 'tab', 'card' => $this->profiles->read($actor, $type, $id, $moderator, $lock),
            'style' => $this->styles->read($id, $lock),
        };
        if (!$moderator && $target['hidden']) {
            throw new ApiError('target_not_found', 404);
        }

        return compact('type', 'id', 'permission') + $target;
    }

    public function setHidden(User $actor, string $type, string $id, string $version, bool $hidden): array
    {
        if (!$this->db->transactionLevel()) {
            throw new \LogicException('Target changes require a moderation transaction.');
        }
        $target = $this->read($actor, $type, $id, true, true);
        if ($version !== $target['version']) {
            throw new ApiError('target_changed');
        }
        if ($target['hidden'] === $hidden) {
            return $target;
        }

        match ($type) {
            'rating', 'tip' => $this->reasons->change($type, $id, $hidden),
            'attachment' => $this->attachments->change($id, $hidden),
            'profile', 'tab', 'card' => $this->profiles->change($type, $id, $version, $hidden),
            'style' => $this->styles->change($id, $hidden),
        };

        return $this->read($actor, $type, $id, true, true);
    }

    public function styleUsage(string $id): array
    {
        return $this->styles->usage($id);
    }
}

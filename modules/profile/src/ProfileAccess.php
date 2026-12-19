<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\ReferenceAccess;

final readonly class ProfileAccess implements ReferenceAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function allows(User $actor, Builder $references): bool
    {
        $reference = $references->first(['subject_id', 'attachment_id']);
        if (!$actor->can('viewForum') || $reference === null) {
            return false;
        }
        $profile = $this->db->table('ext_profiles')
            ->where('is_public', true)
            ->whereIn('user_id', User::query()->whereVisibleTo($actor)->select('users.id'))
            ->where('user_id', $reference->subject_id)->first(['publication', 'moderation']);
        if ($profile === null || $profile->moderation === null) {
            return $profile !== null;
        }
        $visible = ProfileDocument::visible(ProfileModeration::publication($profile), false);
        return $visible !== null && in_array($reference->attachment_id, ProfileDocument::images(ProfileDocument::renderedFrame($visible)), true);
    }
}

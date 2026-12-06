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
        return $actor->can('viewForum') && $this->db->table('ext_profiles')
            ->where('is_public', true)
            ->whereIn('user_id', User::query()->whereVisibleTo($actor)->select('users.id'))
            ->whereIn('user_id', $references->select('subject_id'))
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\Event\Registered;

final class FollowNewDiscussions
{
    public function handle(Registered $event): void
    {
        $user = $event->user;
        $preferences = (array) json_decode((string) ($user->getAttributes()['preferences'] ?? ''), true);
        if (!array_key_exists('followAfterCreate', $preferences)) {
            $user->preferences = $preferences + ['followAfterCreate' => true];
            $user->save();
        }
    }
}

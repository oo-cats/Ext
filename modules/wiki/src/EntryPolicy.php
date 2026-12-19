<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Post\Post;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

final class EntryPolicy extends AbstractPolicy
{
    public function edit(User $actor, Post $post): ?string
    {
        if ($actor->isGuest() || !WikiPost::isCollaborativePost($post) || $post->hidden_at !== null) {
            return null;
        }

        return $actor->can('reply', $post->discussion) && $post->isVisibleTo($actor) ? $this->allow() : null;
    }
}

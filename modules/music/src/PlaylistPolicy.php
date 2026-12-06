<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Post\Post;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

final class PlaylistPolicy extends AbstractPolicy
{
    public function edit(User $actor, Post $post): ?string
    {
        if (Playlist::isFirstPost($post) && !$actor->isGuest() && (int) $post->user_id === (int) $actor->id
            && !$post->hidden_at && $post->isVisibleTo($actor) && $actor->can('reply', $post->discussion)) {
            return $this->allow();
        }

        return null;
    }
}

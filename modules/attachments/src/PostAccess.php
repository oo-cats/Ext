<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder as PostQuery;
use Illuminate\Database\Query\Builder;

final class PostAccess implements ReferenceAccess
{
    public function allows(User $actor, Builder $references): bool
    {
        return self::visiblePosts($actor)->whereIn('posts.id', $references->select('post_id'))->exists();
    }

    public static function visiblePosts(User $actor): PostQuery
    {
        return Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')
            ->whereRelation('discussion', 'discussions.hidden_at', null);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

final class WikiPost
{
    public const BODY_COMPONENTS = [
        'infobox', 'infobox|image=on', 'infobox|image=off', 'cover', 'tags', 'related', 'ratings', 'backlinks', 'collection',
    ];

    public static function browsableDiscussions(User $actor): Builder
    {
        return self::discussions()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->whereIn('first_post_id', self::publishedPosts($actor)->select('posts.id'));
    }

    public static function discussions(): Builder
    {
        return Discussion::query()->where('discussions.ext_document_type', WikiDocument::TYPE);
    }

    public static function isDiscussion(?Discussion $discussion): bool
    {
        return $discussion?->ext_document_type === WikiDocument::TYPE;
    }

    public static function publishedPosts(User $actor): Builder
    {
        return Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')->where('posts.type', CommentPost::$type);
    }

    public static function isWikiPost(Post $post): bool
    {
        return $post instanceof CommentPost && $post->number === 1 && self::isDiscussion($post->discussion);
    }
}

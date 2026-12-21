<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Local\Ext\Common\Input;

/** Paginate eligible replies without loading a discussion's post stream. */
final class ReplyCandidates
{
    private const PAGE_SIZE = 50;

    public static function page(User $actor, int $discussion, int $firstPostId, array $params): array
    {
        Input::fields($params, ['chapter', 'after', 'ids', 'number'], ['chapter']);
        if (count($params) > 2) Input::bad('replies');

        $eligible = PostSources::visible($actor)->where('posts.discussion_id', $discussion)
            ->where('posts.id', '<>', $firstPostId);
        $query = clone $eligible;
        $ids = [];
        if (isset($params['ids'])) {
            $ids = Input::ids(explode(',', Input::text($params['ids'], 'ids', 1000)), 'ids', self::PAGE_SIZE);
            $query->whereIntegerInRaw('posts.id', $ids);
        } elseif (isset($params['number'])) {
            $query->where('posts.number', Input::id($params['number'], 'number'));
        } elseif (isset($params['after'])) {
            $cursor = explode('-', Input::text($params['after'], 'after', 39));
            if (count($cursor) !== 2) Input::bad('after');
            $number = Input::id($cursor[0], 'after');
            $id = Input::id($cursor[1], 'after');
            $query->where(static fn ($q) => $q->where('posts.number', '>', $number)
                ->orWhere(static fn ($q) => $q->where('posts.number', $number)->where('posts.id', '>', $id)));
        }

        $rows = $query->orderBy('posts.number')->orderBy('posts.id')->limit(self::PAGE_SIZE + 1)
            ->get(['posts.id', 'posts.number', 'posts.type', 'posts.content', 'posts.user_id',
                'posts.ext_parent_post_id', 'posts.discussion_id', 'posts.created_at']);
        $next = null;
        if ($rows->count() > self::PAGE_SIZE) {
            $rows->pop();
            $last = $rows->last();
            $next = $last->number.'-'.$last->id;
        }
        $authors = $rows->pluck('user_id')->filter()->unique()->all();
        $parents = $rows->pluck('ext_parent_post_id')->filter()->unique()->all();
        $names = $authors ? User::query()->whereVisibleTo($actor)->whereIntegerInRaw('users.id', $authors)
            ->get()->mapWithKeys(static fn (User $u) => [$u->id => $u->display_name])->all() : [];
        $visible = $parents ? $eligible->whereIntegerInRaw('posts.id', $parents)->pluck('posts.id')->flip()->all() : [];
        $includeContent = count($ids) === 1 || isset($params['number']);
        $items = [];
        foreach ($rows as $post) {
            $text = (string) $post->content;
            $item = [
                'id' => (string) $post->id, 'number' => (int) $post->number,
                'author' => $names[$post->user_id] ?? '',
                'createdAt' => Input::iso($post->created_at?->format('Y-m-d H:i:s')),
                'parentId' => isset($visible[$post->ext_parent_post_id]) ? (string) $post->ext_parent_post_id : null,
                'excerpt' => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $text)), 0, 240, '…'),
            ];
            if ($includeContent) $item['content'] = $text;
            $items[$post->id] = $item;
        }
        if ($ids) $items = array_replace(array_fill_keys($ids, null), $items);
        return ['items' => array_values(array_filter($items)), 'next' => $next];
    }
}

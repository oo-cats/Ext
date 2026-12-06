<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Event\Saving;
use Flarum\Foundation\ValidationException;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Posts\Documents\Rules;

final readonly class WikiTags
{
    public const ANIME_SLUG = 'wiki-anime';
    public const CHARACTER_SLUG = 'wiki-character';

    public function __construct(private Rules $rules) {}

    private function rootRule(): ?array
    {
        return $this->rules->tagsEnabled()
            ? array_find($this->rules->snapshot()['rules'], static fn (array $rule): bool => $rule['typeKey'] === WikiDocument::TYPE)
            : null;
    }

    public function visibleRoot(User $actor): ?Tag
    {
        $rule = $this->rootRule();

        return $rule === null || !$actor->can('viewForum') ? null : Tag::query()->whereVisibleTo($actor)->find($rule['tagIds'][0]);
    }

    public function directory(User $actor): array
    {
        $rule = $this->rootRule();
        $root = $rule === null ? null : Tag::query()->whereVisibleTo($actor)->find($rule['tagIds'][0]);
        if ($root === null) {
            return ['rootTagId' => null, 'canCreate' => false, 'items' => []];
        }

        $canCreate = $rule['enabled'] && !$actor->isGuest() && $actor->can('startDiscussion', $root);

        return ['rootTagId' => (string) $root->id, 'canCreate' => $canCreate,
            'items' => $this->children($actor, (string) $root->id)->get()->map(static fn (Tag $tag): array =>
                self::view($tag) + ['canCreate' => $canCreate && $actor->can('startDiscussion', $tag)])->all()];
    }

    /** Return the visible category for each discussion in one query. */
    public function forEntries(User $actor, array $ids): array
    {
        $root = $ids === [] ? null : ($this->rootRule()['tagIds'][0] ?? null);
        if ($root === null) {
            return [];
        }

        $categories = [];
        $rows = $this->children($actor, $root)->join('discussion_tag', 'discussion_tag.tag_id', '=', 'tags.id')
            ->whereIntegerInRaw('discussion_tag.discussion_id', $ids)
            ->get(['tags.id', 'tags.name', 'tags.slug', 'tags.icon', 'discussion_tag.discussion_id']);
        foreach ($rows as $tag) {
            $categories[$tag->discussion_id] ??= self::view($tag);
        }

        return $categories;
    }

    public function filter(Builder $entries, User $actor, string $tagId): void
    {
        $this->filterCategory($entries, $actor, 'tags.id', $tagId);
    }

    public function filterBySlug(Builder $entries, User $actor, string $slug): void
    {
        $this->filterCategory($entries, $actor, 'tags.slug', $slug);
    }

    public function excludeBySlug(Builder $entries, User $actor, string $slug): void
    {
        $this->filterCategory($entries, $actor, 'tags.slug', $slug, exclude: true);
    }

    private function filterCategory(Builder $entries, User $actor, string $column, string $value, bool $exclude = false): void
    {
        $root = $this->rootRule()['tagIds'][0] ?? null;
        if ($root === null) {
            if (!$exclude) {
                $entries->whereRaw('0 = 1');
            }

            return;
        }

        $match = $exclude ? 'whereDoesntHave' : 'whereHas';
        $entries->$match('tags', static fn (Builder $tags) => $tags->whereVisibleTo($actor)
            ->where('tags.parent_id', $root)->where($column, $value));
    }

    public function validate(Saving $event): void
    {
        $tags = $event->data['relationships']['tags']['data'] ?? null;
        $root = is_array($tags) ? ($this->rootRule()['tagIds'][0] ?? null) : null;
        if ($root === null) {
            return;
        }

        $ids = array_unique(array_map('strval', array_column($tags, 'id')));
        $hasRoot = in_array($root, $ids, true);
        $isWiki = WikiPost::isDiscussion($event->discussion);
        if ($hasRoot !== $isWiki) {
            $message = match (true) {
                !$event->discussion->exists => '当前 Wiki 主标签没有启用发帖规则。',
                $isWiki => 'Wiki 条目需要保留 Wiki 主标签。',
                default => 'Wiki 主标签仅用于 Wiki 条目。',
            };
            throw new ValidationException([], ['tags' => $message]);
        }
        $children = Tag::query()->where('parent_id', $root)->whereIntegerInRaw('id', $ids)->count();
        if ($children > 0 && !$hasRoot) {
            throw new ValidationException([], ['tags' => '请选择 Wiki 主标签。']);
        }
        if ($children > 1) {
            throw new ValidationException([], ['tags' => '每条 Wiki 最多选择一个分类。']);
        }
    }

    private function children(User $actor, string $root): Builder
    {
        return Tag::query()->whereVisibleTo($actor)->where('tags.parent_id', $root)
            ->orderBy('tags.position')->orderBy('tags.id');
    }

    private static function view(Tag $tag): array
    {
        return ['id' => (string) $tag->id, 'name' => $tag->name, 'slug' => $tag->slug, 'icon' => $tag->icon];
    }
}

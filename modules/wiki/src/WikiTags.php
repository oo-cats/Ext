<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Event\Saving;
use Flarum\Foundation\ValidationException;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Posts\Documents\Types;

final readonly class WikiTags
{
    public function __construct(private Rules $rules) {}

    private function rootRules(): array
    {
        if (!$this->rules->tagsEnabled()) {
            return [];
        }
        $roots = [];
        foreach ($this->rules->snapshot()['rules'] as $rule) {
            if ($rule['typeKey'] === WikiDocument::TYPE) {
                $roots[$rule['tagIds'][0]] = $rule['enabled'];
            }
        }

        return $roots;
    }

    public function visibleRoot(User $actor): ?Tag
    {
        return $actor->can('viewForum')
            ? Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', array_keys($this->rootRules()))->first() : null;
    }

    public function directory(User $actor): array
    {
        $rules = $this->rootRules();
        $roots = $allowed = [];
        foreach (Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', array_keys($rules))
            ->orderBy('position')->orderBy('id')->get() as $root) {
            $allowed[$root->id] = $rules[$root->id] && !$actor->isGuest() && $actor->can('startDiscussion', $root);
            $roots[] = self::view($root) + ['canCreate' => $allowed[$root->id]];
        }
        $items = $this->children($actor, array_keys($allowed))->get()->map(static fn (Tag $tag): array =>
            self::view($tag) + ['parentId' => (string) $tag->parent_id,
                'canCreate' => $allowed[$tag->parent_id] && $actor->can('startDiscussion', $tag)])->all();

        return ['roots' => $roots, 'rootTagId' => $roots[0]['id'] ?? null, 'canCreate' => in_array(true, $allowed, true), 'items' => $items];
    }

    /** Return the visible category for each discussion in one query. */
    public function forEntries(User $actor, array $ids): array
    {
        $roots = $ids === [] ? [] : array_keys($this->rootRules());
        if ($roots === []) {
            return [];
        }

        $categories = [];
        $rows = $this->children($actor, $roots)->join('discussion_tag', 'discussion_tag.tag_id', '=', 'tags.id')
            ->whereIntegerInRaw('discussion_tag.discussion_id', $ids)
            ->get(['tags.id', 'tags.name', 'tags.slug', 'tags.icon', 'discussion_tag.discussion_id']);
        foreach ($rows as $tag) {
            $categories[$tag->discussion_id] ??= self::view($tag);
        }

        return $categories;
    }

    public function filter(Builder $entries, User $actor, string $tagId): void
    {
        $entries->whereHas('tags', fn (Builder $tags) => $tags->whereVisibleTo($actor)
            ->whereIntegerInRaw('tags.parent_id', array_keys($this->rootRules()))->where('tags.id', $tagId));
    }

    /** New proposal or explicit category change. Retained tags do not require the right to start a new topic. */
    public function proposalType(User $author, array $ids, array $stored = [], ?string $retainedType = null): array
    {
        // A restricted tag omitted by the client must never disappear silently.
        $removed = array_values(array_diff($stored, $ids));
        $tags = Tag::query()->whereVisibleTo($author)->whereIntegerInRaw('tags.id', $ids)->get();
        if (!WikiRevisions::canRead($author, ['tagIds' => $removed]) || $tags->count() !== count($ids)
            || $tags->contains(fn (Tag $tag) => !in_array((string) $tag->id, $stored, true) && !$author->can('startDiscussion', $tag))) {
            throw new ApiError('wiki_tags_unavailable', 403);
        }
        $inferred = $this->rules->resolve($ids, retainedTagIds: $stored);
        $key = $inferred['typeKey'] ?? null;
        if (!in_array($key, WikiPost::COLLABORATIVE_TYPES, true) || ($retainedType !== null && $retainedType !== $key)) {
            throw new ApiError('document_type_changed', 409, meta: [
                'selection' => Types::token($key, $inferred['typeVersion'] ?? null),
            ]);
        }
        $this->validateSelection($ids, $key === WikiDocument::TYPE, $retainedType === null, $tags->pluck('parent_id')->all());
        return $inferred;
    }

    public function validate(Saving $event): void
    {
        $tags = $event->data['relationships']['tags']['data'] ?? null;
        if (is_array($tags)) {
            $this->validateSelection(array_column($tags, 'id'), WikiPost::isDiscussion($event->discussion), !$event->discussion->exists);
        }
    }

    public function validateSelection(array $ids, bool $isWiki, bool $creating, ?array $parentIds = null): void
    {
        $roots = array_keys($this->rootRules());
        if ($roots === []) {
            return;
        }

        $selectedRoots = array_values(array_intersect($roots, $ids));
        if (count($selectedRoots) > 1) {
            throw new ValidationException([], ['tags' => '请选择一个 Wiki 主标签。']);
        }
        $hasRoot = $selectedRoots !== [];
        if ($hasRoot !== $isWiki) {
            $message = match (true) {
                $creating => '当前 Wiki 主标签没有启用发帖规则。',
                $isWiki => 'Wiki 条目需要保留 Wiki 主标签。',
                default => 'Wiki 主标签仅用于 Wiki 条目。',
            };
            throw new ValidationException([], ['tags' => $message]);
        }
        $parents = $parentIds === null
            ? Tag::query()->whereIntegerInRaw('parent_id', $roots)->whereIntegerInRaw('id', $ids)->pluck('parent_id')->all()
            : array_intersect($parentIds, $roots);
        if (array_diff($parents, $selectedRoots) !== []) {
            throw new ValidationException([], ['tags' => '请选择 Wiki 主标签。']);
        }
        if (count($parents) > 1) {
            throw new ValidationException([], ['tags' => '每条 Wiki 最多选择一个分类。']);
        }
    }

    private function children(User $actor, array $roots): Builder
    {
        return Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.parent_id', $roots)
            ->orderBy('tags.position')->orderBy('tags.id');
    }

    private static function view(Tag $tag): array
    {
        return ['id' => (string) $tag->id, 'name' => $tag->name, 'slug' => $tag->slug, 'icon' => $tag->icon];
    }
}

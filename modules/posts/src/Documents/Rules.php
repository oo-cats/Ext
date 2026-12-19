<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Extension\ExtensionManager;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Rules
{
    public function __construct(private ConnectionInterface $db, private ExtensionManager $extensions, private Types $types) {}

    public function tagsEnabled(): bool
    {
        return $this->extensions->isEnabled('flarum-tags');
    }

    public function snapshot(bool $lock = false): array
    {
        $query = $this->db->table('ext_document_rules')->where('id', 1);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return ['revision' => (int) $row->revision, 'rules' => Input::decode($row->rules)];
    }

    public static function matches(array $rules, array $tags, array $rootTypes = []): array
    {
        return array_values(array_unique(array_column(self::matchingRules($rules, $tags, $rootTypes), 'typeKey')));
    }

    /** Find the maximal matching tag sets. A strict superset is more specific. */
    public static function matchingRules(array $rules, array $tags, array $rootTypes = [], array $retainedTagIds = []): array
    {
        $selected = array_fill_keys($tags, true);
        $rootKeys = array_fill_keys($rootTypes, true);
        $retained = array_fill_keys($retainedTagIds, true);
        $candidates = $roots = [];
        foreach ($rules as $rule) {
            $ids = $rule['tagIds'];
            if (!isset($selected[$ids[0]]) || array_diff_key(array_fill_keys($ids, true), $selected)) {
                continue;
            }
            if (isset($rootKeys[$rule['typeKey']])) {
                // A paused root keeps its identity for existing entries, but never matches a new post.
                if (!$rule['enabled'] && !isset($retained[$ids[0]])) {
                    throw new ApiError('document_creation_paused', 422, '/data/relationships/tags');
                }
                $roots[] = $rule;
            } elseif ($rule['enabled']) {
                $candidates[] = $rule;
            }
        }
        if ($roots !== []) {
            return $roots;
        }
        usort($candidates, static fn ($first, $second) => count($second['tagIds']) <=> count($first['tagIds']));
        $maximal = [];
        foreach ($candidates as $candidate) {
            foreach ($maximal as $other) {
                if (count($other['tagIds']) > count($candidate['tagIds']) && !array_diff($candidate['tagIds'], $other['tagIds'])) {
                    continue 2;
                }
            }
            $maximal[] = $candidate;
        }

        return $maximal;
    }

    private function rootTypes(): array
    {
        return array_column(array_filter($this->types->definitions('documents', true),
            static fn (array $type) => $type['rootTag'] ?? false), 'typeKey');
    }

    /** Retained roots are for existing targets and template management, never from user input. */
    public function resolve(array $tagIds, ?array $configured = null, array $retainedTagIds = []): ?array
    {
        if ($tagIds === [] || !$this->tagsEnabled()) {
            return null;
        }
        $rules = self::matchingRules($configured ?? $this->snapshot()['rules'], $tagIds, $this->rootTypes(), $retainedTagIds);
        $keys = array_values(array_unique(array_column($rules, 'typeKey')));
        if (count($keys) > 1) {
            throw new ApiError('conflicting_type_tags', 422, '/data/relationships/tags', ['typeKeys' => $keys]);
        }

        return $keys === [] ? null : ($this->types->type($keys[0])
            ?? throw new ApiError('document_type_unavailable', 422, '/data/relationships/tags'));
    }

    public function directory(User $actor, bool $manage = false): array
    {
        $config = $this->snapshot();
        $tags = [];
        if ($this->tagsEnabled()) {
            $query = Tag::query()->orderBy('name');
            if (!$manage) {
                $ids = array_merge([], ...array_column($config['rules'], 'tagIds'));
                $query->whereVisibleTo($actor)->whereIn('id', $ids);
            }
            foreach ($query->get() as $tag) {
                $tags[$tag->id] = ['id' => (string) $tag->id, 'name' => $tag->name, 'slug' => $tag->slug,
                    'parentId' => $tag->parent_id === null ? null : (string) $tag->parent_id,
                    'canStart' => !$actor->isGuest() && $actor->can('startDiscussion', $tag)];
            }
        }
        if (!$manage) {
            $roots = array_fill_keys($this->rootTypes(), true);
            $visible = [];
            foreach ($config['rules'] as $rule) {
                if (($rule['enabled'] || isset($roots[$rule['typeKey']]))
                    && !array_diff_key(array_fill_keys($rule['tagIds'], true), $tags)) {
                    $visible[] = array_intersect_key($rule, ['tagIds' => true, 'typeKey' => true, 'enabled' => true]);
                }
            }
            $config['rules'] = $visible;
        }

        return [...$config, 'types' => $this->types->catalogue(), 'tags' => array_values($tags)];
    }

    public function save(int $expected, array $rules): void
    {
        $seen = $tags = $roots = [];
        foreach ($rules as $index => &$rule) {
            $path = 'rules/'.$index;
            $rule = Input::object($rule, $path);
            Input::fields($rule, ['tagIds', 'typeKey', 'enabled'], ['tagIds', 'typeKey', 'enabled']);
            $ids = self::tagIds($rule['tagIds'], "$path/tagIds", 16);
            if ($ids === []) {
                Input::bad("$path/tagIds");
            }
            $signature = implode(',', $ids);
            if (isset($seen[$signature])) {
                Input::bad("$path/tagIds", 'duplicate_tag_combination');
            }
            $seen[$signature] = true;
            $tags += array_fill_keys($ids, true);
            $enabled = Input::flag($rule['enabled'], "$path/enabled");
            $key = Input::typeKey($rule['typeKey'], "$path/typeKey");
            $type = $this->types->type($key);
            if ($enabled && $type === null) {
                Input::bad("$path/typeKey", 'document_type_unavailable');
            }
            if ($type['rootTag'] ?? false) {
                if (count($ids) !== 1) {
                    Input::bad("$path/tagIds", 'document_root_tag_required');
                }
                $roots[] = $ids[0];
            }
            $rule = ['tagIds' => $ids, 'typeKey' => $key, 'enabled' => $enabled];
        }
        unset($rule);
        if ($tags !== [] && (!$this->tagsEnabled() || Tag::query()->whereIn('id', array_keys($tags))->count() !== count($tags))) {
            Input::bad('rules', 'unknown_document_tag');
        }
        if ($roots !== [] && Tag::query()->whereIn('id', array_values($roots))->whereNull('parent_id')
            ->whereNotNull('position')->count() !== count($roots)) {
            Input::bad('rules', 'document_root_tag_required');
        }
        $this->db->transaction(function () use ($expected, $rules): void {
            $current = $this->snapshot(true);
            if ($current['revision'] !== $expected) {
                throw new ApiError('document_rules_changed', meta: ['currentRevision' => $current['revision']]);
            }
            $this->db->table('ext_document_rules')->where('id', 1)
                ->update(['revision' => $expected + 1, 'rules' => Input::json($rules)]);
        });
    }

    public static function tagIds(mixed $value, string $path = 'tagIds', int $limit = 100): array
    {
        $ids = array_map(static fn ($id) => Input::id($id, $path), Input::list($value, $path, $limit));
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}

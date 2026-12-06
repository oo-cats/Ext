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
    public static function matchingRules(array $rules, array $tags, array $rootTypes = []): array
    {
        $selected = array_fill_keys($tags, true);
        $candidates = [];
        foreach ($rules as $rule) {
            if ($rule['enabled'] && isset($selected[$rule['tagIds'][0]]) && !array_diff_key(array_fill_keys($rule['tagIds'], true), $selected)) {
                $candidates[] = $rule;
            }
        }
        $roots = array_values(array_filter($candidates, static fn (array $rule) => in_array($rule['typeKey'], $rootTypes, true)));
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

    public function resolve(array $tagIds, ?array $configured = null): ?array
    {
        return $this->resolveWithRules($tagIds, $configured)['type'];
    }

    public function resolveWithRules(array $tagIds, ?array $configured = null): array
    {
        if ($tagIds === [] || !$this->tagsEnabled()) {
            return ['type' => null, 'rules' => []];
        }
        $roots = array_column(array_filter($this->types->definitions('documents', true),
            static fn (array $type) => $type['rootTag'] ?? false), 'typeKey');
        $rules = self::matchingRules($configured ?? $this->snapshot()['rules'], $tagIds, $roots);
        $keys = array_values(array_unique(array_column($rules, 'typeKey')));
        if (count($keys) > 1) {
            throw new ApiError('conflicting_type_tags', 422, '/data/relationships/tags', ['typeKeys' => $keys]);
        }
        $type = $keys === [] ? null : ($this->types->type($keys[0])
            ?? throw new ApiError('document_type_unavailable', 422, '/data/relationships/tags'));

        return ['type' => $type, 'rules' => $rules];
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
            $config['rules'] = array_values(array_filter($config['rules'], static fn (array $rule) =>
                $rule['enabled'] && !array_diff_key(array_fill_keys($rule['tagIds'], true), $tags)));
            foreach ($config['rules'] as &$rule) {
                unset($rule['settings']);
            }
            unset($rule);
        }

        return [...$config, 'types' => $this->types->catalogue(), 'tags' => array_values($tags)];
    }

    public function save(int $expected, array $rules): void
    {
        $seen = $tags = $roots = $providers = [];
        foreach ($rules as $index => &$rule) {
            $path = 'rules/'.$index;
            $rule = Input::object($rule, $path);
            Input::fields($rule, ['tagIds', 'typeKey', 'enabled', 'settings'], ['tagIds', 'typeKey', 'enabled']);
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
                if (count($ids) !== 1 || isset($roots[$key])) {
                    Input::bad("$path/tagIds", 'document_root_tag_required');
                }
                $roots[$key] = $ids[0];
            }
            $settings = [];
            if (array_key_exists('settings', $rule)) {
                if ($type === null || !is_subclass_of($type['provider'], RuleSettings::class)) {
                    Input::bad("$path/settings", 'document_rule_settings_unavailable');
                }
                $provider = $providers[$key] ??= $this->types->provider($type);
                $settings['settings'] = $provider->normalizeRuleSettings(
                    Input::object($rule['settings'], "$path/settings"), "$path/settings");
            }
            $rule = ['tagIds' => $ids, 'typeKey' => $key, 'enabled' => $enabled] + $settings;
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

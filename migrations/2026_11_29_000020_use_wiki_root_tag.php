<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasTable('tags')) {
            return;
        }
        $db = $schema->getConnection();
        $db->transaction(static function () use ($db): void {
            $settings = $db->table('ext_document_rules')->where('id', 1)->lockForUpdate()->first();
            $rules = Input::decode($settings->rules);
            $oldKeys = ['wiki.anime', 'wiki.game', 'wiki.character'];
            $names = ['wiki-anime' => '动画', 'wiki-game' => '游戏', 'wiki-character' => '角色'];
            $children = $db->table('tags')->whereIn('slug', array_keys($names))->get()->keyBy('slug');
            $binding = array_find($rules, static fn (array $rule): bool => $rule['typeKey'] === 'wiki');
            $root = $binding === null ? $db->table('tags')->where('slug', 'wiki')->first()
                : $db->table('tags')->find($binding['tagIds'][0]);
            if ($root === null && $children->isEmpty()) {
                return;
            }
            if ($root?->parent_id !== null) {
                throw new LogicException('The configured Wiki tag must be a top-level primary tag.');
            }
            $now = gmdate('Y-m-d H:i:s');
            $position = $root?->position ?? (int) $db->table('tags')->whereNull('parent_id')->max('position') + 1;
            $rootId = $root?->id ?? $db->table('tags')->insertGetId([
                'name' => 'Wiki', 'slug' => 'wiki', 'description' => '', 'color' => '#526394', 'icon' => 'fas fa-book',
                'position' => $position, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $rootId = (string) $rootId;
            $otherRules = array_values(array_filter($rules, static fn (array $rule): bool =>
                $rule['typeKey'] !== 'wiki' && !in_array($rule['typeKey'], $oldKeys, true)));
            if (array_find($otherRules, static fn (array $rule): bool => $rule['tagIds'] === [$rootId]) !== null) {
                throw new LogicException('The Wiki primary tag is already assigned to another document type.');
            }
            if ($root !== null && $root->position === null) {
                $db->table('tags')->where('id', $rootId)->update(['position' => $position, 'is_primary' => true]);
            }

            $position = (int) $db->table('tags')->where('parent_id', $rootId)->max('position') + 1;
            foreach ($names as $slug => $name) {
                $child = $children->get($slug);
                if ($child === null || (string) $child->id === $rootId || (string) $child->parent_id === $rootId) {
                    continue;
                }
                $db->table('tags')->where('id', $child->id)->update([
                    'name' => $child->name === 'Wiki '.$name ? $name : $child->name,
                    'parent_id' => $rootId, 'position' => $position++, 'is_primary' => true, 'updated_at' => $now,
                ]);
            }
            $oldWiki = $db->table('discussions')->whereIn('ext_document_type', $oldKeys);
            $added = $db->table('discussion_tag')->insertUsing(['discussion_id', 'tag_id', 'created_at'],
                (clone $oldWiki)->whereNotIn('id', $db->table('discussion_tag')->where('tag_id', $rootId)->select('discussion_id'))
                    ->selectRaw('id, ?, ?', [$rootId, $now]));
            $oldWiki->update(['ext_document_type' => 'wiki', 'ext_document_version' => 1]);
            if ($added) {
                $visible = $db->table('discussions')->whereIn('id', $db->table('discussion_tag')->where('tag_id', $rootId)->select('discussion_id'))
                    ->where('is_private', false)->whereNull('hidden_at');
                $latest = (clone $visible)->latest('last_posted_at')->first(['id', 'last_posted_at', 'last_posted_user_id']);
                $db->table('tags')->where('id', $rootId)->update([
                    'discussion_count' => $visible->count(), 'last_posted_at' => $latest?->last_posted_at,
                    'last_posted_discussion_id' => $latest?->id, 'last_posted_user_id' => $latest?->last_posted_user_id,
                ]);
            }
            $legacyRules = array_filter($rules, static fn (array $rule): bool => in_array($rule['typeKey'], $oldKeys, true));
            $enabled = $binding['enabled'] ?? ($legacyRules === [] || in_array(true, array_column($legacyRules, 'enabled'), true));
            $next = [...$otherRules, ['tagIds' => [$rootId], 'typeKey' => 'wiki', 'enabled' => $enabled]];
            if ($rules !== $next) {
                $db->table('ext_document_rules')->where('id', 1)->update([
                    'revision' => $settings->revision + 1, 'rules' => Input::json($next),
                ]);
            }
        });
    },
    // The native tags may be in active use after the rule has been installed.
    'down' => static function (Builder $schema): void {},
];

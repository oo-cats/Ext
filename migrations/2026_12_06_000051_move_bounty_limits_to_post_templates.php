<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Rules;

return [
    'up' => static function (Builder $schema): void {
        $table = 'ext_post_templates';
        if (!$schema->hasColumn($table, 'bounty_limits')) {
            $schema->table($table, static fn (Blueprint $table) => $table->json('bounty_limits')->nullable());
        }

        $db = $schema->getConnection();
        $db->transaction(static function () use ($db, $table): void {
            $query = $db->table('ext_document_rules')->where('id', 1);
            $current = (clone $query)->lockForUpdate()->first();
            $rules = Input::decode($current->rules);
            $limitsByTags = [];
            $changed = false;
            foreach ($rules as &$rule) {
                if ($rule['typeKey'] !== 'bounty.question' || !array_key_exists('settings', $rule)) {
                    continue;
                }
                $limits = $rule['settings']['limits'] ?? [];
                if ($limits !== []) {
                    $limitsByTags[implode(',', $rule['tagIds'])] = $limits;
                }
                unset($rule['settings']);
                $changed = true;
            }
            unset($rule);

            if ($limitsByTags !== []) {
                $legacyLimits = $limitsByTags;
                $templates = $db->table($table)->get(['tag_ids', 'bounty_limits'])->keyBy('tag_ids');
                foreach ($templates as $template) {
                    $key = $template->tag_ids;
                    if (isset($limitsByTags[$key]) || $template->bounty_limits !== null) {
                        continue;
                    }
                    // Before this migration, an existing template inherited the limits of its active type rules.
                    $matches = Rules::matchingRules($rules, explode(',', $key), ['wiki']);
                    if (array_unique(array_column($matches, 'typeKey')) !== ['bounty.question']) {
                        continue;
                    }
                    $effective = [];
                    foreach ($matches as $match) {
                        foreach ($legacyLimits[implode(',', $match['tagIds'])] ?? [] as $limit) {
                            $id = $limit['id'];
                            if (!isset($effective[$id]) || (int) $limit['max'] < (int) $effective[$id]['max']) {
                                $effective[$id] = $limit;
                            }
                        }
                    }
                    if ($effective !== []) {
                        $limitsByTags[$key] = array_values($effective);
                    }
                }

                foreach ($limitsByTags as $key => $limits) {
                    $limits = Input::json($limits);
                    if (!isset($templates[$key])) {
                        $db->table($table)->insert(['tag_ids' => (string) $key, 'source' => '',
                            'revision' => bin2hex(random_bytes(16)), 'bounty_limits' => $limits]);
                    } elseif ($templates[$key]->bounty_limits === null) {
                        $db->table($table)->where('tag_ids', (string) $key)->update(['bounty_limits' => $limits]);
                    }
                }
            }

            if ($changed) {
                $query->update(['rules' => Input::json($rules), 'revision' => (int) $current->revision + 1]);
            }
        });
    },
    // Retain administrator-owned template limits on rollback. The original template migration handles uninstall.
    'down' => static function (Builder $schema): void {},
];

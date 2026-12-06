<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $name = 'ext_post_templates';
        if ($schema->hasColumn($name, 'selection')) {
            return;
        }
        if (!$schema->hasColumn($name, 'tag_ids')) {
            $schema->table($name, static fn (Blueprint $table) => $table->string('tag_ids', 175)->nullable());
        }
        $db = $schema->getConnection();
        $db->transaction(static function () use ($db, $name): void {
            $db->table('ext_document_rules')->where('id', 1)->lockForUpdate()->first(['id']);
            $rows = $db->table($name)->get(['type_key', 'rule_tags', 'category_tag_id']);
            $keys = [];
            foreach ($rows as $row) {
                $ids = $row->rule_tags === '' ? [] : explode(',', $row->rule_tags);
                if ($row->category_tag_id) {
                    $ids[] = (string) $row->category_tag_id;
                }
                $ids = array_unique($ids);
                sort($ids, SORT_NUMERIC);
                $key = implode(',', $ids);
                if ($key === '' || strlen($key) > 175 || isset($keys[$key])) {
                    throw new RuntimeException('Resolve empty or overlapping saved post template groups before changing the template key.');
                }
                $keys[$key] = $row;
            }
            foreach ($keys as $key => $row) {
                $db->table($name)->where([
                    'type_key' => $row->type_key, 'rule_tags' => $row->rule_tags, 'category_tag_id' => $row->category_tag_id,
                ])->update(['tag_ids' => (string) $key]);
            }
        });

        // A row inserted by the previous editor during deployment must have a tag key before the switch can succeed.
        $table = $db->getQueryGrammar()->wrapTable($name);
        $db->statement("ALTER TABLE $table DROP PRIMARY KEY, DROP COLUMN rule_tags, DROP COLUMN category_tag_id,
            CHANGE COLUMN type_key selection VARCHAR(112) NOT NULL, MODIFY COLUMN tag_ids VARCHAR(175) NOT NULL,
            ADD PRIMARY KEY (tag_ids), ADD INDEX ext_post_templates_selection (selection), ADD CHECK (tag_ids <> '')");
    },
    // Keep the canonical tags and saved source on rollback. The create-table migration handles uninstall.
    'down' => static function (Builder $schema): void {},
];

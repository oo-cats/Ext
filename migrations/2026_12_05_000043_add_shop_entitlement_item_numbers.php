<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $table = $db->getQueryGrammar()->wrapTable('ext_shop_entitlements');
        $db->statement("ALTER TABLE $table ADD COLUMN item_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
            DROP PRIMARY KEY, ADD PRIMARY KEY (order_id, item_no)");
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        if ($db->table('ext_shop_entitlements')->where('item_no', '<>', 1)->exists()) {
            throw new RuntimeException('Cannot remove item numbers while bundle entitlements exist.');
        }
        $table = $db->getQueryGrammar()->wrapTable('ext_shop_entitlements');
        $db->statement("ALTER TABLE $table DROP PRIMARY KEY, DROP COLUMN item_no, ADD PRIMARY KEY (order_id)");
    },
];

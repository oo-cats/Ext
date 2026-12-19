<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $table = $db->getQueryGrammar()->wrapTable('ext_shop_entitlements');
        // A manual grant has no order. Keep the original one-row-per-order-line guarantee.
        if (!$schema->hasColumn('ext_shop_entitlements', 'id')) {
            $db->statement("ALTER TABLE $table
                DROP PRIMARY KEY,
                MODIFY COLUMN order_id BIGINT UNSIGNED NULL,
                ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                ADD UNIQUE KEY ext_shop_order_item (order_id, item_no),
                ADD KEY ext_shop_owner_page (user_id, id),
                ADD KEY ext_shop_owner_source (user_id, order_id, id)");
        }
        if (!$schema->hasTable('ext_shop_grants')) {
            $schema->create('ext_shop_grants', static function (Blueprint $t): void {
                $t->unsignedBigInteger('entitlement_id')->primary();
                $t->unsignedBigInteger('product_id');
                $t->unsignedInteger('product_revision');
                $t->string('name', 200);
                $t->string('type_key', 96);
                $t->unsignedInteger('actor_id');
                $t->char('request_id', 36);
                $t->string('reason', 500);
                $t->unsignedInteger('revoked_by')->nullable();
                $t->string('revocation_reason', 500)->nullable();
                $t->unique(['actor_id', 'request_id'], 'ext_shop_grant_intent');
                $t->foreign('entitlement_id')->references('id')->on('ext_shop_entitlements')->restrictOnDelete();
            });
        }
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        if ($db->table('ext_shop_entitlements')->whereNull('order_id')->exists()) {
            throw new RuntimeException('Cannot remove manual grants while grants exist.');
        }
        $schema->dropIfExists('ext_shop_grants');
        $table = $db->getQueryGrammar()->wrapTable('ext_shop_entitlements');
        $db->statement("ALTER TABLE $table DROP INDEX ext_shop_owner_source, DROP INDEX ext_shop_owner_page,
            DROP INDEX ext_shop_order_item, DROP PRIMARY KEY, DROP COLUMN id,
            MODIFY COLUMN order_id BIGINT UNSIGNED NOT NULL, ADD PRIMARY KEY (order_id, item_no)");
    },
];

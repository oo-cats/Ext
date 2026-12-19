<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static fn (Builder $schema) => $schema->table('ext_shop_orders', static function (Blueprint $table): void {
        $table->index(['completed_at', 'id'], 'ext_shop_admin_recent');
        $table->index(['status', 'completed_at', 'id'], 'ext_shop_admin_status');
    }),
    'down' => static fn (Builder $schema) => $schema->table('ext_shop_orders', static function (Blueprint $table): void {
        $table->dropIndex('ext_shop_admin_recent');
        $table->dropIndex('ext_shop_admin_status');
    }),
];

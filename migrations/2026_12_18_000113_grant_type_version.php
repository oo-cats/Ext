<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_shop_grants', static function (Blueprint $table): void {
            $table->unsignedInteger('type_version')->default(1);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_shop_grants', static function (Blueprint $table): void {
            $table->dropColumn('type_version');
        });
    },
];

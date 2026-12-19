<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_shop_grants', static function (Blueprint $table): void {
            $table->string('source_kind', 24)->default('manual');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedTinyInteger('source_item')->nullable();
            $table->unique(['source_kind', 'source_id', 'source_item'], 'ext_grant_reward');
        });
    },
    'down' => static function (Builder $schema): void {
        if ($schema->getConnection()->table('ext_shop_grants')->whereNotNull('source_id')->exists()) {
            throw new RuntimeException('Activity grants still exist.');
        }
        $schema->table('ext_shop_grants', static function (Blueprint $table): void {
            $table->dropUnique('ext_grant_reward');
            $table->dropColumn(['source_kind', 'source_id', 'source_item']);
        });
    },
];

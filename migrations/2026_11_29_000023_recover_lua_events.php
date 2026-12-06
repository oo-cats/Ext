<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_lua_outbox', static function (Blueprint $table): void {
            $table->dateTime('available_at')->useCurrent();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 80)->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->index(['dispatched_at', 'failed_at', 'available_at', 'id'], 'ext_lua_outbox_ready');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_lua_outbox', static function (Blueprint $table): void {
            $table->dropIndex('ext_lua_outbox_ready');
            $table->dropColumn(['available_at', 'attempts', 'last_error', 'failed_at']);
        });
    },
];

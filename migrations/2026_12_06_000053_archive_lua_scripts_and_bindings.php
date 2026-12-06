<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_lua_scripts', static function (Blueprint $table): void {
            $table->dateTime('archived_at')->nullable();
            $table->index(['contract_version', 'archived_at', 'key'], 'ext_lua_scripts_archive_page');
        });
        $schema->table('ext_lua_bindings', static function (Blueprint $table): void {
            $table->dateTime('archived_at')->nullable();
            $table->index(['contract_version', 'archived_at', 'key'], 'ext_lua_bindings_archive_page');
            $table->index('script', 'ext_lua_bindings_script');
        });
        $schema->table('ext_lua_runs', static fn (Blueprint $table) => $table->index('script', 'ext_lua_runs_script'));
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_lua_runs', static fn (Blueprint $table) => $table->dropIndex('ext_lua_runs_script'));
        $schema->table('ext_lua_bindings', static function (Blueprint $table): void {
            $table->dropIndex('ext_lua_bindings_script');
            $table->dropIndex('ext_lua_bindings_archive_page');
            $table->dropColumn('archived_at');
        });
        $schema->table('ext_lua_scripts', static function (Blueprint $table): void {
            $table->dropIndex('ext_lua_scripts_archive_page');
            $table->dropColumn('archived_at');
        });
    },
];

<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_lua_scripts', static fn (Blueprint $table) => $table->char('draft_id', 32)->nullable());
        $db = $schema->getConnection();
        $db->table('ext_lua_scripts')->update(['draft_id' => $db->raw("REPLACE(UUID(), '-', '')")]);
        $schema->table('ext_lua_scripts', static fn (Blueprint $table) => $table->char('draft_id', 32)->change());
    },
    'down' => static fn (Builder $schema) => $schema->table('ext_lua_scripts', static fn (Blueprint $table) => $table->dropColumn('draft_id')),
];

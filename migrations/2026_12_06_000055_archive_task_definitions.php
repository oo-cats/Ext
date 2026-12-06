<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static fn (Builder $schema) => $schema->table('ext_task_definitions', static function (Blueprint $table): void {
        $table->dateTime('archived_at')->nullable();
        $table->index(['mode', 'archived_at', 'id'], 'ext_task_archive_list');
    }),
    'down' => static fn (Builder $schema) => $schema->table('ext_task_definitions', static function (Blueprint $table): void {
        $table->dropIndex('ext_task_archive_list');
        $table->dropColumn('archived_at');
    }),
];

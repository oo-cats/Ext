<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static fn (Builder $schema) => $schema->table('ext_task_rechecks',
        static fn (Blueprint $table) => $table->index(['definition_id', 'state', 'id'], 'ext_task_recheck_review')),
    'down' => static fn (Builder $schema) => $schema->table('ext_task_rechecks',
        static fn (Blueprint $table) => $table->dropIndex('ext_task_recheck_review')),
];

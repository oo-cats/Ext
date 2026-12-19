<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

$reports = [
    'ext_task_participations' => ['task_id', 'definition_revision', 'period_key', 'id', 'user_id'],
    'ext_task_completions' => ['task_id', 'definition_revision', 'period_key', 'id', 'user_id'],
    'ext_task_claims' => ['task_id', 'definition_revision', 'period_key', 'id', 'user_id'],
    'ext_achievement_awards' => ['achievement_id', 'definition_revision', 'status', 'id', 'user_id'],
    'ext_task_rechecks' => ['definition_id', 'definition_revision', 'state', 'period_key', 'id', 'user_id'],
];

return [
    'up' => static function (Builder $schema) use ($reports): void {
        foreach ($reports as $name => $columns) {
            $schema->table($name, static fn (Blueprint $t) => $t->index($columns, $name.'_report'));
        }
        $schema->table('ext_task_claims', static fn (Blueprint $t) => $t->index(['user_id', 'id'], 'ext_my_claims'));
        $schema->create('ext_achievement_batch_items', static function (Blueprint $t): void {
            $t->char('batch_id', 32);
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('award_id')->nullable();
            $t->primary(['batch_id', 'user_id']);
        });
    },
    'down' => static function (Builder $schema) use ($reports): void {
        $schema->dropIfExists('ext_achievement_batch_items');
        $schema->table('ext_task_claims', static fn (Blueprint $t) => $t->dropIndex('ext_my_claims'));
        foreach (array_keys($reports) as $name) {
            $schema->table($name, static fn (Blueprint $t) => $t->dropIndex($name.'_report'));
        }
    },
];

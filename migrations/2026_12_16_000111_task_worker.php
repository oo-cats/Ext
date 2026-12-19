<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_achievement_awards', static function (Blueprint $table): void {
            $table->unsignedInteger('reward_attempts')->default(0);
            $table->string('reward_error', 80)->nullable();
        });
        $schema->table('ext_task_rechecks', static function (Blueprint $table): void {
            $table->index(['user_id', 'state'], 'ext_task_recheck_member');
        });
        $db = $schema->getConnection();
        // Account visibility is irrelevant here. Only a physically absent account is terminal.
        $db->table('ext_task_rechecks')->whereIn('state', ['pending', 'running', 'blocked'])
            ->whereNotIn('user_id', $db->table('users')->select('id'))
            ->update(['state' => 'done', 'last_error' => 'subject_deleted', 'lease_token' => null, 'lease_until' => null]);
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_task_rechecks', static fn (Blueprint $table) => $table->dropIndex('ext_task_recheck_member'));
        $schema->table('ext_achievement_awards', static fn (Blueprint $table) => $table->dropColumn(['reward_attempts', 'reward_error']));
    },
];

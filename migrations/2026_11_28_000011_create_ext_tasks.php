<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_task_definitions', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('mode', 8);
            $t->boolean('enabled');
            $t->unsignedInteger('draft_revision')->default(1);
            $t->unsignedInteger('published_revision')->nullable();
            $t->json('draft');
            $t->unsignedInteger('creator_id');
            $t->index(['mode', 'id']);
        });
        $schema->create('ext_task_revisions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('revision');
            $t->json('definition');
            $t->unsignedInteger('publisher_id');
            $t->dateTime('published_at');
            $t->primary(['definition_id', 'revision']);
        });
        $schema->create('ext_task_claims', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('task_id');
            $t->string('period_key', 32);
            $t->unsignedInteger('definition_revision');
            $t->dateTime('claimed_at');
            $t->json('rewards')->nullable();
            $t->unique(['user_id', 'task_id', 'period_key'], 'ext_task_claim_cycle');
        });
        $schema->create('ext_achievement_awards', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('achievement_id');
            $t->unsignedInteger('definition_revision');
            $t->unsignedInteger('revision')->default(1);
            $t->string('status', 12);
            $t->string('reward_status', 12);
            $t->dateTime('awarded_at');
            $t->dateTime('retry_at')->nullable();
            $t->unsignedInteger('actor_id');
            $t->string('reason', 1000)->nullable();
            $t->unique(['user_id', 'achievement_id'], 'ext_achievement_subject');
            $t->index(['reward_status', 'retry_at', 'id'], 'ext_achievement_due');
        });
        $schema->create('ext_achievement_actions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('award_id');
            $t->unsignedInteger('revision');
            $t->unsignedInteger('actor_id');
            $t->string('status', 12);
            $t->string('reason', 1000)->nullable();
            $t->dateTime('created_at');
            $t->primary(['award_id', 'revision']);
        });
        $schema->create('ext_achievement_rewards', static function (Blueprint $t): void {
            $t->unsignedBigInteger('award_id');
            $t->unsignedSmallInteger('item_no');
            $t->string('type_key', 96);
            $t->json('receipt');
            $t->primary(['award_id', 'item_no']);
        });
        $schema->create('ext_achievement_scans', static function (Blueprint $t): void {
            $t->unsignedBigInteger('achievement_id')->primary();
            $t->unsignedInteger('definition_revision');
            $t->unsignedInteger('after_user_id');
            $t->dateTime('due_at')->index();
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_achievement_scans', 'ext_achievement_rewards', 'ext_achievement_actions', 'ext_achievement_awards',
            'ext_task_claims', 'ext_task_revisions', 'ext_task_definitions'] as $table) {
            $schema->dropIfExists($table);
        }
    },
];

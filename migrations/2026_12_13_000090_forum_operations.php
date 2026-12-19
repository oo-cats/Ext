<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_operations', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('actor_id');
            $t->string('permission', 64);
            $t->string('action', 64);
            $t->string('target', 32);
            $t->string('target_id', 96);
            $t->string('result', 32);
            $t->unsignedInteger('user_id')->nullable();
            $t->string('reference', 128)->nullable();
            $t->dateTime('created_at');
            $t->index(['target', 'target_id', 'id']);
            $t->index(['actor_id', 'id']);
            $t->index(['user_id', 'id']);
            $t->index(['created_at', 'id']);
        });
        $schema->create('ext_report_cases', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('type', 20);
            $t->string('target_id', 96);
            $t->string('version', 64);
            $t->char('active_key', 64)->nullable()->unique();
            $t->unsignedInteger('owner_id')->nullable();
            $t->unsignedInteger('post_id')->nullable();
            $t->unsignedInteger('assignee_id')->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->string('status', 16)->default('open');
            $t->unsignedInteger('total')->default(0);
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
            $t->index(['status', 'id']);
            $t->index(['type', 'target_id', 'id']);
            $t->index(['assignee_id', 'id']);
            $t->index(['owner_id', 'id']);
        });
        $schema->create('ext_report_events', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('case_id');
            $t->unsignedInteger('actor_id');
            $t->unsignedInteger('reporter_id')->nullable();
            $t->string('action', 20);
            $t->string('reason', 1000);
            $t->char('request_id', 36);
            $t->char('digest', 64);
            $t->dateTime('created_at');
            $t->unique(['actor_id', 'request_id']);
            $t->unique(['case_id', 'reporter_id']);
            $t->index(['case_id', 'id']);
            $t->index(['reporter_id', 'case_id']);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_report_events');
        $schema->dropIfExists('ext_report_cases');
        $schema->dropIfExists('ext_operations');
    },
];

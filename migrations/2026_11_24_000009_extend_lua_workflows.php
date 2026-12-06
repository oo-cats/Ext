<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        foreach (['ext_lua_scripts', 'ext_lua_versions', 'ext_lua_bindings', 'ext_lua_runs'] as $name) {
            $schema->table($name, static fn (Blueprint $t) => $t->unsignedTinyInteger('contract_version')->default(1));
        }
        foreach (['ext_lua_scripts', 'ext_lua_versions'] as $name) {
            $schema->table($name, static function (Blueprint $t): void {
                $t->string('kind', 12)->default('script');
                $t->text('imports')->nullable();
            });
        }
        $schema->table('ext_lua_bindings', static function (Blueprint $t): void {
            $t->unsignedInteger('policy_revision')->default(1);
            $t->unsignedInteger('hook_version')->default(1);
            $t->string('control_state', 12)->nullable();
            $t->text('grant_json')->nullable();
            $t->string('run_mode', 12)->nullable();
            $t->dateTime('pending_at')->nullable();
        });
        $schema->table('ext_lua_runs', static function (Blueprint $t): void {
            $t->string('state', 32)->change();
            $t->string('mode', 12)->nullable();
            $t->string('stage', 16)->nullable();
            $t->unsignedInteger('page_no')->default(1);
            $t->mediumText('page_state')->nullable();
            $t->mediumText('run_snapshot')->nullable();
            $t->index(['contract_version', 'state', 'available_at', 'id'], 'ext_lua_contract_due');
            $t->index(['contract_version', 'state', 'lease_until', 'id'], 'ext_lua_contract_lease');
        });
        $schema->create('ext_lua_controls', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('background')->default(true);
            $t->boolean('online')->default(true);
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('editor_id')->nullable();
        });
        $schema->getConnection()->table('ext_lua_controls')->insert(['id' => 1]);
        $schema->create('ext_lua_run_steps', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('run_id');
            $t->unsignedInteger('page_no');
            $t->unsignedInteger('ordinal');
            $t->char('step_key', 64)->nullable();
            $t->string('method', 100);
            $t->unsignedInteger('api_version');
            $t->string('kind', 12);
            $t->char('digest', 64);
            $t->mediumText('input');
            $t->mediumText('result');
            $t->mediumText('plan')->nullable();
            $t->mediumText('receipt')->nullable();
            $t->unique(['run_id', 'page_no', 'ordinal']);
            $t->unique(['run_id', 'step_key']);
            $t->index(['run_id', 'kind', 'id'], 'ext_lua_steps_kind');
            $t->foreign('run_id')->references('id')->on('ext_lua_runs')->cascadeOnDelete();
        });
        $schema->create('ext_lua_state', static function (Blueprint $t): void {
            $t->string('binding_key', 80);
            $t->string('state_key', 80);
            $t->unsignedInteger('revision');
            $t->mediumText('value');
            $t->primary(['binding_key', 'state_key']);
        });
        $schema->create('ext_lua_outbox', static function (Blueprint $t): void {
            $t->id();
            $t->char('producer_key', 64)->unique();
            $t->string('kind', 100);
            $t->unsignedInteger('version')->default(1);
            $t->string('scope', 100);
            $t->string('subject_id', 32)->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->mediumText('payload');
            $t->dateTime('created_at');
            $t->dateTime('dispatched_at')->nullable();
            $t->index(['dispatched_at', 'id']);
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_lua_outbox', 'ext_lua_state', 'ext_lua_run_steps', 'ext_lua_controls'] as $name) {
            $schema->dropIfExists($name);
        }
        $schema->table('ext_lua_runs', static function (Blueprint $t): void {
            $t->dropIndex('ext_lua_contract_due');
            $t->dropIndex('ext_lua_contract_lease');
            $t->dropColumn(['contract_version', 'mode', 'stage', 'page_no', 'page_state', 'run_snapshot']);
        });
        $schema->table('ext_lua_bindings', static fn (Blueprint $t) =>
            $t->dropColumn(['contract_version', 'policy_revision', 'hook_version', 'control_state', 'grant_json', 'run_mode', 'pending_at']));
        foreach (['ext_lua_versions', 'ext_lua_scripts'] as $name) {
            $schema->table($name, static fn (Blueprint $t) => $t->dropColumn(['contract_version', 'kind', 'imports']));
        }
    },
];

<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_lua_scripts', static function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->string('title', 160);
            $table->text('source');
            $table->text('apis');
            $table->text('parameters');
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('editor_id');
            $table->dateTime('updated_at');
        });
        $schema->create('ext_lua_versions', static function (Blueprint $table): void {
            $table->string('script', 80);
            $table->unsignedInteger('version');
            $table->unsignedInteger('draft_revision');
            $table->string('title', 160);
            $table->text('source');
            $table->text('apis');
            $table->text('dependencies');
            $table->text('parameters');
            $table->char('digest', 64);
            $table->unsignedBigInteger('publisher_id');
            $table->dateTime('published_at');
            $table->primary(['script', 'version']);
            $table->unique(['script', 'draft_revision']);
        });
        $schema->create('ext_lua_bindings', static function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->string('hook', 100);
            $table->string('scope', 100);
            $table->string('slot', 80);
            $table->string('script', 80);
            $table->unsignedInteger('version');
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('executor_id');
            $table->boolean('active');
            $table->text('params');
            $table->unsignedInteger('interval_minutes')->nullable();
            $table->dateTime('next_at')->nullable();
            $table->unique(['hook', 'scope', 'slot'], 'ext_lua_binding_slot');
            $table->index(['active', 'next_at']);
        });
        $schema->create('ext_lua_runs', static function (Blueprint $table): void {
            $table->id();
            $table->string('hook', 100);
            $table->string('phase', 16);
            $table->string('scope', 100);
            $table->string('script', 80)->nullable();
            $table->unsignedInteger('version')->nullable();
            $table->string('binding', 80)->nullable();
            $table->unsignedInteger('binding_revision')->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->string('subject_id', 32)->nullable();
            $table->string('source', 100);
            $table->text('params');
            $table->text('payload');
            $table->char('trigger_key', 64)->nullable()->unique();
            $table->char('cause', 32)->nullable();
            $table->unsignedTinyInteger('depth')->default(0);
            $table->string('state', 20);
            $table->string('error', 80)->nullable();
            $table->dateTime('as_of');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('available_at');
            $table->dateTime('lease_until')->nullable();
            $table->char('lease_token', 32)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('prepared')->default(false);
            $table->text('result')->nullable();
            $table->text('trace')->nullable();
            $table->char('digest', 64)->nullable();
            $table->unsignedInteger('count')->default(0);
            $table->index(['state', 'available_at', 'id'], 'ext_lua_runs_due');
            $table->index(['cause', 'binding']);
        });
        $schema->create('ext_lua_run_items', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->char('key', 64);
            $table->string('api', 100);
            $table->unsignedInteger('api_version');
            $table->text('data');
            $table->string('state', 16);
            $table->string('error', 80)->nullable();
            $table->text('receipt')->nullable();
            $table->unique(['run_id', 'key']);
            $table->index(['run_id', 'state', 'id'], 'ext_lua_pending_items');
            $table->foreign('run_id')->references('id')->on('ext_lua_runs')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_lua_run_items', 'ext_lua_runs', 'ext_lua_bindings', 'ext_lua_versions', 'ext_lua_scripts'] as $table) {
            $schema->dropIfExists($table);
        }
    },
];

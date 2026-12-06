<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_canvas_boards', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('key', 48)->unique();
            $t->json('settings');
            $t->unsignedInteger('settings_revision')->default(1);
            $t->unsignedInteger('generation')->default(1);
            $t->unsignedBigInteger('head_revision')->default(1);
            $t->unsignedBigInteger('visible_revision')->nullable();
            $t->unsignedBigInteger('facts_revision')->default(1);
            $t->boolean('facts_ready')->default(true);
            $t->char('session_id', 32)->nullable();
            $t->unsignedBigInteger('render_revision')->nullable();
            $t->char('render_token', 32)->nullable();
            $t->dateTime('render_due')->nullable();
            $t->string('render_error', 40)->nullable();
        });
        $schema->create('ext_canvas_board_revisions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('board_id');
            $t->unsignedBigInteger('revision');
            $t->unsignedInteger('generation');
            $t->string('operation', 24);
            $t->unsignedInteger('actor_id')->nullable();
            $t->unsignedBigInteger('source_revision')->nullable();
            $t->json('settings');
            $t->json('manifest');
            $t->dateTime('created_at');
            $t->primary(['board_id', 'revision']);
        });
        $schema->create('ext_canvas_layers', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('board_id');
            $t->unsignedInteger('author_id')->nullable();
            $t->dateTime('first_published_at')->nullable();
            $t->unsignedBigInteger('latest_revision')->default(0);
            $t->unsignedBigInteger('active_revision')->nullable();
            $t->unsignedInteger('position')->nullable();
            $t->index(['board_id', 'author_id', 'active_revision', 'first_published_at'], 'ext_canvas_layer_author');
            $t->index(['board_id', 'active_revision', 'position'], 'ext_canvas_layer_active');
        });
        $schema->create('ext_canvas_contents', static function (Blueprint $t): void {
            $t->char('digest', 64)->primary();
            $t->longText('payload');
            $t->unsignedInteger('strokes');
            $t->unsignedInteger('points');
            $t->unsignedInteger('stickers');
        });
        $schema->create('ext_canvas_layer_revisions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('layer_id');
            $t->unsignedBigInteger('revision');
            $t->unsignedInteger('actor_id');
            $t->char('digest', 64);
            $t->dateTime('created_at');
            $t->primary(['layer_id', 'revision']);
        });
        $schema->create('ext_canvas_drafts', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->unsignedBigInteger('board_id');
            $t->unsignedBigInteger('layer_id');
            $t->unsignedInteger('author_id');
            $t->unsignedInteger('generation');
            $t->unsignedBigInteger('base_revision');
            $t->unsignedBigInteger('revision')->default(1);
            $t->unsignedInteger('media_revision')->default(1);
            $t->char('digest', 64);
            $t->char('saved_lease', 32)->nullable();
            $t->unsignedInteger('saved_lease_revision')->default(0);
            $t->unsignedInteger('saved_op_seq')->default(0);
            $t->dateTime('updated_at');
            $t->unique(['layer_id', 'generation']);
            $t->index(['board_id', 'author_id']);
        });
        $schema->create('ext_canvas_likes', static function (Blueprint $t): void {
            $t->unsignedBigInteger('layer_id');
            $t->unsignedInteger('user_id');
            $t->dateTime('created_at');
            $t->primary(['layer_id', 'user_id']);
            $t->index(['layer_id', 'created_at', 'user_id']);
        });
        $schema->create('ext_canvas_media', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->unsignedBigInteger('board_id');
            $t->char('draft_id', 32);
            $t->char('attachment_id', 32);
            $t->boolean('shared');
            $t->unique(['draft_id', 'attachment_id']);
        });
        $schema->create('ext_canvas_sessions', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->unsignedBigInteger('board_id');
            $t->unsignedInteger('generation');
            $t->unsignedInteger('host_id');
            $t->unsignedInteger('revision')->default(1);
            $t->boolean('shared');
            $t->boolean('join_open');
            $t->dateTime('ended_at')->nullable();
        });
        $schema->create('ext_canvas_seats', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->char('session_id', 32);
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('layer_id');
            $t->char('draft_id', 32);
            $t->char('client_id', 32);
            $t->unsignedInteger('revision')->default(1);
            $t->dateTime('expires_at');
            $t->dateTime('activity_at');
            $t->dateTime('joined_at');
            $t->unique(['session_id', 'user_id']);
            $t->unique(['session_id', 'layer_id']);
        });
        $schema->create('ext_canvas_tickets', static function (Blueprint $t): void {
            $t->char('digest', 64)->primary();
            $t->json('payload');
            $t->dateTime('expires_at')->index();
        });
        $schema->create('ext_canvas_receipts', static function (Blueprint $t): void {
            $t->char('key', 64)->primary();
            $t->char('digest', 64);
            $t->json('receipt');
            $t->dateTime('created_at')->index();
        });
        $schema->create('ext_canvas_fact_changes', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('board_id');
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('revision');
            $t->dateTime('occurred_at');
            $t->unique(['board_id', 'user_id', 'revision'], 'ext_canvas_fact_change');
        });
        $settings = json_encode(['enabled' => true, 'title' => '画板', 'width' => 1600, 'height' => 400,
            'displayOn' => ['home'], 'background' => ['color' => '#ffffff', 'attachmentId' => null, 'layout' => 'cover'],
            'maxEditors' => 1, 'danmakuEnabled' => true], JSON_THROW_ON_ERROR);
        $db = $schema->getConnection();
        $id = $db->table('ext_canvas_boards')->insertGetId(['key' => 'community', 'settings' => $settings]);
        $db->table('ext_canvas_board_revisions')->insert(['board_id' => $id, 'revision' => 1, 'generation' => 1,
            'operation' => 'install', 'settings' => $settings, 'manifest' => '[]', 'created_at' => gmdate('Y-m-d H:i:s')]);
    },
    'down' => static function (Builder $schema): void {
        // Release only references created by this module.
        $schema->getConnection()->table('ext_attachment_refs')->whereIn('scope', [
            'canvas.draft', 'canvas.layer_revision', 'canvas.board_revision',
        ])->delete();
        $schema->getConnection()->table('ext_task_dependencies')->where('source_kind', 'canvas')->delete();
        foreach (['fact_changes', 'receipts', 'tickets', 'seats', 'sessions', 'media', 'likes', 'drafts',
            'layer_revisions', 'contents', 'layers', 'board_revisions', 'boards'] as $table) {
            $schema->dropIfExists('ext_canvas_'.$table);
        }
    },
];

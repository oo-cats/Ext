<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_canvas_periods', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('board_id');
            $table->unsignedBigInteger('number');
            $table->dateTime('opened_at', 6);
            $table->dateTime('closed_at', 6)->nullable();
            $table->string('close_kind', 12)->nullable();
            $table->unsignedInteger('closed_by')->nullable();
            $table->dateTime('scheduled_boundary_at', 6)->nullable();
            $table->unsignedBigInteger('sealed_revision')->nullable();
            $table->unsignedBigInteger('archive_head_revision')->nullable();
            $table->unsignedBigInteger('archive_visible_revision')->nullable();
            $table->dateTime('archive_accessed_at')->nullable();
            $table->dateTime('archive_render_due', 6)->nullable();
            $table->char('archive_render_token', 32)->nullable();
            $table->string('archive_render_error', 40)->nullable();
            $table->unsignedBigInteger('last_danmaku_seq')->default(0);
            $table->unique(['board_id', 'number'], 'ext_canvas_period_number');
            $table->unique(['board_id', 'scheduled_boundary_at'], 'ext_canvas_period_boundary');
            $table->index(['board_id', 'closed_at', 'id'], 'ext_canvas_period_closed');
            $table->index(['archive_render_due', 'id'], 'ext_canvas_archive_render_due');
            $table->index(['archive_accessed_at', 'id'], 'ext_canvas_archive_access');
        });
        $schema->create('ext_canvas_danmaku', static function (Blueprint $table): void {
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('seq');
            $table->unsignedInteger('author_id')->nullable();
            $table->char('request_id', 32);
            $table->string('text', 80);
            $table->dateTime('sent_at', 6);
            $table->unsignedBigInteger('shuffle_key');
            $table->primary(['period_id', 'seq']);
            $table->unique(['period_id', 'author_id', 'request_id'], 'ext_canvas_danmaku_request');
            $table->index(['period_id', 'shuffle_key', 'seq'], 'ext_canvas_danmaku_shuffle');
            $table->index(['author_id', 'period_id', 'seq'], 'ext_canvas_danmaku_author');
        });
        $schema->create('ext_canvas_period_layer_removals', static function (Blueprint $table): void {
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('layer_id');
            $table->unsignedInteger('actor_id');
            $table->unsignedBigInteger('board_revision');
            $table->dateTime('removed_at', 6);
            $table->primary(['period_id', 'layer_id']);
        });
        $schema->table('ext_canvas_boards', static function (Blueprint $table): void {
            $table->unsignedBigInteger('current_period_id')->nullable();
            $table->unsignedBigInteger('revision_seq')->default(1);
            $table->dateTime('next_rollover_at', 6)->nullable();
            $table->index(['next_rollover_at', 'id'], 'ext_canvas_rollover_due');
        });
        $scoped = ['board_revisions', 'layers', 'drafts'];
        foreach ($scoped as $name) {
            $schema->table('ext_canvas_'.$name, static fn (Blueprint $table) => $table->unsignedBigInteger('period_id')->nullable());
        }

        $db = $schema->getConnection();
        $db->transaction(static function () use ($db, $scoped): void {
            foreach ($db->table('ext_canvas_boards')->orderBy('id')->lockForUpdate()->get() as $board) {
                $id = $db->table('ext_canvas_periods')->insertGetId(['board_id' => $board->id, 'number' => 1,
                    'opened_at' => $db->table('ext_canvas_board_revisions')->where('board_id', $board->id)->min('created_at') ?? gmdate('Y-m-d H:i:s')]);
                foreach ($scoped as $name) {
                    $db->table('ext_canvas_'.$name)->where('board_id', $board->id)->update(['period_id' => $id]);
                }
                $db->table('ext_canvas_boards')->where('id', $board->id)->update(['current_period_id' => $id,
                    'revision_seq' => $db->table('ext_canvas_board_revisions')->where('board_id', $board->id)->max('revision') ?? $board->head_revision]);
            }
        });
        foreach ($scoped as $name) {
            $schema->table('ext_canvas_'.$name, static fn (Blueprint $table) => $table->unsignedBigInteger('period_id')->change());
        }
        $schema->table('ext_canvas_boards', static fn (Blueprint $table) => $table->unsignedBigInteger('current_period_id')->change());
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        if ($db->table('ext_canvas_periods')->whereNotNull('closed_at')->exists()
            || $db->table('ext_canvas_danmaku')->exists() || $db->table('ext_canvas_period_layer_removals')->exists()) {
            throw new RuntimeException('Restore the pre-upgrade backup to roll back canvas periods after their use.');
        }
        foreach (['board_revisions', 'layers', 'drafts'] as $name) {
            $schema->table('ext_canvas_'.$name, static fn (Blueprint $table) => $table->dropColumn('period_id'));
        }
        $schema->table('ext_canvas_boards', static function (Blueprint $table): void {
            $table->dropIndex('ext_canvas_rollover_due');
            $table->dropColumn(['current_period_id', 'revision_seq', 'next_rollover_at']);
        });
        foreach (['period_layer_removals', 'danmaku', 'periods'] as $name) {
            $schema->dropIfExists('ext_canvas_'.$name);
        }
    },
];

<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_canvas_periods', static function (Blueprint $table): void {
            $table->unsignedBigInteger('danmaku_visibility_revision')->default(0);
        });
        $schema->table('ext_canvas_danmaku', static function (Blueprint $table): void {
            $table->string('visibility', 12)->default('visible');
            $table->index(['period_id', 'visibility', 'seq'], 'ext_canvas_danmaku_visible_seq');
            $table->index(['period_id', 'visibility', 'shuffle_key', 'seq'], 'ext_canvas_danmaku_visible_shuffle');
        });
        $schema->create('ext_canvas_danmaku_actions', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('seq');
            $table->unsignedBigInteger('visibility_revision')->nullable();
            $table->unsignedInteger('actor_id');
            $table->string('visibility', 12);
            $table->string('reason', 240)->nullable();
            $table->dateTime('created_at', 6);
            $table->unique(['period_id', 'visibility_revision'], 'ext_canvas_danmaku_action_revision');
            $table->index(['period_id', 'seq', 'id'], 'ext_canvas_danmaku_action_message');
            $table->foreign(['period_id', 'seq'])
                ->references(['period_id', 'seq'])->on('ext_canvas_danmaku')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_canvas_danmaku_actions');
        $schema->table('ext_canvas_danmaku', static function (Blueprint $table): void {
            $table->dropIndex('ext_canvas_danmaku_visible_seq');
            $table->dropIndex('ext_canvas_danmaku_visible_shuffle');
            $table->dropColumn('visibility');
        });
        $schema->table('ext_canvas_periods', static function (Blueprint $table): void {
            $table->dropColumn('danmaku_visibility_revision');
        });
    },
];

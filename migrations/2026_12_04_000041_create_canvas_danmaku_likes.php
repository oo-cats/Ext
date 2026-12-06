<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_canvas_danmaku_likes', static function (Blueprint $table): void {
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('seq');
            $table->unsignedInteger('user_id');
            $table->dateTime('created_at');
            $table->primary(['period_id', 'seq', 'user_id']);
            $table->index(['user_id', 'period_id', 'seq'], 'ext_canvas_danmaku_likes_user');
            $table->foreign(['period_id', 'seq'])
                ->references(['period_id', 'seq'])->on('ext_canvas_danmaku')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_canvas_danmaku_likes'),
];

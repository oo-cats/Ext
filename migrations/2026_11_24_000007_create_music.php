<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_audio', static function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('mime', 32);
            $table->unsignedInteger('bytes');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        $schema->create('ext_audio_usage', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->char('audio_id', 32);
            $table->primary(['post_id', 'audio_id']);
            $table->index(['audio_id', 'post_id']);
            $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
            $table->foreign('audio_id')->references('id')->on('ext_audio')->cascadeOnDelete();
        });
        $schema->create('ext_music_tracks', static function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->string('title', 120);
            $table->string('artist', 120);
            $table->foreign('id')->references('id')->on('ext_audio')->cascadeOnDelete();
        });
        $schema->create('ext_music_references', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->string('kind', 8);
            $table->char('target_id', 32);
            $table->primary(['post_id', 'kind', 'target_id']);
            $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_music_references', 'ext_music_tracks', 'ext_audio_usage', 'ext_audio'] as $table) {
            $schema->dropIfExists($table);
        }
    },
];

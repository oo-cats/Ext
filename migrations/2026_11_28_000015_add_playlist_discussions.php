<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->unsignedInteger('ext_music_playlist_revision')->nullable();
        });
        $schema->create('ext_music_discussion_tracks', static function (Blueprint $table): void {
            $table->unsignedInteger('discussion_id');
            $table->unsignedSmallInteger('position');
            $table->char('track_id', 32);
            $table->primary(['discussion_id', 'position']);
            $table->unique(['discussion_id', 'track_id']);
            $table->index(['position', 'discussion_id']);
            $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $table->foreign('track_id')->references('id')->on('ext_music_tracks')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_music_discussion_tracks');
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->dropColumn('ext_music_playlist_revision');
        });
    },
];

<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_music_tracks', static function (Blueprint $table): void {
            $table->dropForeign(['id']);
            $table->foreign('id')->references('id')->on('ext_attachments')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_music_tracks', static function (Blueprint $table): void {
            $table->dropForeign(['id']);
            $table->foreign('id')->references('id')->on('ext_attachments')->restrictOnDelete();
        });
    },
];

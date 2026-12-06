<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->unsignedBigInteger('ext_music_folder_id')->nullable();
            $table->unique('ext_music_folder_id');
            $table->foreign('ext_music_folder_id')->references('id')->on('ext_attachment_entries')->nullOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->dropForeign(['ext_music_folder_id']);
            $table->dropUnique(['ext_music_folder_id']);
            $table->dropColumn('ext_music_folder_id');
        });
    },
];

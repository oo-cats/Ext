<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_images', static function (Blueprint $table): void {
            $table->string('filename', 255)->nullable();
        });
        foreach (['ext_images', 'ext_audio'] as $name) {
            $schema->table($name, static function (Blueprint $table): void {
                $table->dateTime('uploaded_at')->default('1970-01-01 00:00:00');
                $table->dateTime('trashed_at')->nullable();
                $table->index(['user_id', 'trashed_at', 'uploaded_at', 'id']);
            });
        }
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_images', 'ext_audio'] as $name) {
            $schema->table($name, static function (Blueprint $table): void {
                $table->dropIndex(['user_id', 'trashed_at', 'uploaded_at', 'id']);
                $table->dropColumn(['uploaded_at', 'trashed_at']);
            });
        }
        $schema->table('ext_images', static function (Blueprint $table): void {
            $table->dropColumn('filename');
        });
    },
];

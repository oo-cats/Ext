<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('posts', static function (Blueprint $table): void {
            $table->unsignedInteger('ext_parent_post_id')->nullable();
            $table->index(['ext_parent_post_id', 'number'], 'ext_posts_parent_number');
            $table->foreign('ext_parent_post_id')->references('id')->on('posts')->nullOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('posts', static function (Blueprint $table): void {
            $table->dropForeign(['ext_parent_post_id']);
            $table->dropIndex('ext_posts_parent_number');
            $table->dropColumn('ext_parent_post_id');
        });
    },
];

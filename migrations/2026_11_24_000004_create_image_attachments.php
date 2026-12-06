<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_images', static function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('mime', 24);
            $table->unsignedInteger('bytes');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        $schema->create('ext_image_usage', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->char('image_id', 32);
            $table->primary(['post_id', 'image_id']);
            $table->index(['image_id', 'post_id']);
            $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
            $table->foreign('image_id')->references('id')->on('ext_images')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_image_usage');
        $schema->dropIfExists('ext_images');
    },
];

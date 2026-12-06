<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_post_theme_choices', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedBigInteger('style_version_id');
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_post_theme_choices'),
];

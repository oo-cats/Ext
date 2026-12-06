<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_profiles', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->json('draft');
            $table->unsignedInteger('published_revision')->nullable();
            $table->json('publication')->nullable();
            $table->boolean('is_public')->default(false);
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_profiles'),
];

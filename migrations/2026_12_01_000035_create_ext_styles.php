<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_styles', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('author_id')->nullable()->index();
            $table->foreign('author_id')->references('id')->on('users')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->json('draft');
        });
        $schema->create('ext_style_versions', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('style_id');
            $table->foreign('style_id')->references('id')->on('ext_styles')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('target_key', 96);
            $table->unsignedInteger('target_version');
            $table->boolean('enabled')->default(true);
            $table->json('presentation');
            $table->text('css');
            $table->unique(['style_id', 'revision']);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_style_versions');
        $schema->dropIfExists('ext_styles');
    },
];

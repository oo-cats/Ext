<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_assignments', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('catalogue_id');
            $table->string('chapter_id', 48)->collation('utf8mb4_bin');
            $table->unsignedInteger('user_id');
            $table->string('title', 200);
            $table->unsignedInteger('discussion_id')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unique(['catalogue_id', 'chapter_id', 'user_id', 'title'], 'ext_wiki_assignment_unique');
            $table->index(['catalogue_id', 'chapter_id', 'id'], 'ext_wiki_assignment_chapter');
            $table->index(['user_id', 'id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
            $table->foreign('discussion_id')->references('id')->on('discussions')->nullOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_assignments'),
];

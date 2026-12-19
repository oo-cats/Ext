<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_chapter_tags', static function (Blueprint $t): void {
            $t->char('edition_id', 32);
            $t->unsignedInteger('tag_id');
            $t->string('chapter_id', 48)->collation('utf8mb4_bin');
            $t->primary(['edition_id', 'tag_id', 'chapter_id']);
            $t->index(['tag_id', 'edition_id']);
            $t->foreign('edition_id')->references('id')->on('ext_wiki_editions')->cascadeOnDelete();
            $t->foreign('tag_id')->references('id')->on('tags')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_chapter_tags'),
];

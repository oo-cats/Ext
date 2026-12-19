<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_document_exports', static function (Blueprint $t): void {
            $t->char('chapter_of', 32)->nullable();
            $t->char('chapter_key', 64)->nullable()->unique();
            $t->char('file_hash', 64)->nullable();
            $t->unsignedInteger('file_bytes')->nullable();
            $t->index(['chapter_of','status']);
        });
        $schema->table('ext_wiki_editions', static fn (Blueprint $t) => $t->boolean('chapter_files')->default(false));
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('ext_document_exports')->whereNotNull('chapter_of')->delete();
        $schema->table('ext_document_exports', static function (Blueprint $t): void {
            $t->dropUnique(['chapter_key']);
            $t->dropIndex(['chapter_of','status']);
            $t->dropColumn(['chapter_of','chapter_key','file_hash','file_bytes']);
        });
        $schema->table('ext_wiki_editions', static fn (Blueprint $t) => $t->dropColumn('chapter_files'));
    },
];

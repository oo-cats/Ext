<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        // Editions share the PDF queue. Only personal downloads have an expiry date.
        $schema->table('ext_document_exports', static fn (Blueprint $t) => $t->dateTime('expires_at')->nullable()->change());
        $schema->create('ext_wiki_catalogues', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('title', 200);
            $t->unsignedBigInteger('head_id')->nullable();
            $t->unsignedInteger('last_number')->default(0);
            $t->char('current_id', 32)->nullable();
            $t->char('pending_id', 32)->nullable();
        });
        $schema->create('ext_wiki_editions', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->unsignedBigInteger('catalogue_id');
            $t->unsignedBigInteger('revision_id');
            $t->unsignedInteger('number');
            $t->mediumText('outline');
            $t->mediumText('access_scope');
            $t->char('manifest_hash', 64);
            $t->char('pdf_hash', 64)->nullable();
            $t->unique(['catalogue_id', 'number']);
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues');
            $t->foreign('id')->references('id')->on('ext_document_exports');
        });
        $schema->create('ext_wiki_edition_pages', static function (Blueprint $t): void {
            $t->char('edition_id', 32);
            $t->unsignedInteger('discussion_id');
            $t->mediumText('html');
            $t->mediumText('bylines');
            $t->primary(['edition_id', 'discussion_id']);
            $t->foreign('edition_id')->references('id')->on('ext_wiki_editions')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_edition_pages');
        $schema->dropIfExists('ext_wiki_editions');
        $schema->dropIfExists('ext_wiki_catalogues');
        $schema->getConnection()->table('ext_document_exports')->whereNull('expires_at')->update(['expires_at' => gmdate('Y-m-d H:i:s')]);
        $schema->table('ext_document_exports', static fn (Blueprint $t) => $t->dateTime('expires_at')->nullable(false)->change());
    },
];

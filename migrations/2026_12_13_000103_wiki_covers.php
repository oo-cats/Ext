<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_canvas_cover_grants', static function (Blueprint $t): void {
            $t->unsignedBigInteger('board_id');
            $t->unsignedBigInteger('catalogue_id');
            $t->unsignedInteger('granted_by');
            $t->dateTime('granted_at');
            $t->primary(['board_id', 'catalogue_id']);
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_cover_assets', static function (Blueprint $t): void {
            $t->char('id', 32)->primary();
            $t->char('fingerprint', 64)->nullable()->unique();
            $t->unsignedInteger('owner_id');
            $t->unsignedBigInteger('catalogue_id')->nullable();
            $t->char('attachment_id', 32);
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->mediumText('canvas')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('withdrawn_at')->nullable();
            $t->index(['expires_at','id']);
            $t->index(['owner_id','expires_at']);
            $t->foreign('attachment_id')->references('id')->on('ext_attachments')->restrictOnDelete();
        });
        $schema->create('ext_wiki_cover_uses', static function (Blueprint $t): void {
            $t->string('subject', 96)->primary();
            $t->char('asset_id', 32);
            $t->foreign('asset_id')->references('id')->on('ext_wiki_cover_assets')->restrictOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_cover_uses');
        $schema->dropIfExists('ext_wiki_cover_assets');
        $schema->dropIfExists('ext_canvas_cover_grants');
        $schema->getConnection()->table('ext_attachment_refs')->where('scope', 'document.cover')->delete();
    },
];

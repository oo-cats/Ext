<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_revision_blobs', static function (Blueprint $table): void {
            $table->char('digest', 64)->primary();
            $table->longText('content');
        });
        $schema->create('ext_revision_commits', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('kind', 48);
            $table->string('subject', 120);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->char('digest', 64);
            $table->unsignedInteger('author_id')->nullable();
            $table->dateTime('created_at');
            $table->boolean('published')->default(false);
            $table->index(['kind', 'subject', 'published', 'id'], 'ext_revision_published_history');
            $table->foreign('digest')->references('digest')->on('ext_revision_blobs');
            $table->foreign('parent_id')->references('id')->on('ext_revision_commits')->nullOnDelete();
        });
        $schema->create('ext_revision_heads', static function (Blueprint $table): void {
            $table->string('kind', 48);
            $table->string('subject', 120);
            $table->unsignedBigInteger('commit_id')->nullable();
            $table->primary(['kind', 'subject']);
            $table->foreign('commit_id')->references('id')->on('ext_revision_commits');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('ext_attachment_refs')->where('scope', 'profile-history')->delete();
        $schema->dropIfExists('ext_revision_heads');
        $schema->dropIfExists('ext_revision_commits');
        $schema->dropIfExists('ext_revision_blobs');
    },
];

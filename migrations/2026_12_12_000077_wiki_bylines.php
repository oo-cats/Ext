<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_wiki_proposals', static fn (Blueprint $table) => $table->text('byline_reason')->nullable());
        $schema->create('ext_wiki_byline_invites', static function (Blueprint $table): void {
            $table->unsignedBigInteger('candidate_id');
            $table->char('paragraph_id', 18);
            $table->unsignedInteger('user_id');
            $table->dateTime('confirmed_at')->nullable();
            $table->primary(['candidate_id', 'paragraph_id', 'user_id']);
            $table->index(['user_id', 'candidate_id']);
            $table->foreign('candidate_id')->references('id')->on('ext_revision_commits')->onDelete('cascade');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_byline_invites');
        $schema->table('ext_wiki_proposals', static fn (Blueprint $table) => $table->dropColumn('byline_reason'));
    },
];

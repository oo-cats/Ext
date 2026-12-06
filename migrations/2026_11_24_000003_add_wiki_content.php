<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->json('ext_wiki_fields')->nullable();
        });
        $schema->create('ext_wiki_links', static function (Blueprint $table): void {
            $table->unsignedInteger('source_post_id');
            $table->unsignedInteger('target_id');
            $table->string('kind', 8);
            $table->primary(['source_post_id', 'kind', 'target_id']);
            $table->index(['target_id', 'kind', 'source_post_id'], 'ext_wiki_links_incoming');
            $table->foreign('source_post_id')->references('id')->on('posts')->cascadeOnDelete();
            $table->foreign('target_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_votes', static function (Blueprint $table): void {
            $table->unsignedInteger('discussion_id');
            $table->unsignedInteger('user_id');
            $table->unsignedTinyInteger('score');
            $table->primary(['discussion_id', 'user_id']);
            $table->index(['discussion_id', 'score', 'user_id']);
            $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_votes');
        $schema->dropIfExists('ext_wiki_links');
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->dropColumn('ext_wiki_fields');
        });
    },
];

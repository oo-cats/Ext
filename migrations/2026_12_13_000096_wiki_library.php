<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_wiki_votes', static fn (Blueprint $t) => $t->index(['user_id', 'discussion_id'], 'ext_votes_owner'));
        $schema->table('ext_wiki_collections', static fn (Blueprint $t) => $t->unsignedInteger('episode')->nullable());
        $schema->create('ext_wiki_follows', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->unsignedInteger('discussion_id');
            $t->unsignedBigInteger('read_commit_id');
            $t->primary(['user_id', 'discussion_id']);
            $t->index(['discussion_id', 'user_id']);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_follow_updates', static function (Blueprint $t): void {
            $t->unsignedInteger('discussion_id')->primary();
            $t->unsignedBigInteger('commit_id');
            $t->unsignedInteger('after_user_id')->default(0);
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_follow_updates');
        $schema->dropIfExists('ext_wiki_follows');
        $schema->table('ext_wiki_collections', static fn (Blueprint $t) => $t->dropColumn('episode'));
        $schema->table('ext_wiki_votes', static fn (Blueprint $t) => $t->dropIndex('ext_votes_owner'));
    },
];

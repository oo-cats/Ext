<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static fn (Blueprint $t) => $t->unsignedInteger('ext_moved_through')->default(0));
        $schema->table('ext_bounties', static fn (Blueprint $t) => $t->index('winner_post_id', 'ext_winning_post'));
        $schema->table('ext_post_drafts', static fn (Blueprint $t) => $t->index('post_id', 'ext_draft_target_post'));
        $schema->table('ext_report_cases', static fn (Blueprint $t) => $t->index('post_id', 'ext_report_target_post'));
        $schema->create('ext_post_moves', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->char('request_id', 32)->unique();
            $t->unsignedInteger('actor_id');
            $t->unsignedInteger('root_id');
            $t->unsignedInteger('source_id');
            $t->unsignedInteger('target_id');
            $t->unsignedInteger('first_number');
            $t->unsignedInteger('quantity');
            $t->string('reason', 300);
            $t->dateTime('created_at');
        });
        $schema->create('ext_post_redirects', static function (Blueprint $t): void {
            $t->unsignedInteger('discussion_id');
            $t->unsignedInteger('number');
            $t->unsignedInteger('post_id');
            $t->unsignedBigInteger('move_id');
            $t->primary(['discussion_id', 'number']);
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $t->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
            $t->foreign('move_id')->references('id')->on('ext_post_moves');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_post_redirects');
        $schema->dropIfExists('ext_post_moves');
        $schema->table('ext_bounties', static fn (Blueprint $t) => $t->dropIndex('ext_winning_post'));
        $schema->getConnection()->table('posts')->where('type', 'extMoved')->delete();
        $schema->table('ext_report_cases', static fn (Blueprint $t) => $t->dropIndex('ext_report_target_post'));
        $schema->table('ext_post_drafts', static fn (Blueprint $t) => $t->dropIndex('ext_draft_target_post'));
        $schema->table('discussions', static fn (Blueprint $t) => $t->dropColumn('ext_moved_through'));
    },
];

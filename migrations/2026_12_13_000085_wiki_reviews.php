<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_member_notices', static fn (Blueprint $t) =>
            $t->index(['kind', 'notice_key'], 'ext_member_notice_subject'));
        $schema->table('ext_wiki_proposals', static function (Blueprint $t): void {
            $t->string('summary', 160)->nullable();
            $t->string('document_type', 16)->default('wiki');
            $t->unsignedInteger('assigned_reviewer_id')->nullable();
            $t->string('review_state', 20)->default('pending');
            $t->unsignedBigInteger('review_event_id')->default(0);
            $t->unsignedBigInteger('last_activity_id')->default(0);
            $t->unsignedBigInteger('candidate_event_id')->default(0);
            $t->index(['discussion_id', 'status', 'last_activity_id'], 'wiki_pr_source');
            $t->index(['author_id', 'status', 'last_activity_id'], 'wiki_pr_author');
            $t->index(['assigned_reviewer_id', 'status', 'last_activity_id'], 'wiki_pr_reviewer');
            $t->index(['status', 'last_activity_id'], 'wiki_pr_recent');
        });
        $schema->table('ext_wiki_proposal_events', static function (Blueprint $t): void {
            $t->string('paragraph_id', 18)->nullable();
            $t->unsignedBigInteger('reply_to')->nullable();
            $t->unsignedInteger('assignee_id')->nullable();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_member_notices', static fn (Blueprint $t) => $t->dropIndex('ext_member_notice_subject'));
        $schema->table('ext_wiki_proposal_events', static fn (Blueprint $t) =>
            $t->dropColumn(['paragraph_id', 'reply_to', 'assignee_id']));
        $schema->table('ext_wiki_proposals', static function (Blueprint $t): void {
            foreach (['source', 'author', 'reviewer', 'recent'] as $name) $t->dropIndex('wiki_pr_'.$name);
            $t->dropColumn(['summary', 'document_type', 'assigned_reviewer_id','review_state',
                'review_event_id', 'last_activity_id', 'candidate_event_id']);
        });
    },
];

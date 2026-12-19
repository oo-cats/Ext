<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_wiki_catalogues', static fn (Blueprint $t) => $t->boolean('monthly')->default(false));
        $schema->table('ext_wiki_publication_plans', static fn (Blueprint $t) => $t->char('period_key', 7)->nullable());
        $schema->create('ext_wiki_issues', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('catalogue_id');
            $t->char('period_key', 7);
            $t->unsignedBigInteger('revision_id');
            $t->unsignedInteger('publisher_id')->nullable();
            $t->unsignedInteger('version')->default(0);
            $t->unsignedInteger('last_number')->default(0);
            $t->string('state', 16)->default('editing');
            $t->string('error', 80)->nullable();
            $t->text('schedule');
            $t->mediumText('template');
            $t->mediumText('draft')->nullable();
            $t->mediumText('frozen')->nullable();
            $t->dateTime('starts_at');
            $t->dateTime('cutoff_at');
            $t->dateTime('release_at');
            $t->dateTime('locked_at')->nullable();
            $t->dateTime('available_at')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->boolean('automatic')->default(false);
            $t->boolean('guest')->nullable();
            $t->char('lease', 32)->nullable();
            $t->char('proof_id', 32)->nullable();
            $t->char('current_id', 32)->nullable();
            $t->char('approval', 64)->nullable();
            $t->unsignedInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('note', 500)->default('');
            $t->unsignedInteger('notify_after')->nullable();
            $t->unique(['catalogue_id','period_key']);
            $t->index(['available_at','id']);
            $t->index('notify_after');
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
        });
        $schema->table('ext_wiki_editions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('issue_id')->nullable();
            $t->unsignedInteger('issue_number')->nullable();
            $t->dateTime('withdrawn_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->text('design')->nullable();
            $t->unique(['issue_id', 'issue_number']);
            $t->foreign('issue_id')->references('id')->on('ext_wiki_issues');
        });
        $schema->table('ext_wiki_assignments', static function (Blueprint $t): void {
            $t->char('period_key',7)->default('');
            $t->dropUnique('ext_wiki_assignment_unique');
            $t->unique(['catalogue_id','period_key','chapter_id','user_id','title'], 'ext_issue_assignment');
        });
        $schema->create('ext_wiki_subscriptions', static function (Blueprint $t): void {
            $t->unsignedBigInteger('catalogue_id');
            $t->unsignedInteger('user_id');
            $t->dateTime('created_at');
            $t->primary(['catalogue_id','user_id']);
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        if ($schema->getConnection()->table('ext_wiki_catalogues')->where('monthly', true)->exists()) {
            throw new RuntimeException('Cannot remove the issue schema while a periodical exists.');
        }
        $schema->dropIfExists('ext_wiki_subscriptions');
        $schema->table('ext_wiki_assignments', static function (Blueprint $t): void {
            $t->dropUnique('ext_issue_assignment');
            $t->dropColumn('period_key');
            $t->unique(['catalogue_id','chapter_id','user_id','title'], 'ext_wiki_assignment_unique');
        });
        $schema->table('ext_wiki_editions', static function (Blueprint $t): void {
            $t->dropForeign(['issue_id']);
            $t->dropUnique(['issue_id','issue_number']);
            $t->dropColumn(['issue_id','issue_number','withdrawn_at','note','design']);
        });
        $schema->dropIfExists('ext_wiki_issues');
        $schema->table('ext_wiki_publication_plans', static fn (Blueprint $t) => $t->dropColumn('period_key'));
        $schema->table('ext_wiki_catalogues', static fn (Blueprint $t) => $t->dropColumn('monthly'));
    },
];

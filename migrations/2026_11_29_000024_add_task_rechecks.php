<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_lua_wiki_contributions', static fn (Blueprint $t) => $t->index(
            ['discussion_id', 'user_id', 'id'], 'ext_wiki_contribution_anchor'));
        $schema->table('ext_task_participations', static fn (Blueprint $t) => $t->json('source_anchors')->nullable());
        $schema->table('ext_task_revisions', static fn (Blueprint $t) => $t->json('policy_snapshot')->nullable());
        $schema->table('ext_task_definitions', static function (Blueprint $t): void {
            $t->string('display_group', 80)->default('general');
            $t->unsignedInteger('display_position')->default(0);
            $t->index(['mode', 'display_group', 'display_position', 'id'], 'ext_task_display');
        });
        $schema->table('ext_achievement_awards', static fn (Blueprint $t) => $t->json('evidence')->nullable());
        $schema->create('ext_task_graph_control', static fn (Blueprint $t) => $t->unsignedTinyInteger('id')->primary());
        $schema->getConnection()->table('ext_task_graph_control')->insert(['id' => 1]);
        $schema->create('ext_task_dependencies', static function (Blueprint $t): void {
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('definition_revision');
            $t->string('source_kind', 12);
            $t->unsignedBigInteger('source_id');
            $t->primary(['definition_id', 'definition_revision', 'source_kind', 'source_id'], 'ext_task_dependency');
            $t->index(['source_kind', 'source_id'], 'ext_task_dependency_source');
        });
        $schema->create('ext_task_rechecks', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('user_id');
            $t->string('period_key', 32);
            $t->unsignedInteger('definition_revision');
            $t->unsignedBigInteger('generation')->default(1);
            $t->string('state', 12);
            $t->dateTime('due_at');
            $t->char('lease_token', 32)->nullable();
            $t->dateTime('lease_until')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 80)->nullable();
            $t->unique(['definition_id', 'user_id', 'period_key'], 'ext_task_recheck_target');
            $t->index(['state', 'due_at', 'id'], 'ext_task_recheck_due');
            $t->index(['state', 'lease_until', 'id'], 'ext_task_recheck_lease');
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_task_rechecks', 'ext_task_dependencies', 'ext_task_graph_control'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->table('ext_achievement_awards', static fn (Blueprint $t) => $t->dropColumn('evidence'));
        $schema->table('ext_task_revisions', static fn (Blueprint $t) => $t->dropColumn('policy_snapshot'));
        $schema->table('ext_task_participations', static fn (Blueprint $t) => $t->dropColumn('source_anchors'));
        $schema->table('ext_lua_wiki_contributions', static fn (Blueprint $t) => $t->dropIndex('ext_wiki_contribution_anchor'));
        $schema->table('ext_task_definitions', static function (Blueprint $t): void {
            $t->dropIndex('ext_task_display');
            $t->dropColumn(['display_group', 'display_position']);
        });
    },
];

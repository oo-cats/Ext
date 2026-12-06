<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\TaskPeriod;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('ext_task_revisions', 'effective_period_key')) {
            $schema->table('ext_task_revisions', static function (Blueprint $table): void {
                $table->string('effective_period_key', 32)->nullable();
                $table->dateTime('effective_at')->nullable();
                $table->index(['definition_id', 'effective_period_key', 'revision'], 'ext_task_period_revisions');
            });
        }
        if (!$schema->hasTable('ext_task_participations')) {
            $schema->create('ext_task_participations', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->unsignedBigInteger('task_id');
                $table->string('period_key', 32);
                $table->unsignedInteger('definition_revision');
                $table->dateTime('accepted_at', 6);
                $table->unique(['user_id', 'task_id', 'period_key'], 'ext_task_participation_cycle');
            });
        }
        if (!$schema->hasTable('ext_task_completions')) {
            $schema->create('ext_task_completions', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->unsignedBigInteger('task_id');
                $table->string('period_key', 32);
                $table->unsignedInteger('definition_revision');
                $table->dateTime('period_started_at')->nullable();
                $table->json('fact_window');
                $table->dateTime('confirmed_at');
                $table->string('source', 16);
                $table->json('evidence');
                $table->unique(['user_id', 'task_id', 'period_key'], 'ext_task_completion_cycle');
                $table->index(['user_id', 'task_id', 'period_started_at'], 'ext_task_completion_history');
            });
        }

        $db = $schema->getConnection();
        $db->table('ext_task_claims as claims')->join('ext_task_revisions as revisions', static function ($join): void {
            $join->on('revisions.definition_id', '=', 'claims.task_id')->on('revisions.revision', '=', 'claims.definition_revision');
        })->whereNull('revisions.effective_period_key')->select('claims.*', 'revisions.definition')
            ->chunkById(250, static function ($claims) use ($db): void {
                $rows = [];
                foreach ($claims as $claim) {
                    [, $window, $start] = TaskPeriod::byKey(Input::decode($claim->definition), $claim->period_key, Input::iso($claim->claimed_at));
                    $rows[] = [
                        'user_id' => $claim->user_id, 'task_id' => $claim->task_id, 'period_key' => $claim->period_key,
                        'definition_revision' => $claim->definition_revision,
                        'period_started_at' => $start === null ? null : gmdate('Y-m-d H:i:s', $start->getTimestamp()),
                        'fact_window' => Input::json($window), 'confirmed_at' => $claim->claimed_at,
                        'source' => 'legacy_claim', 'evidence' => Input::json(['claimId' => (string) $claim->id]),
                    ];
                }
                if ($rows !== []) {
                    $db->table('ext_task_completions')->insertOrIgnore($rows);
                }
            }, 'claims.id', 'id');
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_task_completions');
        $schema->dropIfExists('ext_task_participations');
        $schema->table('ext_task_revisions', static function (Blueprint $table): void {
            $table->dropIndex('ext_task_period_revisions');
            $table->dropColumn(['effective_period_key', 'effective_at']);
        });
    },
];

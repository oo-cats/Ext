<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\PostRechecks;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_invitations', static fn (Blueprint $t) => $t->dateTime('activated_at')->nullable());
        $schema->table('ext_achievement_scans', static function (Blueprint $t): void {
            $t->string('scan_period', 32)->nullable();
            $t->dateTime('next_due_at')->nullable();
        });
        $schema->create('ext_task_event_evidence', static function (Blueprint $t): void {
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('definition_revision');
            $t->unsignedInteger('user_id');
            $t->string('period_key', 32);
            $t->dateTime('observed_at');
            $t->json('evidence');
            $t->primary(['definition_id', 'user_id', 'period_key', 'definition_revision'], 'ext_task_event_identity');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('definition_id')->references('id')->on('ext_task_definitions')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_body_contributions', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('commit_id')->unique();
            $t->unsignedInteger('discussion_id');
            $t->unsignedInteger('user_id');
            $t->dateTime('occurred_at');
            $t->index(['discussion_id', 'user_id', 'id'], 'ext_wiki_body_author');
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        $db = $schema->getConnection();
        $db->table('ext_task_definitions')->whereNotNull('published_revision')->select('id', 'published_revision', 'mode', 'enabled')
            ->chunkById(50, static function ($definitions) use ($db): void {
                $defs = $definitions->keyBy('id');
                $rows = $db->table('ext_task_revisions')->whereIn('definition_id', $defs->keys())
                    ->select('definition_id', 'revision', 'definition')->orderBy('definition_id')->orderBy('revision')->get();
                $index = [];
                foreach ($rows as $row) {
                    $def = $defs[$row->definition_id];
                    $current = (int) $def->published_revision === (int) $row->revision;
                    $snapshot = Input::decode($row->definition);
                    if (!isset($snapshot['participation']) && !($current && ($snapshot['autoEvaluate'] ?? false))) {
                        continue;
                    }
                    foreach (PostRechecks::sources($snapshot['condition']) as $source) {
                        $index[] = ['definition_id' => $def->id, 'definition_revision' => $row->revision,
                            'source_kind' => PostRechecks::SOURCE, 'source_id' => $source];
                    }
                    if ($current && $def->enabled) {
                        $db->table('ext_achievement_scans')->updateOrInsert(['achievement_id' => $def->id], [
                            'definition_revision' => $row->revision, 'after_user_id' => 0, 'due_at' => gmdate('Y-m-d H:i:s'),
                        ]);
                    }
                }
                foreach (array_chunk($index, 250) as $chunk) {
                    $db->table('ext_task_dependencies')->insertOrIgnore($chunk);
                }
            });
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->table('ext_task_dependencies')->where('source_kind', 'wiki_body')->delete();
        $db->table('ext_task_dependencies')->where('source_kind', PostRechecks::SOURCE)
            ->whereIn('source_id', [PostRechecks::RATING, PostRechecks::INVITE_CONFIRMED, PostRechecks::SENT_TIP, PostRechecks::REGISTERED])->delete();
        $db->table('ext_achievement_scans')->whereIn('achievement_id', $db->table('ext_task_definitions')->where('mode', 'claim')->select('id'))->delete();
        $schema->dropIfExists('ext_wiki_body_contributions');
        $schema->dropIfExists('ext_task_event_evidence');
        $schema->table('ext_achievement_scans', static fn (Blueprint $t) => $t->dropColumn(['scan_period', 'next_due_at']));
        $schema->table('ext_invitations', static fn (Blueprint $t) => $t->dropColumn('activated_at'));
    },
];

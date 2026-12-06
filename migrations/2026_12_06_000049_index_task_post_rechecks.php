<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\PostRechecks;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->table('ext_task_definitions')->where('mode', 'claim')->whereNotNull('published_revision')->select('id')
            ->chunkById(100, static function ($tasks) use ($db): void {
                $revisions = $db->table('ext_task_revisions')->whereIn('definition_id', $tasks->pluck('id'))
                    ->orderBy('definition_id')->orderBy('revision')->get(['definition_id', 'revision', 'definition']);
                $rows = [];
                foreach ($revisions as $revision) {
                    $definition = Input::decode($revision->definition);
                    if (!isset($definition['participation'])) {
                        continue;
                    }
                    foreach (PostRechecks::sources($definition['condition']) as $source) {
                        $rows[] = ['definition_id' => $revision->definition_id, 'definition_revision' => $revision->revision,
                            'source_kind' => PostRechecks::SOURCE, 'source_id' => $source];
                    }
                }
                foreach (array_chunk($rows, 250) as $batch) {
                    $db->table('ext_task_dependencies')->insertOrIgnore($batch);
                }
            });
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('ext_task_dependencies')->where('source_kind', PostRechecks::SOURCE)->delete();
    },
];

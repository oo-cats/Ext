<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Profile\ProfileHistory;
use Local\Ext\Style\Design;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $history = new RevisionHistory($db);

        // Use the same subject lock as publication. A failed run resumes at the next unregistered subject.
        $subjects = static function (string $table, string $key, string|Closure $kind, Closure $write)
            use ($db, $history): void {
            foreach ($db->table($table)->select($key)->lazyById(100, $key) as $item) {
                $subject = (string) $item->$key;
                $db->transaction(static function () use ($db, $history, $table, $key, $kind, $write, $subject): void {
                    $row = $db->table($table)->where($key, $subject)->lockForUpdate()->first();
                    if ($row === null) {
                        return;
                    }
                    $name = is_string($kind) ? $kind : $kind($row);
                    if ($history->head($name, $subject) !== null) {
                        return;
                    }
                    $emit = static fn (array $snapshot, mixed $actor, ?string $at = null): int =>
                        $history->publish($name, $subject, $snapshot, $actor === null ? null : (int) $actor, $at);
                    $write($row, $emit);
                }, 3);
            }
        };

        $subjects('ext_task_definitions', 'id',
            static fn ($row) => $row->mode === 'award' ? 'achievement.definition' : 'task.definition',
            static function ($row, $emit) use ($db): void {
                $versions = $db->table('ext_task_revisions')->where('definition_id', $row->id)
                    ->select('revision', 'publisher_id', 'published_at')->lazyById(100, 'revision');
                foreach ($versions as $version) {
                    $emit(['revision' => (int) $version->revision], $version->publisher_id, $version->published_at);
                }
            });
        $subjects('ext_styles', 'id', 'style', static function ($row, $emit) use ($db): void {
            $versions = $db->table('ext_style_versions')->where('style_id', $row->id)
                ->select('id', 'revision')->lazyById(100);
            foreach ($versions as $version) {
                $snapshot = ['versionId' => (string) $version->id];
                // Older versions stored the compiled presentation. Editable source exists only for the matching draft.
                if ((int) $version->revision === (int) $row->revision) {
                    $snapshot['design'] = Design::openDraft(Input::decode($row->draft));
                }
                $emit($snapshot, $row->author_id);
            }
        });
        $subjects('ext_lua_scripts', 'key', 'lua.script', static function ($row, $emit) use ($db): void {
            $versions = $db->table('ext_lua_versions')->where('script', $row->key)
                ->select('version', 'publisher_id', 'published_at')->lazyById(100, 'version');
            foreach ($versions as $version) {
                $emit(['version' => (int) $version->version], $version->publisher_id, $version->published_at);
            }
        });
        $subjects('ext_showcase_templates', 'id', 'showcase.template', static function ($row, $emit) use ($db): void {
            $last = null;
            $releases = $db->table('ext_showcase_template_releases')->where('template_id', $row->id)
                ->select('id', 'published_by', 'published_at')->lazyById(100);
            foreach ($releases as $release) {
                $last = (string) $release->id;
                $emit(['releaseId' => $last], $release->published_by, $release->published_at);
            }
            $active = $row->active_release_id === null ? null : (string) $row->active_release_id;
            if ($active !== $last) {
                $emit(['releaseId' => $active], $row->activated_by, $row->activated_at);
            }
        });

        $profiles = new ProfileHistory($db, $history, new References($db, Container::getInstance()));
        $subjects('ext_profiles', 'user_id', 'profile', static function ($row) use ($profiles): void {
            if ($row->published_revision !== null && $row->publication !== null) {
                $profiles->record((int) $row->user_id, (int) $row->published_revision, Input::decode($row->publication));
            }
        });
        $subjects('ext_canvas_layers', 'id', 'canvas.layer', static function ($row, $emit) use ($db): void {
            $versions = $db->table('ext_canvas_layer_revisions')->where('layer_id', $row->id)
                ->select('revision', 'actor_id', 'created_at')->lazyById(100, 'revision');
            foreach ($versions as $version) {
                $emit(['revision' => (int) $version->revision], $version->actor_id, $version->created_at);
            }
        });
        $subjects('ext_canvas_boards', 'id', 'canvas.board', static function ($row, $emit) use ($db): void {
            $versions = $db->table('ext_canvas_board_revisions')->where('board_id', $row->id)
                ->where('operation', '<>', 'archive_remove')->select('revision', 'actor_id', 'created_at')->lazyById(100, 'revision');
            foreach ($versions as $version) {
                $emit(['revision' => (int) $version->revision], $version->actor_id, $version->created_at);
            }
        });
        $subjects('ext_canvas_periods', 'id', 'canvas.archive', static function ($row, $emit) use ($db): void {
            if ($row->sealed_revision === null) {
                return;
            }
            $board = (string) $row->board_id;
            $emit(['boardId' => $board, 'revision' => (int) $row->sealed_revision], $row->closed_by, $row->closed_at);
            $changes = $db->table('ext_canvas_board_revisions')->where('period_id', $row->id)->where('operation', 'archive_remove')
                ->select('revision', 'actor_id', 'created_at')->lazyById(100, 'revision');
            foreach ($changes as $change) {
                $emit(['boardId' => $board, 'revision' => (int) $change->revision], $change->actor_id, $change->created_at);
            }
        });
    },
    // Publication history belongs to its object. The preceding schema migration handles its lifetime.
    'down' => static function (Builder $schema): void {},
];

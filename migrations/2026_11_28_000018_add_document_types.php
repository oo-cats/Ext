<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('discussions', 'ext_document_type')) {
            $schema->table('discussions', static function (Blueprint $table): void {
                $table->string('ext_document_type', 96)->nullable();
                $table->unsignedInteger('ext_document_version')->nullable();
                $table->index(['ext_document_type', 'title', 'id'], 'ext_document_title');
            });
        }
        if (!$schema->hasTable('ext_document_rules')) {
            $schema->create('ext_document_rules', static function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedInteger('revision');
                $table->json('rules');
            });
        }
        if (!$schema->hasTable('ext_wiki_terms')) {
            $schema->create('ext_wiki_terms', static function (Blueprint $table): void {
                $table->string('term', 255)->charset('utf8mb4')->collation('utf8mb4_0900_bin');
                $table->unsignedInteger('discussion_id');
                $table->primary(['term', 'discussion_id']);
                $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            });
        }
        if (!$schema->hasIndex('ext_music_tracks', 'ext_music_track_title')) {
            $schema->table('ext_music_tracks', static function (Blueprint $table): void {
                $table->index(['title', 'id'], 'ext_music_track_title');
                $table->index(['artist', 'id'], 'ext_music_track_artist');
            });
        }

        $db = $schema->getConnection();
        if (!$db->table('ext_document_rules')->where('id', 1)->exists()) {
            $defaults = ['wiki-anime' => 'wiki.anime', 'wiki-game' => 'wiki.game', 'wiki-character' => 'wiki.character',
                'music-playlist' => 'music.playlist', 'music-track' => 'music.track'];
            $tags = $schema->hasTable('tags') ? $db->table('tags')->whereIn('slug', array_keys($defaults))->pluck('id', 'slug') : [];
            $disabled = $db->table('ext_wiki_type_settings')->where('enabled', false)->pluck('type_key')->all();
            $rules = [];
            foreach ($tags as $slug => $id) {
                $key = $defaults[$slug];
                $rules[] = ['tagIds' => [(string) $id], 'typeKey' => $key,
                    'enabled' => !str_starts_with($key, 'wiki.') || !in_array(substr($key, 5), $disabled, true)];
            }
            $db->table('ext_document_rules')->insert(['id' => 1, 'revision' => 1, 'rules' => Input::json($rules)]);
        }

        $db->table('discussions')->whereNotNull('ext_wiki_type')->chunkById(100, static function ($rows) use ($db): void {
            foreach ($rows as $row) {
                $db->transaction(static function () use ($db, $row): void {
                    $db->table('discussions')->where('id', $row->id)->whereNull('ext_document_type')->update([
                        'ext_document_type' => 'wiki.'.$row->ext_wiki_type, 'ext_document_version' => $row->ext_wiki_type_version ?? 1,
                    ]);
                    $aliases = Input::decode($row->ext_wiki_fields)['aliases'] ?? [];
                    $names = array_unique(array_map(static fn (string $name): string => mb_strtolower(trim($name), 'UTF-8'),
                        [$row->title, ...$aliases]));
                    $db->table('ext_wiki_terms')->insertOrIgnore(array_map(static fn (string $name): array => [
                        'term' => $name, 'discussion_id' => $row->id,
                    ], array_values($names)));
                });
            }
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_terms');
        $schema->dropIfExists('ext_document_rules');
        $schema->table('ext_music_tracks', static function (Blueprint $table): void {
            $table->dropIndex('ext_music_track_title');
            $table->dropIndex('ext_music_track_artist');
        });
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->dropIndex('ext_document_title');
            $table->dropColumn(['ext_document_type', 'ext_document_version']);
        });
    },
];

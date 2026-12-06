<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Wiki\IndexReferences;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        if ($schema->hasColumn('discussions', 'ext_theme_id')) {
            foreach ($schema->getForeignKeys('discussions') as $foreign) {
                if ($foreign['columns'] === ['ext_theme_id']) {
                    $schema->table('discussions', static fn (Blueprint $table) => $table->dropForeign($foreign['name']));
                }
            }
            if ($schema->hasIndex('discussions', ['ext_theme_id', 'id'])) {
                $schema->table('discussions', static fn (Blueprint $table) => $table->dropIndex(['ext_theme_id', 'id']));
            }
            $schema->table('discussions', static function (Blueprint $table): void {
                $table->dropColumn('ext_theme_id');
            });
        }
        if (!$schema->hasIndex('ext_wiki_links', 'ext_wiki_links_incoming')) {
            $schema->table('ext_wiki_links', static function (Blueprint $table): void {
                $table->index(['target_id', 'kind', 'source_post_id'], 'ext_wiki_links_incoming');
            });
        }
        if ($schema->hasIndex('ext_wiki_links', ['target_id', 'source_post_id'])) {
            $schema->table('ext_wiki_links', static function (Blueprint $table): void {
                $table->dropIndex(['target_id', 'source_post_id']);
            });
        }
        $db->table('ext_post_drafts')->where('scene', 'discussion')->whereJsonContainsKey('payload->themeId')
            ->update(['payload' => $db->raw("JSON_REMOVE(payload, '$.themeId')")]);

        $citations = $db->table('ext_wiki_links')->where('kind', 'citation')->select('source_post_id');
        $index = new IndexReferences($db);
        $db->table('posts')->select('id')->where(static function (Query $posts) use ($citations): void {
            $posts->where('content', 'like', '%<EXTWIKILINK%')
                ->orWhere('content', 'like', '%<EXTWIKICARD%')->orWhereIn('id', $citations);
        })->chunkById(200, static function ($posts) use ($index): void {
            foreach ($posts as $post) {
                $index->reconcile((int) $post->id);
            }
        });
    },
    'down' => static function (Builder $schema): void {
        // The retired subject field and its data are removed by this migration.
    },
];

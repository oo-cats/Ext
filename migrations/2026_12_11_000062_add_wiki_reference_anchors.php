<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Wiki\IndexReferences;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('ext_wiki_links', 'anchors')) {
            $schema->table('ext_wiki_links', static fn (Blueprint $table) => $table->text('anchors')->nullable());
        }
        $db = $schema->getConnection();
        $citations = $db->table('ext_wiki_links')->where('kind', 'citation')->select('source_post_id');
        $index = new IndexReferences($db, resolve(\Flarum\Foundation\Config::class));
        $db->table('posts')->select('id')->where(static function (Query $posts) use ($citations): void {
            $posts->where('content', 'like', '%<EXTWIKILINK%')
                ->orWhere('content', 'like', '%<EXTWIKICARD%')->orWhere('content', 'like', '%<URL%/d/%')->orWhereIn('id', $citations);
        })->chunkById(200, static function ($posts) use ($index): void {
            foreach ($posts as $post) {
                $index->reconcile((int) $post->id);
            }
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_wiki_links', static fn (Blueprint $table) => $table->dropColumn('anchors'));
    },
];

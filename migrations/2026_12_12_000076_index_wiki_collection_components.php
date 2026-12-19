<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Wiki\Collection;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('discussions', 'ext_wiki_collection_mode')) {
            $schema->table('discussions', static function (Blueprint $table): void {
                $table->string('ext_wiki_collection_mode', 8)->nullable()->index();
            });
        }
        $db = $schema->getConnection();
        $db->table('discussions')->join('posts', 'posts.id', '=', 'discussions.first_post_id')
            ->where('discussions.ext_document_type', 'wiki')
            ->select('discussions.id', 'discussions.ext_wiki_head_commit_id', 'posts.content')
            ->chunkById(100, static function ($rows) use ($db): void {
                foreach ($rows as $row) {
                    $mode = Collection::modeIn($row->content);
                    if ($mode !== null) {
                        $db->table('discussions')->where('id', $row->id)
                            ->where('ext_wiki_head_commit_id', $row->ext_wiki_head_commit_id)
                            ->update(['ext_wiki_collection_mode' => $mode]);
                    }
                }
            }, 'discussions.id', 'id');
    },
    'down' => static function (Builder $schema): void {
        $schema->table('discussions', static fn (Blueprint $table) => $table->dropColumn('ext_wiki_collection_mode'));
    },
];

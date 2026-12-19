<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Posts\Documents\DocumentLinks;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_reference_uses', static function (Blueprint $table): void {
            $table->unsignedInteger('source_post_id');
            $table->char('code', 6)->charset('utf8mb4')->collation('utf8mb4_0900_bin');
            $table->primary(['source_post_id', 'code']);
            $table->index(['code', 'source_post_id']);
            $table->foreign('source_post_id')->references('id')->on('posts')->cascadeOnDelete();
        });
        $db = $schema->getConnection();
        $db->table('posts')->where('content', 'like', '%<EXTWIKIREF %')->select(['id', 'content'])
            ->chunkById(100, static function ($posts) use ($db): void {
                $rows = [];
                foreach ($posts as $post) {
                    foreach (DocumentLinks::references($post->content)['codes'] as $code) {
                        $rows[] = ['source_post_id' => $post->id, 'code' => $code];
                    }
                }
                foreach (array_chunk($rows, 500) as $batch) $db->table('ext_wiki_reference_uses')->insert($batch);
            });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_reference_uses'),
];

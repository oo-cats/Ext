<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\WikiRevisionIndex;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasTable('ext_wiki_revision_headers')) {
            $schema->create('ext_wiki_revision_headers', static function (Blueprint $table): void {
                $table->unsignedBigInteger('commit_id')->primary();
                $table->string('title', 200);
                $table->foreign('commit_id')->references('id')->on('ext_revision_commits')->cascadeOnDelete();
            });
        }
        if (!$schema->hasTable('ext_wiki_revision_tags')) {
            $schema->create('ext_wiki_revision_tags', static function (Blueprint $table): void {
                $table->unsignedBigInteger('commit_id');
                $table->unsignedInteger('tag_id');
                $table->primary(['commit_id', 'tag_id']);
                $table->foreign('commit_id')->references('commit_id')->on('ext_wiki_revision_headers')->cascadeOnDelete();
            });
        }
        $db = $schema->getConnection();
        $index = new WikiRevisionIndex($db);
        $db->table('ext_revision_commits as c')->join('ext_revision_blobs as b', 'b.digest', '=', 'c.digest')
            ->where('c.kind', 'wiki')->whereNotExists(static fn ($q) => $q->from('ext_wiki_revision_headers as h')
                ->selectRaw('1')->whereColumn('h.commit_id', 'c.id'))->select('c.id', 'b.content')
            ->chunkById(100, static function ($rows) use ($db, $index): void {
                $db->transaction(static function () use ($rows, $index): void {
                    foreach ($rows as $row) $index->record((int) $row->id, Input::decode($row->content));
                });
            }, 'c.id', 'id');
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('ext_attachment_refs')->where('scope', 'post-template-history')->delete();
        $schema->dropIfExists('ext_wiki_revision_tags');
        $schema->dropIfExists('ext_wiki_revision_headers');
    },
];

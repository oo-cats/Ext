<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\Export\ReaderIndex;

return [
    'up' => static function (Builder $schema): void {
        $fields = static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->char('edition_id', 32);
            $t->unsignedInteger('entry_id');
            $t->string('target', 128)->charset('utf8mb4')->collation('utf8mb4_0900_bin');
            $t->foreign('edition_id')->references('id')->on('ext_wiki_editions')->cascadeOnDelete();
        };
        $schema->create('ext_wiki_read_blocks', static function (Blueprint $t) use ($fields): void {
            $fields($t);
            $t->mediumText('body');
            $t->index(['edition_id', 'id']);
            $t->index(['edition_id', 'entry_id', 'target'], 'ext_read_position');
        });
        $schema->create('ext_wiki_read_links', static function (Blueprint $t) use ($fields): void {
            $fields($t);
            $t->unsignedInteger('ordinal');
            $t->unsignedInteger('target_entry');
            $t->string('context', 160);
            $t->index(['edition_id', 'target_entry', 'id'], 'ext_read_entry');
            $t->index(['edition_id', 'target', 'id'], 'ext_read_link');
        });
        $schema->create('ext_wiki_corrections', static function (Blueprint $t) use ($fields): void {
            $fields($t);
            $t->unsignedInteger('author_id')->nullable();
            $t->foreign('author_id')->references('id')->on('users')->nullOnDelete();
            $t->text('message');
            $t->string('context', 180);
            $t->string('status', 16)->default('received');
            $t->unsignedInteger('revision')->default(1);
            $t->char('resolved_in', 32)->nullable();
            $t->unsignedBigInteger('proposal_id')->nullable();
            $t->foreign('proposal_id')->references('id')->on('ext_wiki_proposals')->nullOnDelete();
            $t->string('reply', 500)->default('');
            $t->dateTime('created_at');
            $t->index(['edition_id', 'id']);
            $t->index(['edition_id', 'author_id', 'id'], 'ext_read_correction_author');
        });

        // Build disposable search data for already published snapshots without rewriting them.
        $db = $schema->getConnection();
        $db->table('ext_wiki_editions')->select(['id','outline'])->chunkById(10, static function ($editions) use ($db): void {
            foreach ($editions as $edition) {
                $pages = $db->table('ext_wiki_edition_pages')->where('edition_id', $edition->id)
                    ->get(['edition_id', 'discussion_id', 'html'])->map(static fn ($row) => (array) $row)->all();
                ReaderIndex::store($db, $pages, Input::decode($edition->outline));
            }
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_corrections');
        $schema->dropIfExists('ext_wiki_read_links');
        $schema->dropIfExists('ext_wiki_read_blocks');
    },
];

<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Wiki\SearchTerms;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiRevisions;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('discussions', 'ext_wiki_history_key')) {
            $schema->table('discussions', static function (Blueprint $table): void {
                $table->string('ext_wiki_history_key', 64)->nullable();
                $table->unsignedBigInteger('ext_wiki_head_commit_id')->nullable();
            });
        }
        if (!$schema->hasTable('ext_wiki_proposals')) {
            $schema->create('ext_wiki_proposals', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('discussion_id')->nullable();
                $table->string('subject', 64);
                $table->unsignedInteger('author_id');
                $table->string('status', 12)->default('open');
                $table->unsignedBigInteger('base_id')->nullable();
                $table->unsignedBigInteger('candidate_id');
                $table->string('title', 200);
                $table->text('candidate_tag_ids');
                $table->unsignedInteger('reviewer_id')->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
                $table->dateTime('reviewed_at')->nullable();
                $table->index(['author_id', 'id']);
                $table->index(['discussion_id', 'id']);
                $table->foreign('discussion_id')->references('id')->on('discussions')->onDelete('cascade');
            });
        }
        $db = $schema->getConnection();
        $wiki = new WikiRevisions(new RevisionHistory($db), new SearchTerms($db), new \Local\Ext\Wiki\WikiRevisionIndex($db));
        $db->table('discussions')->where('ext_document_type', 'wiki')->whereNotNull('first_post_id')
            ->whereNull('ext_wiki_head_commit_id')->select('id')->chunkById(100, static function ($rows) use ($wiki, $db): void {
                foreach ($rows as $row) {
                    $db->transaction(static function () use ($row, $wiki): void {
                        $entry = WikiPost::discussions()->with('firstPost')->whereKey($row->id)->lockForUpdate()->first();
                        if ($entry?->firstPost !== null && $entry->ext_wiki_head_commit_id === null) {
                            $wiki->baseline($entry, index: false);
                        }
                    }, 3);
                }
            });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_proposals');
        $schema->table('discussions', static fn (Blueprint $table) => $table->dropColumn(['ext_wiki_history_key', 'ext_wiki_head_commit_id']));
    },
];

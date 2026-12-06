<?php

declare(strict_types=1);

use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Wiki\KeywordTags;
use Local\Ext\Wiki\Metadata;
use Local\Ext\Wiki\SearchTerms;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasColumn('ext_wiki_terms', 'kind')) {
            $schema->table('ext_wiki_terms', static fn (Blueprint $table) => $table->enum('kind', ['name', 'tag'])->default('name'));
        }
        if (!$schema->hasColumn('ext_wiki_terms', 'label')) {
            $schema->table('ext_wiki_terms', static fn (Blueprint $table) => $table->string('label', 80)->nullable());
        }
        if (!$schema->hasIndex('ext_wiki_terms', 'ext_wiki_terms_discussion_kind')) {
            $schema->table('ext_wiki_terms', static fn (Blueprint $table) => $table->index(['discussion_id', 'kind'], 'ext_wiki_terms_discussion_kind'));
        }
        $db = $schema->getConnection();
        $table = $db->getQueryGrammar()->wrapTable('ext_wiki_terms');
        if (!$schema->hasIndex('ext_wiki_terms', ['kind', 'term', 'discussion_id'], 'primary')) {
            $db->statement("ALTER TABLE $table DROP PRIMARY KEY, ADD PRIMARY KEY (kind, term, discussion_id)");
        }

        $terms = new SearchTerms($db);
        $db->table('discussions')->select('id')->where('ext_document_type', 'wiki')->chunkById(100, static function ($rows) use ($db, $terms): void {
            foreach ($rows as $row) {
                $db->transaction(static function () use ($db, $terms, $row): void {
                    $entry = $db->table('discussions')->where('id', $row->id)->where('ext_document_type', 'wiki')
                        ->lockForUpdate()->first(['first_post_id']);
                    if ($entry === null) {
                        return;
                    }
                    $post = Post::query()->where('discussion_id', $row->id)->find($entry->first_post_id);
                    try {
                        $items = $post instanceof CommentPost ? KeywordTags::read(Metadata::read($post->content) ?? []) : [];
                    } catch (ApiError | ValidationException) {
                        error_log('Ext Wiki tag index: could not read YAML tags for discussion '.(int) $row->id);
                        $items = [];
                    }
                    $terms->replaceTags((int) $row->id, $items);
                }, 3);
            }
        });
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->table('ext_wiki_terms')->where('kind', 'tag')->delete();
        if (!$schema->hasIndex('ext_wiki_terms', ['discussion_id'])) {
            $schema->table('ext_wiki_terms', static fn (Blueprint $table) => $table->index('discussion_id', 'ext_wiki_terms_discussion'));
        }
        $table = $db->getQueryGrammar()->wrapTable('ext_wiki_terms');
        $db->statement("ALTER TABLE $table DROP PRIMARY KEY, ADD PRIMARY KEY (term, discussion_id), DROP COLUMN kind, DROP COLUMN label");
    },
];

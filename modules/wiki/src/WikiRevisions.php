<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;

final readonly class WikiRevisions
{
    public function __construct(private ConnectionInterface $db, private SearchTerms $terms) {}

    public function record(Discussion $entry, User $editor): void
    {
        $entry->refresh();
        $revision = (int) $entry->ext_wiki_revision + 1;
        $fields = Input::decode($entry->ext_wiki_fields);
        $wiki = WikiPost::isDiscussion($entry);
        $this->terms->replace((int) $entry->id, $wiki ? $entry->title : null, $fields['aliases'] ?? []);
        $snapshot = ['title' => $entry->title, 'typeKey' => $wiki ? WikiDocument::TYPE : null,
            'typeVersion' => $wiki ? $entry->ext_document_version : null,
            'content' => $entry->firstPost?->content, 'fields' => (object) $fields,
            'relatedIds' => $this->db->table('ext_wiki_links')->where(['source_post_id' => $entry->first_post_id, 'kind' => 'manual'])
                ->orderBy('target_id')->pluck('target_id')->map('strval')->all()];
        $this->db->table('ext_wiki_revisions')->insert(['discussion_id' => $entry->id, 'revision' => $revision,
            'editor_id' => $editor->id, 'snapshot' => Input::json($snapshot), 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->table('discussions')->where('id', $entry->id)->update(['ext_wiki_revision' => $revision]);
        $entry->setAttribute('ext_wiki_revision', $revision);
    }
}

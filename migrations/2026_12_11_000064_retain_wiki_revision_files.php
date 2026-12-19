<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Attachments\References;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiRevisionMedia;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $refs = new References($db, Container::getInstance());
        $db->table('discussions')->where('ext_document_type', 'wiki')->whereNotNull('ext_wiki_head_commit_id')
            ->whereNotNull('first_post_id')->select('id')->chunkById(100, static function ($rows) use ($db, $refs): void {
                foreach ($rows as $row) {
                    $db->transaction(static function () use ($row, $refs): void {
                        $entry = WikiPost::discussions()->whereKey($row->id)->lockForUpdate()->first();
                        if ($entry !== null && $entry->ext_wiki_head_commit_id !== null) {
                            WikiRevisionMedia::archive($refs, $entry, (int) $entry->ext_wiki_head_commit_id);
                        }
                    }, 3);
                }
            });
    },
    'down' => static fn (Builder $schema) => $schema->getConnection()->table('ext_attachment_refs')
        ->whereIn('scope', [WikiRevisionMedia::PENDING, WikiRevisionMedia::PUBLISHED])->delete(),
];

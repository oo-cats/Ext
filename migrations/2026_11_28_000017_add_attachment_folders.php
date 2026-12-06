<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Attachments\FolderTree;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\Quota;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasTable('ext_attachment_entries')) {
            $schema->create('ext_attachment_entries', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                $table->unsignedBigInteger('folder_id')->default(0);
                $table->string('name', 255)->charset('utf8mb4')->collation('utf8mb4_0900_bin');
                $table->char('attachment_id', 32)->nullable()->unique();
                $table->unique(['user_id', 'folder_id', 'name'], 'ext_attachment_siblings');
                $table->index(['user_id', 'attachment_id'], 'ext_attachment_user_folders');
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('attachment_id')->references('id')->on('ext_attachments')->cascadeOnDelete();
            });
        }

        $db = $schema->getConnection();
        $container = Container::getInstance();
        $tree = $container->make(FolderTree::class);
        $quota = $container->make(Quota::class);
        // Adopt attachments already in the Flarum 2 development library without changing their IDs.
        $db->table('ext_attachments')->whereNotNull('user_id')->whereNotIn('id', $db->table('ext_attachment_entries')
            ->whereNotNull('attachment_id')->select('attachment_id'))->chunkById(100, static function ($rows) use ($db, $tree, $quota): void {
            foreach ($rows as $row) {
                $db->transaction(static function () use ($db, $tree, $quota, $row): void {
                    $owner = (int) $row->user_id;
                    $quota->lock($owner);
                    if (!$tree->entries($owner)->where('attachment_id', $row->id)->exists()
                        && $db->table('ext_attachments')->where(['user_id' => $owner, 'id' => $row->id])->exists()) {
                        $tree->place($owner, FolderTree::ROOT, $row->id, $row->filename, Kind::from($row->kind));
                    }
                }, 3);
            }
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_attachment_entries'),
];

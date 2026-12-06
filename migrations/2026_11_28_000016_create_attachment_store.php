<?php

declare(strict_types=1);

use Flarum\Foundation\Paths;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        // MySQL commits schema changes separately from the prototype's data adoption.
        if (!$schema->hasTable('ext_file_blobs')) {
            $schema->create('ext_file_blobs', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->char('sha256', 64)->unique();
                $table->unsignedBigInteger('bytes');
                $table->string('storage_key', 112);
                $table->dateTime('collect_after')->nullable();
                $table->index(['collect_after', 'id']);
            });
        }
        if (!$schema->hasTable('ext_attachments')) {
            $schema->create('ext_attachments', static function (Blueprint $table): void {
                $table->char('id', 32)->primary();
                $table->unsignedInteger('user_id')->nullable();
                $table->unsignedBigInteger('blob_id');
                $table->string('kind', 12);
                $table->string('mime', 64);
                $table->unsignedBigInteger('bytes');
                $table->string('filename', 255)->nullable();
                $table->dateTime('uploaded_at');
                $table->dateTime('trashed_at')->nullable();
                $table->index(['user_id', 'kind', 'blob_id', 'id']);
                $table->index(['user_id', 'kind', 'uploaded_at', 'id']);
                $table->index(['user_id', 'kind', 'trashed_at', 'id']);
                $table->index(['trashed_at', 'id']);
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
                $table->foreign('blob_id')->references('id')->on('ext_file_blobs')->restrictOnDelete();
            });
        }
        if (!$schema->hasTable('ext_attachment_refs')) {
            $schema->create('ext_attachment_refs', static function (Blueprint $table): void {
                $table->string('scope', 48);
                $table->string('subject_id', 64);
                $table->string('kind', 12);
                $table->char('attachment_id', 32);
                $table->unsignedInteger('post_id')->nullable();
                $table->primary(['scope', 'subject_id', 'kind', 'attachment_id'], 'ext_attachment_refs_subject');
                $table->index(['attachment_id', 'scope', 'post_id'], 'ext_attachment_refs_read');
                $table->foreign('attachment_id')->references('id')->on('ext_attachments')->restrictOnDelete();
                $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
            });
        }
        if (!$schema->hasTable('ext_attachment_usage')) {
            $schema->create('ext_attachment_usage', static function (Blueprint $table): void {
                $table->unsignedInteger('user_id')->primary();
                $table->unsignedBigInteger('image_bytes')->default(0);
                $table->unsignedBigInteger('audio_bytes')->default(0);
                $table->unsignedBigInteger('document_bytes')->default(0);
                $table->json('overrides')->nullable();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        $db = $schema->getConnection();
        // Adopt the Flarum 2 prototype's active IDs, retaining the original files in place.
        if ($db->table('ext_images')->exists() || $db->table('ext_audio')->exists()) {
            $storage = Container::getInstance()->make(Paths::class)->storage;
            $db->transaction(static function () use ($db, $storage): void {
                foreach (['image' => ['ext_images', 'ext-images'], 'audio' => ['ext_audio', 'ext-audio']] as $kind => [$table, $directory]) {
                    $db->table($table)->chunkById(100, static function ($rows) use ($db, $storage, $kind, $directory): void {
                        foreach ($rows as $asset) {
                            if (!preg_match('/^[a-f0-9]{32}$/D', $asset->id)) {
                                throw new RuntimeException('Invalid prototype attachment identifier.');
                            }
                            $key = $directory.'/'.$asset->id;
                            $file = $storage.'/'.$key;
                            $bytes = is_file($file) ? filesize($file) : false;
                            $sha256 = $bytes !== false && $bytes === (int) $asset->bytes ? hash_file('sha256', $file) : false;
                            if ($sha256 === false) {
                                throw new RuntimeException('A prototype attachment original is missing or has an unexpected size.');
                            }
                            $blobs = $db->table('ext_file_blobs');
                            $blobs->insertOrIgnore(['sha256' => $sha256, 'bytes' => $bytes, 'storage_key' => $key]);
                            $blob = $blobs->where('sha256', $sha256)->first();
                            $db->table('ext_attachments')->insertOrIgnore([
                                'id' => $asset->id, 'user_id' => $asset->user_id, 'blob_id' => $blob->id,
                                'kind' => $kind, 'mime' => $asset->mime, 'bytes' => $bytes, 'filename' => $asset->filename,
                                'uploaded_at' => $asset->uploaded_at, 'trashed_at' => $asset->trashed_at,
                            ]);
                        }
                    });
                    $attachment = $kind.'_id';
                    $db->table('ext_attachment_refs')->insertOrIgnoreUsing(
                        ['scope', 'subject_id', 'kind', 'attachment_id', 'post_id'],
                        $db->table('ext_'.$kind.'_usage')->selectRaw("'post', post_id, ?, $attachment, post_id", [$kind])
                    );
                }
                $db->table('ext_attachment_refs')->insertOrIgnoreUsing(
                    ['scope', 'subject_id', 'kind', 'attachment_id'],
                    $db->table('ext_music_tracks')->selectRaw("'music.track', id, 'audio', id")
                );
                $db->table('ext_attachment_usage')->insertOrIgnoreUsing(
                    ['user_id', 'image_bytes', 'audio_bytes'],
                    $db->table('ext_attachments')->whereNotNull('user_id')->groupBy('user_id')->select('user_id')
                        ->selectRaw("SUM(CASE WHEN kind = 'image' THEN bytes ELSE 0 END), SUM(CASE WHEN kind = 'audio' THEN bytes ELSE 0 END)")
                );
            });
        }

        $switch = true;
        foreach ($schema->getForeignKeys('ext_music_tracks') as $foreign) {
            if ($foreign['columns'] !== ['id']) {
                continue;
            }
            if ($foreign['foreign_table'] === $db->getTablePrefix().'ext_attachments') {
                $switch = false;
                break;
            }
            $schema->table('ext_music_tracks', static fn (Blueprint $table) => $table->dropForeign($foreign['name']));
        }
        if ($switch) {
            $schema->table('ext_music_tracks', static function (Blueprint $table): void {
                $table->foreign('id')->references('id')->on('ext_attachments')->restrictOnDelete();
            });
        }
    },
    'down' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        if ($db->table('ext_music_tracks')->whereNotIn('id', $db->table('ext_audio')->select('id'))->exists()) {
            throw new RuntimeException('Music tracks reference files created after the attachment store was installed.');
        }
        foreach ($schema->getForeignKeys('ext_music_tracks') as $foreign) {
            if ($foreign['columns'] === ['id']) {
                $schema->table('ext_music_tracks', static fn (Blueprint $table) => $table->dropForeign($foreign['name']));
            }
        }
        $schema->table('ext_music_tracks', static function (Blueprint $table): void {
            $table->foreign('id')->references('id')->on('ext_audio')->cascadeOnDelete();
        });
        foreach (['ext_attachment_refs', 'ext_attachment_usage', 'ext_attachments', 'ext_file_blobs'] as $name) {
            $schema->dropIfExists($name);
        }
    },
];

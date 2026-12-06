<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasTable('ext_post_drafts')) {
            $schema->create('ext_post_drafts', static function (Blueprint $table): void {
                $table->char('id', 32)->primary();
                $table->unsignedInteger('user_id');
                $table->string('scene', 16);
                $table->unsignedInteger('discussion_id')->nullable();
                $table->unsignedInteger('post_id')->nullable();
                $table->unsignedInteger('revision')->default(1);
                $table->string('summary', 160);
                $table->json('payload');
                $table->dateTime('updated_at', 6);
                $table->index(['user_id', 'updated_at', 'id'], 'ext_post_drafts_recent');
                $table->index(['user_id', 'scene', 'discussion_id', 'post_id', 'updated_at', 'id'], 'ext_post_drafts_target');
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        // Preserve drafts already written on the development prototype, including drafts whose target was removed.
        $db = $schema->getConnection();
        $db->table('ext_drafts')->orderBy('user_id')->orderBy('scene')->orderBy('target_id')
            ->chunk(100, static function ($rows) use ($db): void {
                $postIds = $rows->whereIn('scene', ['short', 'wiki', 'playlist'])->pluck('target_id')->unique()->all();
                $discussions = $db->table('posts')->whereIn('id', $postIds)->pluck('discussion_id', 'id');
                $drafts = [];
                foreach ($rows as $row) {
                    $postId = in_array($row->scene, ['short', 'wiki', 'playlist'], true) ? $row->target_id : null;
                    $payload = json_decode($row->payload, true, 16, JSON_THROW_ON_ERROR);
                    $discussion = $row->scene === 'reply' ? $row->target_id : $discussions->get($postId);
                    if ($row->scene === 'reply' && preg_match('/^@"(?:[^"\\\\]|\\\\.)*"#p([1-9][0-9]{0,9})(?![0-9])/', $payload['content'] ?? '', $mention)
                        && (int) $mention[1] <= 4294967295) {
                        $postId = (int) $mention[1];
                    }
                    $title = trim($payload['title'] ?? '');
                    $summary = $title === '' ? trim($payload['content'] ?? '') : $title;
                    $drafts[] = ['id' => substr(hash('sha256', "ext-draft:$row->user_id:$row->scene:$row->target_id"), 0, 32),
                        'user_id' => $row->user_id, 'scene' => $row->scene,
                        'discussion_id' => $discussion, 'post_id' => $postId,
                        'summary' => trim(preg_replace('/\s+/u', ' ', mb_substr($summary, 0, 160))),
                        'payload' => $row->payload, 'updated_at' => $row->updated_at];
                }
                $db->table('ext_post_drafts')->insertOrIgnore($drafts);
            });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_post_drafts'),
];

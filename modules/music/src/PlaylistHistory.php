<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Discussion\Discussion;
use Flarum\Formatter\Formatter;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\RevisionHistory;

final readonly class PlaylistHistory
{
    public function __construct(private ConnectionInterface $db, private RevisionHistory $history) {}

    /** Called under the same discussion lock as the native edit and ordered membership update. */
    public function publish(Discussion $discussion, Post $post, array $trackIds, int $author): void
    {
        $revision = (int) $discussion->ext_music_playlist_revision + 1;
        $snapshot = self::snapshot($revision, $discussion->title, $post->content, $trackIds);
        $this->history->publish(Playlist::TYPE, (string) $discussion->id, $snapshot, $author);
        $discussion->ext_music_playlist_revision = $revision;
        $discussion->saveQuietly();
    }

    /** Record one observed state for an existing playlist. Its earlier versions are unknown. */
    public function baseline(int $id, Formatter $formatter): void
    {
        $this->db->transaction(function () use ($id, $formatter): void {
            $row = $this->db->table('discussions')->where('id', $id)->where('ext_document_type', Playlist::TYPE)
                ->where('ext_music_playlist_revision', '>', 0)->lockForUpdate()->first();
            if (!$row || $this->history->head(Playlist::TYPE, (string) $id) !== null) {
                return;
            }
            $post = $this->db->table('posts')->where(['id' => $row->first_post_id, 'discussion_id' => $id,
                'number' => 1, 'type' => 'comment'])->first();
            $trackIds = $this->db->table('ext_music_discussion_tracks')->where('discussion_id', $id)
                ->orderBy('position')->pluck('track_id')->all();
            if (!$post || Tracklist::ids($post->content) !== $trackIds) {
                throw new \RuntimeException("Published playlist {$id} has inconsistent first-post content and track order.");
            }
            $source = $formatter->unparse($post->content, (new CommentPost())->newFromBuilder($post));
            $snapshot = self::snapshot((int) $row->ext_music_playlist_revision, $row->title, $source, $trackIds);
            $this->history->publish(Playlist::TYPE, (string) $id, $snapshot);
        }, 3);
    }

    public function deleted(Discussion $discussion): void
    {
        if ($discussion->ext_document_type === Playlist::TYPE || $discussion->ext_music_playlist_revision !== null) {
            $this->history->forget(Playlist::TYPE, (string) $discussion->id);
        }
    }

    private static function snapshot(int $revision, string $title, string $content, array $trackIds): array
    {
        if ($revision < 1 || trim($title) === '' || trim($content) === '' || !Playlist::validTrackIds($trackIds)) {
            throw new ApiError('playlist_state_invalid', 409);
        }

        return ['revision' => $revision, 'title' => $title, 'content' => $content, 'trackIds' => $trackIds];
    }
}

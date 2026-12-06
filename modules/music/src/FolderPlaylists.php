<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Discussion\Discussion;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Audio;
use Local\Ext\Attachments\FolderTree;
use Local\Ext\Attachments\Quota;
use Local\Ext\Common\ApiError;

final readonly class FolderPlaylists
{
    public function __construct(private ConnectionInterface $db, private FolderTree $folders, private Audio $audio,
        private Quota $quota) {}

    public function list(User $actor): array
    {
        $visible = Playlist::visibleDiscussions($actor)->select('discussions.id')->toBase();

        return Discussion::query()->where('discussions.user_id', $actor->id)->whereNotNull('ext_music_folder_id')
            ->leftJoinSub($visible, 'visible', 'visible.id', '=', 'discussions.id')
            ->get(['discussions.id', 'discussions.title', 'ext_music_folder_id', 'first_post_id', 'visible.id as visible_id'])
            ->map(static fn (Discussion $item): array => [
                'folderId' => (string) $item->ext_music_folder_id,
                'id' => (string) $item->id,
                'title' => $item->title,
                'postId' => (string) $item->first_post_id,
                'visible' => $item->visible_id !== null,
            ])->all();
    }

    public function preview(int $owner, string $folder): array
    {
        $this->folders->assertFolder($owner, $folder);
        $rows = $this->tracks($owner, $folder)->limit(Playlist::TRACK_LIMIT + 1)->get()->all();
        if (count($rows) > Playlist::TRACK_LIMIT) {
            throw new ApiError('folder_playlist_too_large', 422, meta: ['limit' => Playlist::TRACK_LIMIT]);
        }
        usort($rows, static fn (object $a, object $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));

        return array_map(static fn (object $row) => [
            'id' => $row->id, 'title' => $row->title ?? Playlist::titleFromFilename($row->name), 'artist' => $row->artist ?? '',
        ], $rows);
    }

    public function lockOwner(User $actor): void
    {
        $this->quota->lock((int) $actor->id);
    }

    /** Associate a source folder in the write transaction after locking the owner. */
    public function bind(Discussion $discussion, User $actor, string $folder): void
    {
        $owner = (int) $discussion->user_id;
        if ($owner !== (int) $actor->id) {
            throw new PermissionDeniedException();
        }
        $this->folders->assertFolder($owner, $folder);
        $existing = $this->db->table('discussions')->where('ext_music_folder_id', $folder)
            ->where('id', '<>', $discussion->id)->lockForUpdate()->value('id');
        if ($existing !== null) {
            throw new ApiError('folder_playlist_exists', meta: ['discussionId' => (string) $existing]);
        }
        $discussion->ext_music_folder_id = $folder;
    }

    private function tracks(int $owner, string $folder): Builder
    {
        return $this->folders->entries($owner)
            ->joinSub($this->audio->ownedBy($owner), 'audio', 'audio.id', '=', 'ext_attachment_entries.attachment_id')
            ->leftJoin('ext_music_tracks as track', 'track.id', '=', 'audio.id')
            ->where('ext_attachment_entries.folder_id', $folder)
            ->select(['audio.id', 'ext_attachment_entries.name', 'track.title', 'track.artist']);
    }
}

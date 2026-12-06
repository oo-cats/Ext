<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Document;

final readonly class MusicDocument implements Document
{
    public function __construct(private Playlist $playlists, private FolderPlaylists $folders) {}

    public function prepare(Discussion $discussion, array $type): void {}

    public function save(Discussion $discussion, User $actor, array $fields, array $type, array $templateMedia = []): void
    {
        Input::fields($fields, ['sourceFolderId']);
        $ids = Tracklist::ids($discussion->firstPost->parsed_content);
        if (array_key_exists('sourceFolderId', $fields)) {
            $this->folders->lockOwner($actor);
            $this->folders->bind($discussion, $actor, Input::id($fields['sourceFolderId'], 'sourceFolderId'));
        }
        $this->playlists->prepareTracks((int) $discussion->user_id, $ids, $templateMedia['audio'] ?? []);
        $this->playlists->replace($discussion, $ids);
        $discussion->ext_music_playlist_revision = 1;
        $discussion->saveQuietly();
        $discussion->firstPost?->setRelation('discussion', $discussion);
    }
}

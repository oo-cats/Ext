<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Document;
use Local\Ext\Posts\Documents\PrintableDocument;

final readonly class MusicDocument implements Document, PrintableDocument
{
    public function __construct(private Playlist $playlists, private FolderPlaylists $folders, private PlaylistHistory $history) {}

    public function printSources(User $viewer, array $sources): array
    {
        $printed = [];
        foreach ($this->playlists->trackLabels($viewer, array_keys($sources)) as $id => $labels) {
            $printed[$id] = Tracklist::forPrint($sources[$id], $labels);
        }

        return $printed;
    }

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
        $this->history->publish($discussion, $discussion->firstPost, $ids, (int) $actor->id);
        $discussion->firstPost?->setRelation('discussion', $discussion);
    }
}

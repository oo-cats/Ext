<?php

declare(strict_types=1);

use Flarum\Foundation\ValidationException;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Music\Playlist;
use Local\Ext\Music\Tracklist;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->table('discussions')
            ->leftJoin('posts', 'posts.id', '=', 'discussions.first_post_id')
            ->whereIn('discussions.ext_document_type', [Playlist::TYPE, 'music.track'])
            ->where('discussions.ext_music_playlist_revision', '>', 0)
            ->select('discussions.id', 'discussions.ext_document_type', 'discussions.ext_music_playlist_revision', 'posts.content')
            ->chunkById(100, static function ($discussions) use ($db): void {
                $indexed = $db->table('ext_music_discussion_tracks')
                    ->whereIn('discussion_id', $discussions->pluck('id'))
                    ->orderBy('position')->get(['discussion_id', 'position', 'track_id'])->groupBy('discussion_id');
                foreach ($discussions as $discussion) {
                    $ids = [];
                    if (str_contains($discussion->content ?? '', '<EXTMUSICTRACKLIST')) {
                        try {
                            $ids = $discussion->ext_document_type === 'music.track'
                                ? Tracklist::ids($discussion->content, 1, 1)
                                : Tracklist::ids($discussion->content);
                        } catch (ValidationException) {
                            // A marker by itself was valid in the previous editor.
                        }
                    }
                    if ($ids === [] || $indexed->get($discussion->id)?->pluck('track_id', 'position')->all() !== $ids) {
                        // Revision zero keeps the discussion editable until it publishes a valid list.
                        $db->table('discussions')->where('id', $discussion->id)
                            ->where('ext_music_playlist_revision', $discussion->ext_music_playlist_revision)
                            ->update(['ext_music_playlist_revision' => 0]);
                    }
                }
            }, 'discussions.id', 'id');

        $schema->dropIfExists('ext_music_playlist_items');
        $schema->dropIfExists('ext_music_playlists');
    },
    'down' => static function (Builder $schema): void {
        // The independent playlist schema and the legacy publication state have been retired.
    },
];

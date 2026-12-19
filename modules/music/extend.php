<?php

declare(strict_types=1);

use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Local\Ext\Music\Library;
use Local\Ext\Music\MusicDocument;
use Local\Ext\Music\PlayerSettings;
use Local\Ext\Music\Playlist;
use Local\Ext\Music\PlaylistHistory;
use Local\Ext\Music\PlaylistPolicy;
use Local\Ext\Music\PlaylistWrites;
use Local\Ext\Posts\Extend\Documents;

return [
    new \Local\Ext\Attachments\AudioTitles(static fn ($db) => $db->table('ext_music_tracks')->select('id', 'title')),
    (new \Local\Ext\Common\Extend\Revisions())->type('music.playlist', '歌单', static fn ($q, $actor) =>
        $q->whereIn('subject', Playlist::visibleDiscussions($actor)->when(!$actor->isAdmin(), static fn ($rows) =>
            $rows->where('discussions.user_id', $actor->id))->select('discussions.id'))),
    (new Documents())->type(MusicDocument::class, [
        'typeKey' => Playlist::TYPE, 'typeVersion' => 1, 'label' => '歌单', 'editorKey' => 'music', 'printable' => true,
        'trackLimit' => Playlist::TRACK_LIMIT, 'markers' => ['music.tracklist'], 'defaultTemplate' => "{{music.tracklist}}\n\n",
    ]),
    (new Extend\Settings())->default(PlayerSettings::KEY, 'empty')
        ->serializeToForum('extMusicHasInitialQueue', PlayerSettings::KEY, PlayerSettings::enabled(...)),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/player.js')
        ->css(__DIR__.'/resources/forum.css')->css(__DIR__.'/resources/post-cards.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/playlist.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/autocomplete.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/playback-completion.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/playlist.js')->css(__DIR__.'/resources/post-cards.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/track-registration.js'),
    (new Extend\ApiResource(DiscussionResource::class))
        ->fields(static fn () => [
            Schema\Integer::make('extMusicPlaylistRevision')->property('ext_music_playlist_revision')->nullable(),
            Schema\Integer::make('extMusicExpectedRevision')->writableOnUpdate()->visible(false)->set(static function (): void {}),
        ])
        ->endpoint('update', PlaylistWrites::class),
    (new Extend\ApiResource(PostResource::class))
        ->fields(static fn () => [
            Schema\Integer::make('extMusicExpectedRevision')->writableOnUpdate()->visible(false)->set(static function (): void {}),
            Schema\Str::make('extMusicTitle')->writableOnUpdate()->visible(false)->set(static function (): void {}),
            Schema\Str::make('extMusicSourceFolderId')->writableOnUpdate()->visible(false)->set(static function (): void {}),
        ])
        ->endpoint('update', PlaylistWrites::class),
    (new Extend\Routes('api'))
        ->get('/ext/music/discussions/{id:[0-9]+}/history', 'ext.music.history', \Local\Ext\Music\PlaylistHistoryApi::class)
        ->get('/ext/music/discussions/{id:[0-9]+}/history/{revision:[0-9]+}', 'ext.music.version', \Local\Ext\Music\PlaylistHistoryApi::class)
        ->get('/ext/music/initial-queue', 'ext.music.initial-queue', Library::class)
        ->get('/ext/admin/music/player', 'ext.music.player.settings', PlayerSettings::class)
        ->put('/ext/admin/music/player', 'ext.music.player.update', PlayerSettings::class)
        ->get('/ext/music/library', 'ext.music.library', Library::class)
        ->get('/ext/music/suggestions', 'ext.music.suggestions', Library::class)
        ->get('/ext/music/folder-playlists', 'ext.music.folder-playlists', Library::class)
        ->get('/ext/music/folders/{folder:[1-9][0-9]{0,18}}/tracks', 'ext.music.folder-tracks', Library::class)
        ->post('/ext/music/tracks', 'ext.music.tracks.create', Library::class)
        ->patch('/ext/music/tracks/{id:[a-f0-9]{32}}', 'ext.music.tracks.update', Library::class)
        ->delete('/ext/music/tracks/{id:[a-f0-9]{32}}', 'ext.music.tracks.delete', Library::class)
        ->get('/ext/music/discussions/{id:[1-9][0-9]{0,9}}', 'ext.music.discussions.show', Library::class)
        ->get('/ext/music/refs/{post:[0-9]+}/{kind:track|playlist}/{id:[a-f0-9]{32}|[1-9][0-9]{0,9}}', 'ext.music.references.show', Library::class),
    (new Extend\Event())->listen('eloquent.deleted: '.Discussion::class, [PlaylistHistory::class, 'deleted']),
    (new Extend\Policy())->modelPolicy(Post::class, PlaylistPolicy::class),
];

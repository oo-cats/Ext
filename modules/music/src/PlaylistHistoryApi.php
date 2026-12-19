<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\Audio;
use Local\Ext\Common\Api;
use Local\Ext\Common\EditorHistory;
use Local\Ext\Common\Input;

final class PlaylistHistoryApi extends Api
{
    public function __construct(private readonly EditorHistory $history, private readonly Playlist $playlists, private readonly Audio $audio) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $id = Input::id($route['id'], 'id');
        $discussion = Playlist::visibleDiscussions($actor)->where('discussions.user_id', $actor->id)
            ->with('firstPost')->findOrFail($id);
        $actor->assertCan('edit', $discussion->firstPost);
        if (isset($route['revision'])) {
            Input::fields($query, []);
            $detail = $this->history->read($actor, Playlist::TYPE, $id, (int) Input::id($route['revision'], 'revision'));
            $ids = $detail['snapshot']['trackIds'];
            $usable = $this->audio->reusable((int) $actor->id, $this->playlists->trackIds((int) $id))
                ->whereIn('id', $ids)->pluck('id')->flip();
            $missing = [];
            foreach ($ids as $at => $track) {
                if (!$usable->has($track)) $missing[] = $at + 1;
            }
            return $this->response($detail + ['unavailableRows' => $missing, 'canRename' => $actor->can('rename', $discussion),
                'revision' => (int) $discussion->ext_music_playlist_revision]);
        }
        Input::fields($query, ['before']);
        [$rows, $meta] = $this->history->page($actor, Playlist::TYPE, $id, isset($query['before']) ? (int) Input::id($query['before'], 'before') : null);
        return $this->response($rows, meta: $meta);
    }
}

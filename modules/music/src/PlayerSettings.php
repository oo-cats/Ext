<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class PlayerSettings extends Api
{
    public const KEY = 'local-ext.music.initialQueue';

    public function __construct(private readonly SettingsRepositoryInterface $settings, private readonly Playlist $playlists) {}

    public static function normalize(mixed $value): string
    {
        return is_string($value) && ($value === 'random' || preg_match('/^[1-9][0-9]{0,9}$/D', $value)) ? $value : 'empty';
    }

    public static function enabled(mixed $value): bool
    {
        return self::normalize($value) !== 'empty';
    }

    public function choice(): string
    {
        return self::normalize($this->settings->get(self::KEY));
    }

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertAdmin();
        $choice = $this->choice();
        if ($method === 'PUT') {
            Input::fields($body, ['mode', 'playlistId'], ['mode']);
            $choice = Input::option($body['mode'], 'mode', ['empty', 'random', 'playlist']);
            if ($choice === 'playlist') {
                $choice = Input::id($body['playlistId'] ?? null, 'playlistId');
                if (self::normalize($choice) === 'empty') {
                    Input::bad('playlistId');
                }
            } elseif (isset($body['playlistId'])) {
                Input::bad('playlistId');
            }
        }

        $mode = in_array($choice, ['empty', 'random'], true) ? $choice : 'playlist';
        $id = $mode === 'playlist' ? $choice : null;
        $playlist = null;
        if ($id !== null) {
            try {
                $published = $this->playlists->read($actor, $id);
                $playlist = ['id' => $id, 'title' => $published['title']];
            } catch (ModelNotFoundException) {
                if ($method === 'PUT') {
                    Input::bad('playlistId', 'music_playlist_unavailable');
                }
            }
        }
        if ($method === 'PUT') {
            $this->settings->set(self::KEY, $choice);
        }

        return $this->response(['mode' => $mode, 'playlistId' => $id, 'playlist' => $playlist]);
    }
}

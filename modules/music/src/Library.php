<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\Audio;
use Local\Ext\Attachments\FolderTree;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class Library implements RequestHandlerInterface
{
    private const QUEUE_LIMIT = 200;

    public function __construct(private ConnectionInterface $db, private Audio $audio, private Playlist $playlists,
        private References $attachments, private FolderTree $folders, private FolderPlaylists $folderPlaylists,
        private PlayerSettings $playerSettings) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');
        $route = $request->getAttribute('routeName');
        if ($route === 'ext.music.initial-queue') {
            return $this->json(['tracks' => $this->initialQueue($actor)]);
        }
        if ($route === 'ext.music.references.show') {
            return $this->json($this->resolve($request->getAttribute('routeParameters'), $actor));
        }
        if ($route === 'ext.music.discussions.show') {
            return $this->json($this->playlists->read($actor, $request->getAttribute('routeParameters')['id']));
        }
        $actor->assertRegistered();
        $owner = (int) $actor->id;
        if ($route === 'ext.music.library') {
            return $this->json($this->list($actor, $request->getQueryParams()));
        }
        if ($route === 'ext.music.suggestions') {
            return $this->json(['data' => $this->suggestions($actor, $request->getQueryParams())]);
        }
        if ($route === 'ext.music.folder-playlists') {
            return $this->json(['data' => $this->folderPlaylists->list($actor)]);
        }
        if ($route === 'ext.music.folder-tracks') {
            $folder = Input::id($request->getAttribute('routeParameters')['folder'], 'folderId');

            return $this->json(['items' => $this->folderPlaylists->preview($owner, $folder)]);
        }
        if ($route === 'ext.music.paths') {
            $body = Input::object($request->getParsedBody(), '/');
            Input::fields($body, ['path', 'kind'], ['path']);
            $kind = Input::option($body['kind'] ?? 'all', 'kind', ['all', 'audio']);
            $path = Input::text($body['path'], 'path', (FolderTree::MAX_DEPTH + 1) * 256);
            $tracks = $this->db->table('ext_music_tracks')->select('id', 'title');

            return $this->json(['data' => $this->folders->suggest($owner, $path, Kind::tryFrom($kind), $tracks)]);
        }
        if ($route === 'ext.music.tracks.update') {
            return $this->updateTrack($owner, $request->getAttribute('routeParameters')['id'],
                Input::object($request->getParsedBody(), '/'));
        }
        if ($route === 'ext.music.tracks.delete') {
            return $this->removeTrack($owner, $request->getAttribute('routeParameters')['id']);
        }

        $input = (array) $request->getParsedBody();
        $title = $this->text($input['title'] ?? null, 'title');
        $artist = $this->text($input['artist'] ?? '', 'artist', false);
        $id = $input['attachmentId'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new ValidationException(['attachmentId' => '请选择自己有权使用的音频附件。']);
        }

        return $this->db->transaction(function () use ($owner, $id, $title, $artist): JsonResponse {
            if ($this->audio->ownedBy($owner)->where('id', $id)->lockForUpdate()->first() === null) {
                throw new ValidationException(['attachmentId' => '请选择自己有权使用的音频附件。']);
            }
            $tracks = $this->db->table('ext_music_tracks');
            $created = $tracks->insertOrIgnore(compact('id', 'title', 'artist'));
            $this->attachments->replace('music.track', $id, Kind::Audio, [$id], $owner);
            $track = $tracks->where('id', $id)->first(['id', 'title', 'artist']);

            return $this->json((array) $track, $created ? 201 : 200);
        }, 3);
    }

    private function updateTrack(int $owner, string $id, array $input): JsonResponse
    {
        Input::fields($input, ['title', 'artist']);
        if ($input === []) {
            Input::bad('title', 'required_field');
        }
        $fields = [];
        foreach ($input as $name => $value) {
            $fields[$name] = $this->text($value, $name, $name === 'title');
        }

        return $this->db->transaction(function () use ($owner, $id, $fields): JsonResponse {
            $missing = static fn () => (new ModelNotFoundException())->setModel('music', [$id]);
            if ($this->audio->ownedBy($owner)->where('id', $id)->lockForUpdate()->first() === null) {
                throw $missing();
            }
            $query = $this->db->table('ext_music_tracks')->where('id', $id);
            $track = $query->lockForUpdate()->first(['id', 'title', 'artist']) ?? throw $missing();
            $query->update($fields);
            $this->attachments->replace('music.track', $id, Kind::Audio, [$id], $owner);

            return $this->json(array_replace((array) $track, $fields));
        }, 3);
    }

    private function removeTrack(int $owner, string $id): EmptyResponse
    {
        return $this->db->transaction(function () use ($owner, $id): EmptyResponse {
            if ($this->audio->ownedBy($owner)->where('id', $id)->lockForUpdate()->first() === null) {
                throw (new ModelNotFoundException())->setModel('music', [$id]);
            }
            if ($this->db->table('ext_music_discussion_tracks')->where('track_id', $id)->exists()) {
                throw new ApiError('music_track_in_playlist');
            }
            $this->attachments->replace('music.track', $id, Kind::Audio, [], $owner);
            $this->db->table('ext_music_tracks')->where('id', $id)->delete();

            return new EmptyResponse();
        }, 3);
    }

    private function audioDetails(Builder $ids): Builder
    {
        $grammar = $this->db->getQueryGrammar();
        [$title, $name, $filename, $artist] = array_map($grammar->wrap(...),
            ['track.title', 'entry.name', 'audio.filename', 'track.artist']);

        return $this->db->table('ext_attachments as audio')
            ->leftJoin('ext_attachment_entries as entry', 'entry.attachment_id', '=', 'audio.id')
            ->leftJoin('ext_music_tracks as track', 'track.id', '=', 'audio.id')
            ->whereIn('audio.id', $ids)->where('audio.kind', Kind::Audio->value)->whereNull('audio.trashed_at')
            ->select('audio.id')
            ->selectRaw("COALESCE($title, $name, $filename, '音频') AS title, COALESCE($artist, '') AS artist");
    }

    private function initialQueue(User $actor): array
    {
        $choice = $this->playerSettings->choice();
        if ($choice === 'empty') {
            return [];
        }
        if ($choice !== 'random') {
            try {
                return $this->playlists->read($actor, $choice)['tracks'];
            } catch (ModelNotFoundException) {
                return [];
            }
        }

        return $this->audioDetails($this->attachments->visiblePostAttachments($actor, Kind::Audio))
            ->inRandomOrder()->limit(self::QUEUE_LIMIT)->get()->map(function (object $track): object {
                $track->streamUrl = $this->audio->streamUrl($track->id);

                return $track;
            })->all();
    }

    private function resolve(array $reference, User $actor): array
    {
        ['post' => $post, 'kind' => $kind, 'id' => $id] = $reference;
        $missing = static fn () => (new ModelNotFoundException())->setModel('music', [$id]);
        $refs = $this->db->table('ext_music_references')->where('post_id', $post)
            ->where('kind', $kind)->where('target_id', $id)->select('post_id');
        if (!Playlist::visiblePosts($actor)->whereIn('posts.id', $refs)->exists()) {
            throw $missing();
        }
        if ($kind === 'playlist') {
            return ['tracks' => $this->playlists->read($actor, $id)['tracks']];
        }
        $track = $this->audioDetails($this->audio->usedInPost((int) $post))->where('audio.id', $id)->first() ?? throw $missing();
        $track->streamUrl = $this->audio->streamUrl($track->id);

        return ['tracks' => [$track]];
    }

    private function list(User $actor, array $params): array
    {
        $after = $params['after'] ?? '';
        if (($params['kind'] ?? null) === 'playlist') {
            $query = Playlist::visibleDiscussions($actor)
                ->join('ext_music_discussion_tracks as head', static fn (JoinClause $join) => $join
                    ->on('head.discussion_id', '=', 'discussions.id')->where('head.position', 0))
                ->select(['discussions.id', 'discussions.title'])->toBase();
            if (isset($params['q'])) {
                $search = trim(Input::text($params['q'], 'q', 200, true));
                $query->whereRaw("title LIKE ? ESCAPE '!'", ['%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
            }
            if (is_string($after) && preg_match('/^[1-9][0-9]{0,9}$/D', $after)) {
                $query->where('head.discussion_id', '<', (int) $after);
            }
            $items = $query->orderByDesc('head.discussion_id')->limit(31)->get();
        } else {
            $query = $this->db->table('ext_music_tracks')->whereIn('id', $this->audio->ownedBy((int) $actor->id))
                ->select('id', 'title', 'artist');
            if (array_key_exists('ids', $params)) {
                $ids = is_string($params['ids']) ? explode(',', $params['ids'], Playlist::TRACK_LIMIT + 1) : null;
                if (!Playlist::validTrackIds($ids, 1)) {
                    throw new ValidationException(['ids' => '曲目标识无效。']);
                }

                return ['items' => $query->whereIn('id', $ids)->get()->all(), 'next' => null];
            }
            if (is_string($after) && preg_match('/^[a-f0-9]{32}$/D', $after)) {
                $query->where('id', '>', $after);
            }
            $items = $query->orderBy('id')->limit(31)->get();
        }

        return ['items' => $items->take(30)->map(static function (object $item): object {
            $item->id = (string) $item->id;

            return $item;
        })->all(), 'next' => $items->count() === 31 ? (string) $items[29]->id : null];
    }

    private function suggestions(User $actor, array $params): array
    {
        Input::fields($params, ['kind', 'q', 'scope'], ['kind', 'q']);
        $kind = Input::option($params['kind'], 'kind', ['track', 'playlist']);
        $scope = Input::option($params['scope'] ?? 'visible', 'scope', $kind === 'playlist' ? ['visible', 'public'] : ['visible']);
        $q = trim(Input::text($params['q'], 'q', 200));
        if (!mb_check_encoding($q, 'UTF-8')) {
            Input::bad('q');
        }
        $prefix = strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        if ($kind === 'playlist') {
            $viewer = $scope === 'public' ? new Guest() : $actor;
            if (!$viewer->can('viewForum')) {
                return [];
            }
            return Playlist::visibleDiscussions($viewer)->whereRaw("title LIKE ? ESCAPE '!'", [$prefix])
                ->orderByRaw('title = ? DESC', [$q])->orderBy('title')->orderBy('id')->limit(8)->get(['id', 'title'])
                ->map(static fn ($row) => ['id' => (string) $row->id, 'title' => $row->title])->all();
        }

        $grammar = $this->db->getQueryGrammar();
        [$title, $name, $filename, $artist] = array_map($grammar->wrap(...),
            ['track.title', 'entry.name', 'audio.filename', 'track.artist']);
        return $this->audioDetails($this->audio->ownedBy((int) $actor->id))
            ->where(static fn (Builder $query) => $query->whereRaw("$title LIKE ? ESCAPE '!'", [$prefix])
                ->orWhereRaw("$artist LIKE ? ESCAPE '!'", [$prefix])->orWhereRaw("$name LIKE ? ESCAPE '!'", [$prefix]))
            ->orderByRaw("(COALESCE($title, $name, $filename) = ?) DESC", [$q])
            ->orderBy('title')->orderBy('audio.id')->limit(8)->get()->all();
    }

    private function text(mixed $value, string $field, bool $required = true): string
    {
        $value = is_string($value) ? trim($value) : ($required ? '' : null);
        if ($value === null || ($required && $value === '') || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > 120 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new ValidationException([$field => '请输入有效的文字，最长 120 个字符。']);
        }

        return $value;
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'private, no-store']);
    }
}

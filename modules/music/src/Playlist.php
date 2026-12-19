<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Local\Ext\Attachments\Audio;
use Local\Ext\Attachments\PostAccess;

final readonly class Playlist
{
    public const TYPE = 'music.playlist';
    public const TRACK_LIMIT = 40;

    public function __construct(private ConnectionInterface $db, private Audio $audio) {}

    public static function isFirstPost(Post $post): bool
    {
        return self::isMusicDocument($post) && $post->discussion->ext_music_playlist_revision !== null;
    }

    public static function isMusicDocument(Post $post): bool
    {
        return $post instanceof CommentPost && (int) $post->number === 1
            && $post->discussion?->ext_document_type === self::TYPE;
    }

    public static function visiblePosts(User $actor): Builder
    {
        return PostAccess::visiblePosts($actor);
    }

    public static function visibleDiscussions(User $actor): Builder
    {
        return Discussion::query()->whereVisibleTo($actor)->where('discussions.ext_music_playlist_revision', '>', 0)
            ->where('discussions.ext_document_type', self::TYPE)
            ->whereIn('discussions.first_post_id', self::visiblePosts($actor)->select('posts.id'));
    }

    public static function validTrackIds(mixed $ids, int $min = 2): bool
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) < $min || count($ids) > self::TRACK_LIMIT) {
            return false;
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
                return false;
            }
        }

        return count(array_unique($ids)) === count($ids);
    }

    public function showcaseCards(User $viewer, ?array $ids, string $search = '', int $limit = 25, int $offset = 0): array
    {
        $source = self::visibleDiscussions($viewer);
        if ($ids !== null) {
            $source->whereKey($ids);
        } else {
            $source->when($search !== '', static fn ($query) =>
                $query->where('discussions.title', 'like', '%'.addcslashes($search, '\\%_').'%'))
                ->orderByDesc('discussions.id')->offset($offset)->limit($limit);
        }
        $rows = $source->get(['discussions.id', 'discussions.title']);
        $counts = $this->db->table('ext_music_discussion_tracks')->whereIntegerInRaw('discussion_id', $rows->modelKeys())
            ->selectRaw('discussion_id, count(*) as total')->groupBy('discussion_id')->pluck('total', 'discussion_id');

        return $rows->map(static fn ($row) => ['id' => (string) $row->id, 'title' => $row->title,
            'trackCount' => (int) ($counts[$row->id] ?? 0)])->all();
    }

    public function prepareTracks(int $owner, array $ids, array $shared = []): void
    {
        $active = $this->audio->reusable($owner, $shared)->select('id', 'filename')->whereIn('id', $ids)->orderBy('id')
            ->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $index => $id) {
            if (!$active->has($id)) {
                $number = $index + 1;
                throw new ValidationException(['content' => "曲目列表第 {$number} 项不可使用。请选择自己的音频附件。"]);
            }
        }
        $tracks = $this->db->table('ext_music_tracks');
        $known = (clone $tracks)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $missing = array_values(array_diff($ids, $known));
        if ($missing !== []) {
            $tracks->insert(array_map(static fn (string $id): array => [
                'id' => $id, 'title' => self::titleFromFilename($active[$id]->filename), 'artist' => '',
            ], $missing));
        }
    }

    public static function titleFromFilename(?string $name): string
    {
        $name = $name ?: '音频';
        $basename = trim(preg_replace('/\.[^.]+$/u', '', $name) ?? $name);

        return mb_substr($basename === '' ? $name : $basename, 0, 120);
    }

    public function trackIds(int $discussion): array
    {
        return $this->db->table('ext_music_discussion_tracks')->where('discussion_id', $discussion)
            ->orderBy('position')->pluck('track_id')->all();
    }

    /** Replace membership and the first post's audio authorizations under the native write transaction. */
    public function replace(Discussion $discussion, array $ids): void
    {
        $items = $this->db->table('ext_music_discussion_tracks');
        (clone $items)->where('discussion_id', $discussion->id)->delete();
        $items->insert(array_map(static fn (int $position, string $id) => [
            'discussion_id' => $discussion->id, 'position' => $position, 'track_id' => $id,
        ], array_keys($ids), $ids));

        $post = (int) $discussion->first_post_id;
        $direct = $this->db->table('ext_music_references')->where(['post_id' => $post, 'kind' => 'track'])->pluck('target_id')->all();
        $this->audio->syncPost($post, array_values(array_unique([...$ids, ...$direct])));
    }

    private function visibleTrackRows(User $actor, array $ids): QueryBuilder
    {
        $visible = self::visibleDiscussions($actor)->whereIntegerInRaw('discussions.id', $ids)
            ->select(['discussions.id', 'discussions.title', 'discussions.ext_music_playlist_revision'])->toBase();
        return $this->db->table('ext_music_discussion_tracks as item')
            ->joinSub($visible, 'playlist', 'playlist.id', '=', 'item.discussion_id')
            ->join('ext_music_tracks as track', 'track.id', '=', 'item.track_id')
            ->orderBy('item.discussion_id')->orderBy('item.position');
    }

    public function trackLabels(User $actor, array $ids): array
    {
        $labels = [];
        foreach ($this->visibleTrackRows($actor, $ids)->get(['item.discussion_id', 'track.title', 'track.artist']) as $track) {
            $labels[$track->discussion_id][] = $track->artist === '' ? $track->title : $track->title.' — '.$track->artist;
        }

        return $labels;
    }

    public function read(User $actor, string $id): array
    {
        $rows = $this->visibleTrackRows($actor, [$id])
            ->join('ext_attachments as audio', 'audio.id', '=', 'track.id')
            ->get(['audio.restricted_at', 'audio.trashed_at', 'playlist.title', 'playlist.ext_music_playlist_revision', 'track.id', 'track.title as track_title', 'track.artist']);
        $playlist = $rows->first() ?? throw (new ModelNotFoundException())->setModel(Discussion::class, [$id]);

        return [
            'id' => $id, 'title' => $playlist->title, 'revision' => (int) $playlist->ext_music_playlist_revision,
            'tracks' => $rows->map(fn (object $track) => [
                'id' => $track->id, 'title' => $track->track_title, 'artist' => $track->artist,
                'streamUrl' => $track->restricted_at === null && $track->trashed_at === null ? $this->audio->streamUrl($track->id) : null,
            ])->all(),
        ];
    }
}

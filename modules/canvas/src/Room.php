<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;

final readonly class Room
{
    public function __construct(private Board $boards) {}

    public function find(object $board): ?object
    {
        return $board->session_id === null ? null : $this->boards->table('sessions')
            ->where('id', $board->session_id)->whereNull('ended_at')->first();
    }

    public function seats(object $room): array
    {
        return $this->boards->table('seats')->where('session_id', $room->id)->where('expires_at', '>', Board::now())->where('activity_at', '>', Board::now(-300))
            ->orderBy('joined_at')->orderBy('id')->get()->all();
    }

    public function clean(object $board): ?object
    {
        if (!$room = $this->find($board)) {
            return null;
        }
        $this->boards->table('seats')->where('session_id', $room->id)->where(function ($q) {
            $q->where('expires_at', '<=', Board::now())->orWhere('activity_at', '<=', Board::now(-300));
        })->delete();
        $seats = $this->seats($room);
        if (!$seats) {
            $this->boards->table('sessions')->where('id', $room->id)->update(['ended_at' => Board::now()]);
            $this->boards->table('boards')->where('id', $board->id)->update(['session_id' => null]);
            $board->session_id = null;
            return null;
        }
        if ($this->resolveHost($room, $seats)) {
            $this->boards->table('sessions')->where('id', $room->id)->update(['host_id' => $room->host_id, 'revision' => $room->revision]);
        }
        return $room;
    }

    /** A read sees the same successor that the next locked write will persist. */
    private function resolveHost(object $room, array $seats): bool
    {
        foreach ($seats as $seat) {
            if ((int) $seat->user_id === (int) $room->host_id) return false;
        }
        $room->host_id = $seats[0]->user_id;
        ++$room->revision;
        return true;
    }

    private function restrictedUntil(object $room, User $actor): ?string
    {
        return $this->boards->table('restrictions')->where('session_id', $room->id)->where('user_id', $actor->id)
            ->where('expires_at', '>', Board::now())->value('expires_at');
    }

    public function summary(object $board, User $actor): ?array
    {
        $room = $this->find($board);
        $seats = $room ? $this->seats($room) : [];
        if (!$seats || !$room) {
            return null;
        }
        $this->resolveHost($room, $seats);
        $mine = array_values(array_filter($seats, fn ($s) => (int) $s->user_id === (int) $actor->id))[0] ?? null;
        $until = !$mine && $room->shared && Board::allow($actor, 'draw') ? $this->restrictedUntil($room, $actor) : null;
        return ['id' => $room->id, 'revision' => (int) $room->revision, 'shared' => (bool) $room->shared,
            'open' => (bool) $room->join_open, 'count' => count($seats), 'limit' => Input::decode($board->settings)['maxEditors'],
            'restrictedUntil' => Input::iso($until),
            'host' => (int) $room->host_id === (int) $actor->id, 'seat' => $mine === null ? null : $this->seatView($mine)];
    }

    public function enter(object $board, object $draft, User $actor, array $body, ?string $requested = null): array
    {
        $client = Content::token($body['clientId'] ?? null);
        $settings = Input::decode($board->settings);
        $room = $this->clean($board);
        if ($requested !== null && ($room === null || $requested !== $room->id)) {
            throw new ApiError('session_conflict');
        }
        if ($room?->shared && ($until = $this->restrictedUntil($room, $actor))) {
            throw new ApiError('room_restricted', 403, meta: ['until' => Input::iso($until)]);
        }
        if ($room === null) {
            $mode = Input::option($body['mode'] ?? 'solo', 'mode', ['solo', 'shared']);
            $shared = $mode === 'shared' && $settings['maxEditors'] > 1;
            if ($mode === 'shared' && !$shared) {
                throw new ApiError('seat_limit_reached');
            }
            $id = Board::token();
            $this->boards->table('sessions')->insert(['id' => $id, 'board_id' => $board->id,
                'generation' => $board->generation, 'host_id' => $actor->id, 'shared' => $shared, 'join_open' => $shared]);
            $this->boards->table('boards')->where('id', $board->id)->update(['session_id' => $id]);
            $board->session_id = $id;
            $room = $this->find($board);
        }
        $seats = $this->seats($room);
        foreach ($seats as $seat) {
            if ((int) $seat->user_id === (int) $actor->id) {
                if ($seat->draft_id === $draft->id && $seat->client_id === $client) {
                    return $this->summary($board, $actor);
                }
                throw new ApiError('seat_exists');
            }
        }
        if ($seats && (!$room->join_open || $requested === null)) {
            throw new ApiError('session_conflict');
        }
        if (count($seats) >= $settings['maxEditors']) {
            throw new ApiError('seat_limit_reached');
        }
        $this->boards->table('seats')->insert(['id' => Board::token(), 'session_id' => $room->id, 'user_id' => $actor->id,
            'layer_id' => $draft->layer_id, 'draft_id' => $draft->id, 'client_id' => $client,
            'expires_at' => Board::now(120), 'activity_at' => Board::now(), 'joined_at' => Board::now()]);
        return $this->summary($board, $actor);
    }

    public function seat(object $board, User $actor, array $body, ?string $draft = null): object
    {
        $id = Content::token($body['leaseId'] ?? null);
        $revision = Input::integer($body['leaseRevision'] ?? null, 'leaseRevision');
        $seat = $this->boards->table('seats')->where('id', $id)->where('session_id', $board->session_id)
            ->where('user_id', $actor->id)->where('revision', $revision)->where('expires_at', '>', Board::now())
            ->where('activity_at', '>', Board::now(-300))->when($draft, fn ($q) => $q->where('draft_id', $draft))->first();
        return $seat ?? throw new ApiError('lease_expired');
    }

    public function seatView(object $seat): array
    {
        return ['leaseId' => $seat->id, 'leaseRevision' => (int) $seat->revision, 'draftId' => $seat->draft_id,
            'clientId' => $seat->client_id, 'layerId' => (string) $seat->layer_id, 'expiresAt' => Input::iso($seat->expires_at)];
    }

    public function update(object $board, User $actor, string $id, array $body): array
    {
        $room = $this->clean($board);
        if (!$room || $room->id !== $id || (int) $room->host_id !== (int) $actor->id
            || (int) $room->revision !== Input::integer($body['expectedRevision'] ?? null, 'expectedRevision')) {
            throw new ApiError('session_conflict');
        }
        $open = Input::flag($body['open'] ?? null, 'open');
        if ($open && Input::decode($board->settings)['maxEditors'] < 2) {
            throw new ApiError('seat_limit_reached');
        }
        if ($open && !$room->shared) {
            $this->boards->table('seats')->where('session_id', $id)->increment('revision');
        }
        $this->boards->table('sessions')->where('id', $id)->update(['join_open' => $open,
            'shared' => $open || $room->shared, 'revision' => (int) $room->revision + 1]);
        return $this->summary($board, $actor);
    }

    public function members(object $board, User $actor, string $id, array $query): array
    {
        Input::fields($query, ['cursor']);
        $room = $this->find($board);
        if (!$room?->shared || $room->id !== $id || !($seats = $this->seats($room))) {
            throw new ApiError('session_conflict');
        }
        $this->resolveHost($room, $seats);
        if ((int) $room->host_id !== (int) $actor->id) throw new ApiError('permission_denied', 403);

        $blocked = $this->boards->table('restrictions')->where('session_id', $id)->where('expires_at', '>', Board::now());
        if (isset($query['cursor'])) $blocked->where('lease_id', '>', Content::token($query['cursor']));
        $rows = $blocked->orderBy('lease_id')->limit(21)->get();
        $page = $rows->take(20);
        $peers = array_values(array_filter($seats, fn ($seat) => (int) $seat->user_id !== (int) $actor->id));
        $ids = [...array_column($peers, 'user_id'), ...$page->pluck('user_id')];
        $users = User::query()->whereVisibleTo($actor)->whereIn('id', $ids)->get()->keyBy('id');

        return ['revision' => (int) $room->revision,
            'members' => array_map(static fn ($seat) => ['leaseId' => $seat->id, 'leaseRevision' => (int) $seat->revision,
                'name' => $users[$seat->user_id]->display_name ?? null, 'layerId' => (string) $seat->layer_id], $peers),
            'restrictions' => $page->map(static fn ($r) => ['id' => $r->lease_id, 'name' => $users[$r->user_id]->display_name ?? null,
                'expiresAt' => Input::iso($r->expires_at)])->all(),
            'nextCursor' => $rows->count() > 20 ? $page->last()->lease_id : null];
    }

    /** The board lock also serializes joins, draft saves, media updates and publications. */
    public function moderate(object $board, User $actor, string $id, array $body, ?string $restriction): array
    {
        $fields = $restriction === null ? ['expectedRevision', 'leaseId', 'leaseRevision', 'minutes'] : ['expectedRevision'];
        Input::fields($body, $fields, $fields);
        $room = $this->clean($board);
        if (!$room?->shared || $room->id !== $id
            || (int) $room->revision !== Input::integer($body['expectedRevision'], 'expectedRevision')) {
            throw new ApiError('session_conflict');
        }
        if ((int) $room->host_id !== (int) $actor->id) throw new ApiError('permission_denied', 403);
        $reference = null;
        if ($restriction === null) {
            $minutes = Input::integer($body['minutes'], 'minutes', 0, 60);
            $query = $this->boards->table('seats')->where('session_id', $id)->where('id', Content::token($body['leaseId']))
                ->where('revision', Input::integer($body['leaseRevision'], 'leaseRevision'));
            $userId = $query->value('user_id') ?? throw new ApiError('member_changed');
            if ((int) $userId === (int) $actor->id) throw new ApiError('permission_denied', 403);
            $query->delete();
            if ($minutes > 0) {
                $expiry = Board::now($minutes * 60);
                $this->boards->table('restrictions')->upsert([[
                    'session_id' => $id, 'user_id' => $userId, 'lease_id' => $body['leaseId'], 'expires_at' => $expiry,
                ]], ['session_id', 'user_id'], ['lease_id', 'expires_at']);
                $reference = Input::iso($expiry);
            }
            $action = $minutes ? 'canvas.restrict' : 'canvas.remove';
        } else {
            $query = $this->boards->table('restrictions')->where('session_id', $id)->where('lease_id', $restriction)
                ->where('expires_at', '>', Board::now());
            $userId = $query->value('user_id') ?? throw new ApiError('member_changed');
            $query->delete();
            $action = 'canvas.restore';
        }
        $this->boards->table('sessions')->where('id', $id)->increment('revision');
        Operations::record($this->boards->db, $actor, 'canvas.manage', $action, 'canvas', (string) $board->id,
            userId: (string) $userId, reference: $reference);

        return ['revision' => (int) $room->revision + 1];
    }

    public function changeSeat(object $board, User $actor, string $method, array $route, array $body): ?array
    {
        if ($board->session_id !== $route['session']) {
            throw new ApiError('session_conflict');
        }
        $seat = $this->seat($board, $actor, [...$body, 'leaseId' => $route['seat']]);
        $client = Content::token($body['clientId'] ?? null);
        $takeover = $method === 'PATCH' && ($body['takeOver'] ?? false) === true;
        if (!$takeover && $seat->client_id !== $client) {
            throw new ApiError('lease_expired');
        }
        if ($method === 'DELETE') {
            $draft = $this->boards->draft($board, $seat->draft_id, $actor);
            $this->release($board, $seat->id);
            $this->boards->discardUnchangedDraft($draft);
            return null;
        }
        $patch = ['expires_at' => Board::now(120)];
        if ($takeover) {
            $patch += ['revision' => (int) $seat->revision + 1, 'client_id' => $client, 'activity_at' => Board::now()];
        } elseif (($body['active'] ?? false) === true) {
            $patch['activity_at'] = Board::now();
        }
        $this->boards->table('seats')->where('id', $seat->id)->update($patch);
        return $this->seatView((object) array_replace((array) $seat, $patch));
    }

    public function release(object $board, string $id): void
    {
        $this->boards->table('seats')->where('id', $id)->where('session_id', $board->session_id)->delete();
        $this->clean($board);
    }

    public function snapshot(object $board, array $known = []): array
    {
        $room = $this->find($board);
        $rows = [];
        foreach ($room ? $this->seats($room) : [] as $seat) {
            $draft = $this->boards->table('drafts')->where('id', $seat->draft_id)->first();
            $author = User::query()->find($seat->user_id);
            if (!$draft || !$author || !Board::allow($author, 'draw') || !$author->hasPermission('viewForum')) {
                continue;
            }
            $media = $this->boards->mediaMap($draft->id);
            $saved = $draft->saved_lease === $seat->id && (int) $draft->saved_lease_revision === (int) $seat->revision
                ? (int) $draft->saved_op_seq : 0;
            $cached = $known[$seat->id] ?? null;
            $sendContent = !$cached || $cached[1] !== (int) $seat->revision || $cached[2] !== (int) $draft->media_revision || $cached[3] < $saved;
            $rows[] = ['draftId' => $draft->id, 'layerId' => (string) $draft->layer_id, 'userId' => (string) $seat->user_id,
                'leaseId' => $seat->id, 'leaseRevision' => (int) $seat->revision, 'draftRevision' => (string) $draft->revision,
                'mediaRevision' => (int) $draft->media_revision, 'media' => array_values($media),
                'savedOpSeq' => $saved, ...($sendContent ? ['content' => Content::shared($this->boards->readContent($draft->digest), $media)] : [])];
        }
        return $rows;
    }
}

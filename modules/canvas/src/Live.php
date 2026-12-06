<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Live
{
    public function __construct(private Board $boards, private Room $rooms) {}

    public function ticket(object $board, User $actor, array $body): array
    {
        $streams = array_values(array_unique(array_map(fn ($stream) => Input::option($stream, 'streams', ['ink', 'danmaku']),
            Input::list($body['streams'] ?? null, 'streams', 2))));
        $settings = Input::decode($board->settings);
        if ($streams === [] || array_diff($streams, ['ink', 'danmaku']) || (in_array('danmaku', $streams, true) && !$settings['danmakuEnabled'])) {
            throw new ApiError('stream_unavailable', 403);
        }
        $seat = null;
        if (in_array('ink', $streams, true)) {
            Board::require($actor, 'draw');
            $room = $this->rooms->find($board);
            $seat = $this->rooms->seat($board, $actor, $body);
            if (!$room || !$room->shared || $room->id !== ($body['sessionId'] ?? null) || $seat->client_id !== ($body['clientId'] ?? null)) {
                throw new ApiError('session_conflict');
            }
        }
        $ticket = bin2hex(random_bytes(32));
        $expires = Board::now(30);
        $this->boards->table('tickets')->insert(['digest' => hash('sha256', $ticket), 'expires_at' => $expires,
            'payload' => Input::json(['boardId' => (string) $board->id, 'generation' => (int) $board->generation,
                'periodId' => (string) $board->current_period_id,
                'userId' => (string) ($actor->id ?? 0), 'sessionId' => $seat?->session_id, 'streams' => $streams,
                'leaseId' => $seat?->id, 'leaseRevision' => (int) ($seat->revision ?? 0)])]);
        return ['ticket' => $ticket, 'expiresAt' => Input::iso($expires), 'socketUrl' => '/ext/canvas/live'];
    }

    public function redeem(array $body): array
    {
        $ticket = $body['ticket'] ?? null;
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{64}$/D', $ticket)) {
            throw new ApiError('invalid_ticket', 403);
        }
        return $this->boards->db->transaction(function () use ($ticket) {
            $query = $this->boards->table('tickets')->where('digest', hash('sha256', $ticket));
            $row = $query->lockForUpdate()->first();
            if (!$row || $row->expires_at <= Board::now()) {
                throw new ApiError('invalid_ticket', 403);
            }
            $query->delete();
            return Input::decode($row->payload);
        });
    }

    public function control(array $body): array
    {
        $id = Input::id($body['boardId'] ?? null, 'boardId');
        $board = $this->boards->table('boards')->where('id', $id)->first() ?? throw new ApiError('board_unavailable', 404);
        $settings = Input::decode($board->settings);
        if (!$settings['enabled']) {
            throw new ApiError('board_unavailable', 404);
        }
        $periodId = (string) $board->current_period_id;
        $known = array_column(Input::list($body['known'] ?? [], 'known', 200), null, 0);
        $snapshot = $this->rooms->find($board)?->shared ? $this->rooms->snapshot($board, $known) : [];
        $seats = array_column($snapshot, null, 'leaseId');
        $connections = Input::list($body['connections'] ?? [], 'connections', 200);
        $ids = array_filter(array_unique(array_column($connections, 'userId')));
        $users = $ids === [] ? [] : User::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
        $guest = new \Flarum\User\Guest();
        $allowed = [];
        foreach ($connections as $input) {
            $user = $input['userId'] === '0' ? $guest : ($users[$input['userId']] ?? null);
            if (!$user || !$user->hasPermission('viewForum')) {
                continue;
            }
            if ((int) $board->generation !== $input['generation'] || ($input['periodId'] ?? null) !== $periodId) {
                $allowed[$input['connectionId']] = ['streams' => [], 'refresh' => true];
                continue;
            }
            $streams = [];
            $seat = $seats[$input['leaseId']] ?? null;
            if ($seat && $seat['leaseRevision'] === $input['leaseRevision'] && $seat['userId'] === $input['userId']
                && in_array('ink', $input['streams'], true) && Board::allow($user, 'draw') && $input['sessionId'] === $board->session_id) {
                $streams[] = 'ink';
            }
            if ($settings['danmakuEnabled'] && in_array('danmaku', $input['streams'], true)) {
                $streams[] = 'danmaku';
            }
            $allowed[$input['connectionId']] = ['streams' => $streams];
        }
        $period = $settings['danmakuEnabled'] ? $this->boards->table('periods')->where('board_id', $id)
            ->where('id', $periodId)->first(['last_danmaku_seq', 'danmaku_visibility_revision']) : null;
        $visibilityRevision = (int) ($period?->danmaku_visibility_revision ?? 0);
        $change = null;
        if (($body['knownPeriod'] ?? null) === $periodId && $visibilityRevision > 0
            && ($body['knownVisibilityRevision'] ?? null) === (string) ($visibilityRevision - 1)) {
            $change = $this->boards->table('danmaku_actions')->where('period_id', $periodId)
                ->where('visibility_revision', $visibilityRevision)->first(['seq', 'visibility']);
        }
        return ['boardId' => $id, 'generation' => (int) $board->generation, 'headRevision' => (string) $board->head_revision,
            'visibleRevision' => $board->visible_revision === null ? null : (string) $board->visible_revision,
            'periodId' => $periodId, 'settingsRevision' => (int) $board->settings_revision,
            'danmakuSeq' => (string) ($period?->last_danmaku_seq ?? 0), 'danmakuVisibilityRevision' => (string) $visibilityRevision,
            'danmakuChange' => $change === null ? null : ['seq' => (string) $change->seq, 'visible' => $change->visibility === 'visible'],
            'settings' => array_intersect_key($settings, array_flip(['width', 'height'])),
            'sessionId' => $board->session_id, 'allowed' => (object) $allowed, 'snapshot' => $snapshot];
    }

    public function verify(object $board, object $seat, object $draft, array $body, array $content): void
    {
        $through = Input::integer($body['throughOpSeq'] ?? null, 'throughOpSeq', 0);
        $room = $this->rooms->find($board);
        if (!$room?->shared && $through === 0) {
            return;
        }
        if ($draft->saved_lease === $seat->id && (int) $draft->saved_lease_revision === (int) $seat->revision && $through < $draft->saved_op_seq) {
            throw new ApiError('checkpoint_conflict');
        }
        $receipt = $body['syncReceipt'] ?? '';
        $secret = getenv('EXT_CANVAS_CHECKPOINT_KEY');
        if (!is_string($receipt) || !preg_match('/^(\d{10})\.([a-f0-9]{64})$/D', $receipt, $matches)
            || !$secret || strlen($secret) < 32 || (int) $matches[1] < time() || (int) $matches[1] > time() + 120) {
            throw new ApiError('checkpoint_conflict');
        }
        $digest = Content::checkpointDigest(Content::shared($content, $this->boards->mediaMap($draft->id)));
        $message = Input::json([(string) $board->id, (int) $board->generation, $draft->id, $seat->id, (int) $seat->revision,
            (string) $draft->revision, $through, (int) $draft->media_revision, $digest, (int) $matches[1]]);
        if (!hash_equals(hash_hmac('sha256', $message, $secret), $matches[2])) {
            throw new ApiError('checkpoint_conflict');
        }
    }
}

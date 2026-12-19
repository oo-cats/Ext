<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Closure;
use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\DisplayAmount;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;
use Local\Ext\Common\Operations;
use Local\Ext\Common\RetryBackoff;
use Local\Ext\Posts\PostActivity;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Wallet\Ledger;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class Bounties
{
    public const TABLE = 'ext_bounties';

    public function __construct(private ConnectionInterface $db, private Ledger $ledger, private Policy $policy,
        private LoggerInterface $log) {}

    private function now(): string
    {
        return $this->db->selectOne('SELECT UTC_TIMESTAMP() AS utc_now')->utc_now;
    }

    public function publish(User $actor, array $data, array $fields, Closure $native): Discussion
    {
        Api::authorize($actor);
        Input::fields($fields, ['createRequestId', 'currencyId', 'amount', 'expiresAt', 'criteria'],
            ['createRequestId', 'currencyId', 'amount', 'expiresAt']);
        $request = Input::requestId($fields['createRequestId']);
        $currency = Input::id($fields['currencyId'], 'currencyId');
        $amount = Input::amount($fields['amount'], 'amount');
        $expiresAt = Input::time($fields['expiresAt'], 'expiresAt') ?? Input::bad('expiresAt');
        $criteria = trim(Input::text($fields['criteria'] ?? '', 'criteria', 300, true));
        $tags = $data['relationships']['tags']['data'] ?? [];
        if (!is_array($tags) || $tags === []) {
            Input::bad('relationships/tags', 'bounty_selection_required');
        }
        $tagIds = Rules::tagIds(array_column($tags, 'id'), 'data/relationships/tags');
        sort($tagIds, SORT_STRING);
        $attributes = $data['attributes'];
        $content = Input::text($attributes['content'] ?? null, 'data/attributes/content', 63000);
        $fingerprint = hash('sha256', Input::json([$attributes['extDocumentSelection'], $tagIds, $attributes['title'] ?? null,
            $content, $currency, $amount, $expiresAt, $criteria]));
        $byRequest = $this->db->table(self::TABLE)->where(['sponsor_user_id' => $actor->id, 'create_request_id' => $request]);

        if ($existing = (clone $byRequest)->first()) {
            return $this->replay($actor, $existing, $fingerprint);
        }

        // Align with post activity's sender lock before acquiring currency and account locks.
        $this->db->table('users')->where('id', $actor->id)->lockForUpdate()->first()
            ?? throw new ApiError('authentication_required', 401);
        if ($existing = (clone $byRequest)->lockForUpdate()->first()) {
            return $this->replay($actor, $existing, $fingerprint);
        }
        Api::authorize($actor, 'bounty.create');
        $actor->assertCan('startDiscussion');
        $this->policy->check($actor, $currency, $amount, $tagIds);
        $opened = $this->now();
        $deadline = str_replace('T', ' ', substr($expiresAt, 0, -1));
        $latest = gmdate('Y-m-d H:i:s', strtotime($opened.' UTC') + Policy::MAX_DAYS * 86400);
        if ($deadline <= $opened || $deadline > $latest) {
            Input::bad('expiresAt', 'bounty_deadline_out_of_range');
        }
        $id = (string) $this->db->table(self::TABLE)->insertGetId([
            'sponsor_user_id' => $actor->id, 'create_request_id' => $request, 'create_fingerprint' => $fingerprint,
            'currency_id' => $currency, 'amount_minor' => $amount, 'criteria' => $criteria === '' ? null : $criteria,
        ]);
        $hold = $this->ledger->transfer($actor, 'bounty:'.$id.':hold', $currency, Ledger::user($actor->id),
            Ledger::bounty($id), $amount, 'bounty', $id, 'bounty_hold');

        $discussion = $native();
        $firstPost = $discussion->firstPost;
        if (!$firstPost instanceof CommentPost || !$this->available($discussion) || !$this->available($firstPost)) {
            throw new ApiError('bounty_requires_immediate_publication');
        }
        $this->db->table(self::TABLE)->where('id', $id)->update([
            'discussion_id' => $discussion->id, 'hold_transaction_id' => $hold,
            'opened_at' => $opened, 'award_until' => $deadline, 'next_run_at' => $deadline,
        ]);

        return $discussion;
    }

    private function replay(User $actor, object $row, string $fingerprint): Discussion
    {
        if (!hash_equals($row->create_fingerprint, $fingerprint)) {
            throw new ApiError('idempotency_conflict');
        }
        // The request row may have just become visible after waiting on the sponsor lock.
        return Discussion::query()->whereVisibleTo($actor)->sharedLock()->find($row->discussion_id)
            ?? throw new ApiError('bounty_publication_unavailable', 404);
    }

    public function receipt(User $actor, string $request): array
    {
        $row = $this->db->table(self::TABLE)->where(['sponsor_user_id' => $actor->id, 'create_request_id' => $request])->first()
            ?? throw new ApiError('bounty_not_found', 404);
        $discussion = Discussion::query()->whereVisibleTo($actor)->find($row->discussion_id);

        return ['status' => $row->status, 'discussionId' => $discussion ? (string) $discussion->id : null,
            'slug' => $discussion ? (string) $discussion->id : null, 'holdTransactionId' => (string) $row->hold_transaction_id];
    }

    private function available(object $model): bool
    {
        return $model->hidden_at === null && ($model->getAttribute('is_approved') === null || $model->is_approved);
    }

    private function viewQuery(): object
    {
        return $this->db->table(self::TABLE)->join('ext_currencies', 'ext_currencies.id', '=', 'ext_bounties.currency_id')
            ->select('ext_bounties.*', 'ext_currencies.name as currency_name', 'ext_currencies.scale as currency_scale');
    }

    private function row(string $id): object
    {
        return $this->viewQuery()->where('ext_bounties.id', $id)->first() ?? throw new ApiError('bounty_not_found', 404);
    }

    private function discussion(User $actor, object $row): Discussion
    {
        return Discussion::query()->whereVisibleTo($actor)->find($row->discussion_id) ?? throw new ApiError('bounty_not_found', 404);
    }

    public function detail(User $actor, string $id): array
    {
        $actor->assertCan('viewForum');
        $row = $this->row($id);

        return $this->project($actor, $row, $this->discussion($actor, $row), gmdate('Y-m-d H:i:s'));
    }

    /** A pending answer must be visible to its sponsor, from another member and submitted before the deadline. */
    private static function visibleRows(Builder $rows, User $actor, string $filter): Builder
    {
        $posts = CommentPost::query()->whereVisibleTo($actor)
            ->where('posts.type', CommentPost::$type)->whereNull('posts.hidden_at');
        $discussions = Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->whereIn('discussions.first_post_id', (clone $posts)->select('posts.id'));
        $rows->whereIn('ext_bounties.discussion_id', $discussions->select('discussions.id'));
        if ($filter === 'todo' || $filter === 'mine') $rows->where('sponsor_user_id', $actor->id);
        if ($filter === 'participated' || $filter === 'todo') {
            $posts->where('posts.number', '>', 1)
                ->whereColumn('posts.discussion_id', 'ext_bounties.discussion_id')
                ->where('posts.user_id', $filter === 'todo' ? '!=' : '=', $actor->id);
            if ($filter === 'todo') $posts->whereColumn('posts.created_at', '<', 'ext_bounties.award_until');
            $rows->whereExists($posts->selectRaw('1')->toBase());
        }
        if ($filter === 'todo' || $filter === 'soon') {
            $rows->where('ext_bounties.status', 'open')->whereRaw('award_until > UTC_TIMESTAMP()');
            if ($filter === 'soon') $rows->whereRaw('award_until <= UTC_TIMESTAMP() + INTERVAL 1 DAY');
        }
        return $rows;
    }

    public function inbox(User $actor, array $query, \Local\Ext\Common\Tokens $tokens): array
    {
        Api::authorize($actor);
        Input::fields($query, ['filter', 'limit', 'cursor']);
        $filter = Input::option($query['filter'] ?? 'todo', 'filter', ['todo', 'mine', 'participated', 'soon']);
        $now = $this->now();
        $rows = self::visibleRows($this->viewQuery(), $actor, $filter)
            ->join('discussions as d', 'd.id', '=', 'ext_bounties.discussion_id')->addSelect('d.title');
        [$page, $next] = $tokens->page($rows, $query, 'bounty-member:'.$actor->id,
            in_array($filter, ['mine', 'participated'], true), 'ext_bounties.id', 'award_until');
        return [$page->map(fn ($r) => array_replace($this->project($actor, $r, null, $now, true),
            ['discussionId' => (string) $r->discussion_id, 'title' => $r->title]))->all(), $next];
    }

    public static function deadlineVisible(User $actor, int|string $bountyId): bool
    {
        if ($actor->isGuest() || !$actor->can('viewForum')) return false;
        return self::visibleRows($actor->getConnection()->table(self::TABLE), $actor, 'todo')
            ->where('id', $bountyId)->whereRaw('award_until <= UTC_TIMESTAMP() + INTERVAL 1 DAY')->exists();
    }

    public function remind(int $limit, ?int $onlyId = null): void
    {
        $ids = $this->db->table(self::TABLE)->where('status', 'open')->whereNull('reminded_at')
            ->when($onlyId !== null, fn ($q) => $q->where('id', $onlyId))
            ->whereRaw('award_until > UTC_TIMESTAMP() AND award_until <= UTC_TIMESTAMP() + INTERVAL 1 DAY')
            ->whereExists(static fn ($q) => $q->from('posts')->selectRaw('1')
                ->whereColumn('posts.discussion_id', 'ext_bounties.discussion_id')
                ->whereColumn('posts.user_id', '!=', 'ext_bounties.sponsor_user_id')
                ->whereColumn('posts.created_at', '<', 'ext_bounties.award_until')
                ->where('posts.number', '>', 1)->where('type', 'comment')->whereNull('hidden_at'))
            ->orderBy('award_until')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->db->transaction(function () use ($id): void {
                $row = $this->locked((string) $id);
                if ($row->status !== 'open' || $row->reminded_at) return;
                $owner = User::find($row->sponsor_user_id);
                if ($owner && self::deadlineVisible($owner, $id)) {
                    MemberNotices::record($this->db, $owner->id, 'bountyDue', (string) $id, [
                        'title' => '悬赏即将截止，请查看待采纳的回答', 'route' => 'ext.todo', 'routeParams' => ['box' => 'todo'],
                    ]);
                }
                $this->db->table(self::TABLE)->where('id', $id)->update(['reminded_at' => $this->now()]);
            }, 3);
        }
    }

    /** The native endpoint has already scoped the discussion collection for the viewer. */
    public function decorate(User $actor, iterable $discussions, bool $listing): void
    {
        $matches = [];
        foreach ($discussions as $discussion) {
            if ($discussion instanceof Discussion && $discussion->ext_document_type === BountyDocument::TYPE) {
                $matches[$discussion->id] = $discussion;
            }
        }
        if ($matches === []) {
            return;
        }
        $rows = $this->viewQuery()->whereIn('ext_bounties.discussion_id', array_keys($matches))->get();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $discussion = $matches[$row->discussion_id];
            $discussion->setAttribute('ext_bounty', $this->project($actor, $row, $discussion, $now, $listing));
        }
    }

    public function project(User $actor, object $row, ?Discussion $discussion, string $now, bool $listing = false): array
    {
        $phase = $row->status;
        if ($phase === 'open') {
            $phase = $now < $row->award_until ? 'collecting' : 'refundPending';
        }
        $summary = ['id' => (string) $row->id, 'discussionId' => $discussion ? (string) $discussion->id : null,
            'currency' => ['id' => (string) $row->currency_id, 'name' => $row->currency_name, 'scale' => (int) $row->currency_scale],
            'amount' => (string) $row->amount_minor, 'status' => $row->status, 'phase' => $phase,
            'expiresAt' => Input::iso($row->award_until),
            'revision' => (int) $row->revision, 'serverNow' => Input::iso($now)];
        if ($listing) {
            return $summary;
        }
        $owner = !$actor->isGuest() && $actor->id === (int) $row->sponsor_user_id;
        $winner = null;
        if ($discussion && $row->winner_post_id !== null) {
            $winner = $this->replies($actor, $discussion)->where('posts.id', $row->winner_post_id)->first();
        }

        return $summary + ['criteria' => $row->criteria, 'winner' => $winner ? ['id' => (string) $winner->id,
            'number' => (int) $winner->number] : null, 'canAward' => $owner && $discussion
                && $this->available($discussion) && $phase === 'collecting'];
    }

    private function replies(User $actor, Discussion $discussion): object
    {
        return CommentPost::query()->where('posts.discussion_id', $discussion->id)->where('posts.type', CommentPost::$type)
            ->whereNull('posts.hidden_at')->whereVisibleToInDiscussion($actor, $discussion);
    }

    private function locked(string $id): object
    {
        return $this->db->table(self::TABLE)->where('id', $id)->lockForUpdate()->first()
            ?? throw new ApiError('bounty_not_found', 404);
    }

    public function award(User $actor, string $id, array $body): array
    {
        Api::authorize($actor);
        Input::fields($body, ['replyId', 'expectedRevision', 'replyContentHash'], ['replyId', 'expectedRevision', 'replyContentHash']);
        $replyId = Input::id($body['replyId'], 'replyId');
        $revision = Input::integer($body['expectedRevision'], 'expectedRevision');
        $hash = Input::text($body['replyContentHash'], 'replyContentHash', 64);
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            Input::bad('replyContentHash');
        }
        $initial = $this->row($id);
        $this->discussion($actor, $initial);
        $transaction = $this->db->transaction(function () use ($actor, $id, $initial, $replyId, $revision, $hash): string {
            $discussion = Discussion::query()->whereVisibleTo($actor)->lockForUpdate()->find($initial->discussion_id)
                ?? throw new ApiError('bounty_not_found', 404);
            $row = $this->locked($id);
            if ($actor->id !== (int) $row->sponsor_user_id) {
                throw new ApiError('permission_denied', 403);
            }
            if ($row->status === 'awarded' && (string) $row->winner_post_id === $replyId) {
                return (string) $row->close_transaction_id;
            }
            if ($row->status !== 'open' || !$this->available($discussion) || $row->revision !== $revision) {
                throw new ApiError('bounty_closed');
            }
            $reply = $this->replies($actor, $discussion)->where('posts.id', $replyId)->lockForUpdate()->first()
                ?? throw new ApiError('bounty_reply_unavailable', 404);
            $now = $this->now();
            if ($now >= $row->award_until) {
                throw new ApiError('bounty_closed');
            }
            if ((int) $reply->number <= 1 || !$reply->user_id || (int) $reply->user_id === $actor->id
                || !$this->available($reply) || $reply->created_at->format('Y-m-d H:i:s') >= $row->award_until) {
                Input::bad('replyId', 'bounty_reply_ineligible');
            }
            if (!hash_equals(PostActivity::contentHash($reply), $hash)) {
                throw new ApiError('reply_changed');
            }
            $recipient = $reply->user ?? throw new ApiError('bounty_reply_unavailable', 404);
            $payment = $this->ledger->awardBounty($actor, $id, (string) $row->hold_transaction_id, (string) $recipient->id);
            $this->close($row, $actor, $payment, $now, 'awarded', 'awarded', null, [
                'winner_post_id' => $reply->id, 'winner_user_id' => $recipient->id, 'winner_content_hash' => $hash,
            ]);
            $amount = '+'.DisplayAmount::format((string) $row->amount_minor, (int) $initial->currency_scale).' '.$initial->currency_name;
            MemberNotices::record($this->db, $recipient->id, 'bounty', $id, [
                'title' => $amount.' · 悬赏到账',
                'route' => 'ext.wallet', 'routeParams' => ['transactionId' => $payment],
                'bountyId' => $id, 'postId' => (string) $reply->id, 'sponsorId' => (string) $actor->id,
                'amount' => $amount,
            ]);

            return $payment;
        }, 3);

        return $this->detail($actor, $id) + ['transactionId' => $transaction];
    }

    private function close(object $row, User $actor, string $payment, string $now, string $status, string $reason,
        ?string $note, array $extras = []): void
    {
        if ($row->reminded_at !== null) {
            $notice = $this->db->table(MemberNotices::TABLE)->where([
                'kind' => 'bountyDue', 'user_id' => $row->sponsor_user_id, 'notice_key' => (string) $row->id,
            ])->lockForUpdate()->first();
            if ($notice) MemberNotices::withdraw($this->db, $notice);
        }
        $this->db->table(self::TABLE)->where('id', $row->id)->update($extras + [
            'status' => $status, 'revision' => $row->revision + 1, 'close_transaction_id' => $payment,
            'closed_at' => $now, 'closed_by' => $actor->id, 'close_reason' => $reason, 'close_note' => $note,
            'next_run_at' => null, 'last_error_code' => null,
        ]);
    }

    private function refund(User $actor, object $row, string $now, string $reason, ?string $note = null): void
    {
        $payment = $this->ledger->reverse($actor, (string) $row->hold_transaction_id, 'bounty', (string) $row->id);
        $this->close($row, $actor, $payment, $now, 'refunded', $reason, $note);
        if (!$actor->isGuest()) {
            Operations::record($this->db, $actor, 'bounty.manage', $reason === 'expired' ? 'bounty.retry' : 'bounty.cancel',
                'bounty', (string) $row->id, userId: (string) $row->sponsor_user_id, reference: $payment);
        }
    }

    /** Called inside the discussion mutation transaction with the discussion already locked. */
    public function moderate(User $actor, Discussion $discussion, string $reason): void
    {
        if ($discussion->ext_document_type !== BountyDocument::TYPE) {
            return;
        }
        $row = $this->db->table(self::TABLE)->where('discussion_id', $discussion->id)->lockForUpdate()->first();
        if ($row && $row->status === 'open') {
            if (!$actor->hasPermission('local-ext.bounty.manage')) {
                throw new ApiError('bounty_must_close_before_removing', 409);
            }
            $this->refund($actor, $row, $this->now(), $reason);
        }
    }

    public function admin(User $actor, string $id, bool $retry, int $revision, ?string $note): array
    {
        $initial = $this->row($id);
        $this->db->transaction(function () use ($actor, $id, $initial, $retry, $revision, $note): void {
            Discussion::query()->lockForUpdate()->find($initial->discussion_id);
            $row = $this->locked($id);
            if ($row->status === 'refunded') {
                return;
            }
            $now = $this->now();
            if ($row->status !== 'open' || $row->revision !== $revision
                || ($retry && ($row->last_error_code === null || $now < $row->award_until))) {
                throw new ApiError('bounty_closed');
            }
            $this->refund($actor, $row, $now, $retry ? 'expired' : 'moderator_cancelled', $note);
        }, 3);

        return $this->adminView($actor, $this->row($id), Discussion::query()->whereVisibleTo($actor)->find($initial->discussion_id));
    }

    public function adminRows(User $actor, array $query, \Local\Ext\Common\Tokens $tokens): array
    {
        $status = Input::option($query['status'] ?? 'open', 'status', ['open', 'awarded', 'refunded', 'refund_error']);
        $rows = $this->viewQuery()->where('ext_bounties.status', $status === 'refund_error' ? 'open' : $status);
        if ($status === 'refund_error') {
            $rows->whereNotNull('ext_bounties.last_error_code');
        }
        [$page, $next] = $tokens->page($rows, $query, 'bounties-admin:'.$actor->id, true, 'ext_bounties.id');
        $discussions = Discussion::query()->whereVisibleTo($actor)->whereIn('id', $page->pluck('discussion_id')->all())->get()->keyBy('id');
        return [$page->map(fn ($row) => $this->adminView($actor, $row, $discussions->get($row->discussion_id)))->all(), $next];
    }

    private function adminView(User $actor, object $row, ?Discussion $discussion): array
    {
        return $this->project($actor, $row, $discussion, gmdate('Y-m-d H:i:s'), true) + [
            'title' => $discussion?->title, 'nextRunAt' => Input::iso($row->next_run_at), 'lastErrorCode' => $row->last_error_code,
            'closeReason' => $row->close_reason, 'closeNote' => $row->close_note,
            'closeTransactionId' => $row->close_transaction_id === null ? null : (string) $row->close_transaction_id,
            'canCancel' => $row->status === 'open', 'canRetry' => $row->status === 'open' && $row->last_error_code !== null,
        ];
    }

    public function work(int $limit): array
    {
        $now = $this->now();
        $rows = $this->db->table(self::TABLE)->where('status', 'open')->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')->orderBy('id')->limit($limit)->get(['id', 'discussion_id', 'attempts', 'next_run_at']);
        $paid = $failed = 0;
        foreach ($rows as $candidate) {
            try {
                $paid += (int) $this->db->transaction(function () use ($candidate): bool {
                    Discussion::query()->lockForUpdate()->find($candidate->discussion_id);
                    $row = $this->locked((string) $candidate->id);
                    $now = $this->now();
                    if ($row->status !== 'open' || $row->next_run_at === null || $row->next_run_at > $now || $row->award_until > $now) {
                        return false;
                    }
                    $this->refund(new Guest(), $row, $now, 'expired');
                    return true;
                }, 3);
            } catch (Throwable $error) {
                ['attempts' => $attempts, 'nextRunAt' => $nextRunAt] = RetryBackoff::afterFailure((int) $candidate->attempts, true, time());
                $reason = $error instanceof ApiError ? $error->reason : 'refund_retry';
                $failed += $this->db->table(self::TABLE)->where('id', $candidate->id)->where('status', 'open')
                    ->where('next_run_at', $candidate->next_run_at)->where('attempts', $candidate->attempts)->update([
                        'attempts' => $attempts, 'last_error_code' => $reason,
                        'next_run_at' => $nextRunAt,
                    ]);
                $this->log->warning('Bounty refund attempt failed', ['bountyId' => (string) $candidate->id, 'error' => $reason]);
            }
        }

        return ['refunded' => $paid, 'failed' => $failed];
    }
}

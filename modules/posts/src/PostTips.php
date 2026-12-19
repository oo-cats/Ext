<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\PostRechecks;
use Local\Ext\Tasks\Rechecks;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wallet\Ledger;

final readonly class PostTips
{
    public function __construct(private ConnectionInterface $db, private PostActivity $activity, private Ledger $ledger, private Rechecks $rechecks) {}

    public function send(User $actor, string $id, array $input): array
    {
        Api::authorize($actor);
        Input::fields($input, ['requestId', 'currencyId', 'amount', 'reason'], ['requestId', 'currencyId', 'amount']);
        $request = Input::requestId($input['requestId']);
        $currency = Input::id($input['currencyId'], 'currencyId');
        $amount = Input::amount($input['amount'], 'amount');
        $reason = trim(Input::text($input['reason'] ?? '', 'reason', 1000, true));

        return $this->db->transaction(function () use ($actor, $id, $request, $currency, $amount, $reason): array {
            $this->db->table('users')->where('id', $actor->id)->lockForUpdate()->first() ?? throw new ApiError('authentication_required', 401);
            $tips = $this->db->table('ext_post_tips');
            $key = ['sender_id' => $actor->id, 'request_id' => $request];
            if ($existing = (clone $tips)->where($key)->first()) {
                if ([(string) $existing->post_id, (string) $existing->currency_id, (int) $existing->amount, $existing->reason] !== [$id, $currency, $amount, $reason]) {
                    throw new ApiError('idempotency_conflict');
                }

                return [self::receipt($existing), false];
            }
            $post = $this->activity->find($actor, $id, true);
            if (!PostActivity::allowed($actor, $post, 'tip')) {
                throw new ApiError('cannot_tip_post', 403);
            }
            $recipient = (string) $post->user_id;
            $row = $key + ['post_id' => $id, 'recipient_id' => $recipient, 'currency_id' => $currency,
                'amount' => $amount, 'reason' => $reason, 'created_at' => gmdate('Y-m-d H:i:s')];
            $row['id'] = (string) $tips->insertGetId($row);
            $row['transaction_id'] = $this->ledger->transfer($actor, 'post-tip:'.$row['id'], $currency,
                Ledger::user($actor->id), Ledger::user($recipient), $amount, 'post_tip', $row['id'], 'tip');
            $tips->where('id', $row['id'])->update(['transaction_id' => $row['transaction_id']]);
            $this->activity->storeMetrics($id, ['tip_count' => (int) ($this->activity->metrics($id)->tip_count ?? 0) + 1]);

            $this->rechecks->notify(PostRechecks::SOURCE, PostRechecks::SENT_TIP, (string) $actor->id, Input::iso($row['created_at']), observe: true);
            return [self::receipt((object) $row), true];
        }, 3);
    }

    public static function targets(User $actor, array $ids): array
    {
        return \Flarum\Post\Post::query()->whereVisibleTo($actor)
            ->join('ext_post_tips as t', 'posts.id', '=', 't.post_id')
            ->whereIn('t.id', $ids)->whereNull('posts.hidden_at')
            ->where(static fn ($q) => $q->where('t.sender_id', $actor->id)->orWhere('t.recipient_id', $actor->id))
            ->get(['t.id as tip_id', 'posts.discussion_id', 'posts.number'])
            ->mapWithKeys(static fn ($p) => [$p->tip_id => ['discussionId' => (string) $p->discussion_id, 'number' => (int) $p->number]])->all();
    }

    private static function receipt(object $row): array
    {
        return ['id' => (string) $row->id, 'postId' => (string) $row->post_id, 'recipientId' => (string) $row->recipient_id,
            'currencyId' => (string) $row->currency_id, 'amount' => (string) $row->amount, 'reason' => $row->reason,
            'transactionId' => (string) $row->transaction_id, 'createdAt' => Input::iso($row->created_at)];
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\User\Guest;
use Flarum\User\User;
use Local\Ext\Common\Operations;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\PostRechecks;
use Local\Ext\Tasks\Rechecks;
use Illuminate\Database\QueryException;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RetryBackoff;
use Local\Ext\Wallet\Ledger;

final readonly class Rewards
{
    public function __construct(private ConnectionInterface $db, private Ledger $ledger, private Rechecks $rechecks) {}

    public function work(int $limit): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $due = $this->db->table('ext_invitations')->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')->orderBy('id')->limit($limit)
            ->get(['id', 'inviter_id', 'invitee_id', 'confirmed_at', 'attempts', 'next_run_at']);
        $result = ['confirmed' => 0, 'paid' => 0, 'deferred' => 0, 'blocked' => 0];
        foreach ($due as $candidate) {
            $outcome = null;
            try {
                if ($candidate->confirmed_at === null) {
                    [$state, $payment] = $this->confirm($candidate, $now);
                    if ($state === 'deferred') {
                        ++$result['deferred'];
                    } elseif ($state === 'confirmed') {
                        ++$result['confirmed'];
                    }
                    if ($payment === null) {
                        continue;
                    }
                    $candidate = $payment;
                }
                if ($this->pay($candidate, $now)) {
                    ++$result['paid'];
                }
            } catch (ApiError $failure) {
                $outcome = $this->reschedule($candidate, $failure->reason, false);
            } catch (QueryException $failure) {
                if (!in_array((int) ($failure->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $failure;
                }
                $outcome = $this->reschedule($candidate, 'transaction_retry', true);
            }
            if ($outcome !== null) {
                ++$result[$outcome];
            }
        }

        return $result;
    }

    /** @return array{string, ?object} */
    private function confirm(object $candidate, string $now): array
    {
        return $this->db->transaction(function () use ($candidate, $now): array {
            $user = $candidate->invitee_id === null ? null : $this->db->table('users')->where('id', $candidate->invitee_id)
                ->lockForUpdate()->first(['is_email_confirmed']);
            $query = $this->db->table('ext_invitations')->where('id', $candidate->id);
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || $row->confirmed_at !== null || $row->next_run_at === null || $row->next_run_at > $now) {
                return ['unchanged', null];
            }
            if ($row->invitee_id === null || $user === null) {
                $query->update(['next_run_at' => null, 'reward_status' => $row->reward_status === 'none' ? 'none' : 'skipped',
                    'last_error' => 'invitee_deleted']);

                return ['unchanged', null];
            }
            if (!$user->is_email_confirmed) {
                $age = time() - strtotime($row->redeemed_at.' UTC');
                $delay = $age < 3600 ? 900 : ($age < 86400 ? 3600 : 21600);
                $query->update(['next_run_at' => gmdate('Y-m-d H:i:s', time() + $delay)]);

                return ['deferred', null];
            }
            $pending = $row->reward_status === 'waiting';
            $confirmed = $row->activated_at ?? $now;
            $changes = ['confirmed_at' => $confirmed, 'reward_status' => $pending ? 'pending' : 'none',
                'next_run_at' => $pending ? $now : null, 'attempts' => 0, 'last_error' => null];
            $query->update($changes);
            if ($row->activated_at === null && $row->inviter_id !== null) {
                $this->rechecks->notify(PostRechecks::SOURCE, PostRechecks::INVITE_CONFIRMED, (string) $row->inviter_id, Input::iso($confirmed), observe: $confirmed === $now);
            }

            return ['confirmed', $pending ? (object) array_replace((array) $row, $changes) : null];
        }, 3);
    }

    private function pay(object $candidate, string $now): bool
    {
        return $this->db->transaction(function () use ($candidate, $now): bool {
            $ids = array_values(array_filter([$candidate->inviter_id, $candidate->invitee_id]));
            sort($ids, SORT_NUMERIC);
            $users = [];
            foreach ($ids as $id) {
                if ($this->db->table('users')->where('id', $id)->lockForUpdate()->first(['id'])) {
                    $users[$id] = true;
                }
            }
            $query = $this->db->table('ext_invitations')->where('id', $candidate->id);
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || $row->reward_status !== 'pending' || $row->next_run_at === null || $row->next_run_at > $now) {
                return false;
            }
            $transfers = [];
            $amounts = ['inviter' => '0', 'invitee' => '0'];
            foreach (array_keys($amounts) as $role) {
                $id = $row->{$role.'_id'};
                $amount = (int) $row->{$role.'_amount'};
                if ($amount > 0 && isset($users[$id])) {
                    $amounts[$role] = (string) $amount;
                    $transfers[] = ['currencyId' => (string) $row->reward_currency_id, 'from' => 'system:issue',
                        'to' => Ledger::user($id), 'amount' => $amount];
                }
            }
            $transaction = $transfers === [] ? null : $this->ledger->grant(new Guest(), 'invitation.reward:'.$row->id,
                $transfers, 'invitation', (string) $row->id);
            $query->update(['reward_status' => $transaction === null ? 'skipped' : 'paid', 'reward_transaction_id' => $transaction,
                'reward_result' => Input::json($amounts), 'next_run_at' => null, 'last_error' => null]);

            return $transaction !== null;
        }, 3);
    }

    private function reschedule(object $candidate, string $reason, bool $retry): ?string
    {
        $query = $this->db->table('ext_invitations')->where('id', $candidate->id)
            ->where('next_run_at', $candidate->next_run_at)->where('attempts', $candidate->attempts);
        if ($candidate->confirmed_at === null) {
            return $query->whereNull('confirmed_at')->update(['next_run_at' => gmdate('Y-m-d H:i:s', time() + 60)])
                ? 'deferred' : null;
        }
        ['attempts' => $attempts, 'nextRunAt' => $nextRunAt] = RetryBackoff::afterFailure((int) $candidate->attempts, $retry, time());
        $scheduled = $nextRunAt !== null;
        $updated = $query->where('reward_status', 'pending')->update(['attempts' => $attempts, 'last_error' => $reason,
            'reward_status' => $scheduled ? 'pending' : 'blocked', 'next_run_at' => $nextRunAt]);

        return $updated ? ($scheduled ? 'deferred' : 'blocked') : null;
    }

    public function retry(User $actor, string $id): array
    {
        return $this->db->transaction(function () use ($actor, $id): array {
            $query = $this->db->table('ext_invitations')->where('id', $id);
            $row = (clone $query)->lockForUpdate()->first(['reward_status', 'next_run_at']);
            if ($row === null) {
                throw new ApiError('invitation_not_found', 404);
            }
            if ($row->reward_status === 'blocked') {
                $row->reward_status = 'pending';
                $row->next_run_at = gmdate('Y-m-d H:i:s');
                $query->update(['reward_status' => $row->reward_status, 'next_run_at' => $row->next_run_at, 'attempts' => 0]);
                Operations::record($this->db, $actor, 'invitations.retry', 'invitations.retry', 'invitation', $id);
            } elseif (!in_array($row->reward_status, ['pending', 'paid'], true)) {
                throw new ApiError('reward_retry_unavailable', 409);
            }

            return ['id' => $id, 'rewardStatus' => $row->reward_status, 'nextRunAt' => Input::iso($row->next_run_at)];
        }, 3);
    }
}

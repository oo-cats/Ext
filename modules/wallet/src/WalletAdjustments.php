<?php

declare(strict_types=1);

namespace Local\Ext\Wallet;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;

final readonly class WalletAdjustments
{
    private const TABLE = 'ext_wallet_adjustments';
    private const REJECTIONS = ['currency_changed', 'currency_unavailable', 'balance_changed', 'insufficient_funds',
        'amount_out_of_range', 'already_reversed'];

    public function __construct(private ConnectionInterface $db, private Ledger $ledger) {}

    public function show(User $actor, string $id): array
    {
        $row = $this->db->table(self::TABLE)->find($id) ?? throw new ApiError('adjustment_not_found', 404);
        $reversed = $row->transaction_id !== null && $this->db->table('ext_ledger_transactions')
            ->where('reversal_of', $row->transaction_id)->exists();

        return self::view($actor, $row, $reversed);
    }

    /** @return array{array, bool} */
    public function submit(User $actor, ?string $originalId, array $body): array
    {
        $required = ['requestId', 'expectedBalance', 'reason'];
        if ($originalId === null) {
            $required = [...$required, 'userId', 'currencyId', 'direction', 'amount', 'expectedRevision'];
        } else {
            Api::authorize($actor, 'wallet.reverseAdjustment');
        }
        Input::fields($body, [...$required, 'note'], $required);
        if (array_key_exists('note', $body)) {
            Api::authorize($actor, 'wallet.notes');
        }
        $key = ['actor_id' => $actor->id, 'operation' => $originalId === null ? 'adjustment' : 'reversal',
            'request_id' => Input::requestId($body['requestId'])];
        $input = [
            'original_adjustment_id' => $originalId,
            'expected_balance' => Input::amount($body['expectedBalance'], 'expectedBalance', true),
            'reason' => trim(Input::text($body['reason'], 'reason', 200)),
            'note' => trim(Input::text($body['note'] ?? '', 'note', 500, true)),
        ];
        if ($input['note'] === '') {
            $input['note'] = null;
        }
        if ($originalId === null) {
            $input += [
                'user_id' => Input::id($body['userId'], 'userId'),
                'currency_id' => Input::id($body['currencyId'], 'currencyId'),
                'direction' => Input::option($body['direction'], 'direction', ['credit', 'debit']),
                'amount' => Input::amount($body['amount'], 'amount'),
                'expected_revision' => Input::integer($body['expectedRevision'], 'expectedRevision'),
            ];
        }
        $fingerprint = hash('sha256', Input::json($input));

        [$row, $created] = $this->db->transaction(function () use ($actor, $originalId, $key, $input, $fingerprint): array {
            $table = $this->db->table(self::TABLE);
            $original = null;
            if ($originalId !== null) {
                $original = (clone $table)->where('id', $originalId)->lockForUpdate()->first()
                    ?? throw new ApiError('adjustment_not_found', 404);
                if ($original->operation !== 'adjustment' || $original->status !== 'posted') {
                    throw new ApiError('reversal_unavailable');
                }
                $input += ['user_id' => (string) $original->user_id, 'currency_id' => (string) $original->currency_id,
                    'direction' => $original->direction === 'credit' ? 'debit' : 'credit',
                    'amount' => (int) $original->amount, 'expected_revision' => (int) $original->expected_revision];
            }
            Api::authorize($actor, 'wallet.'.$input['direction']);
            if ((string) $actor->id === $input['user_id']) {
                throw new ApiError('self_adjustment', 403);
            }

            // Replay a completed request before testing conditions that may have changed since it was posted.
            $created = $table->insertOrIgnore($key + $input + ['fingerprint' => $fingerprint,
                'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')]);
            $row = (clone $table)->where($key)->lockForUpdate()->first();
            if (!$row || !hash_equals($row->fingerprint, $fingerprint)) {
                throw new ApiError('idempotency_conflict');
            }
            if (!$created) {
                return [$row, false];
            }

            $id = (string) $row->id;
            $userId = $input['user_id'];
            $balance = $input['expected_balance'];
            $delta = $input['direction'] === 'credit' ? $input['amount'] : -$input['amount'];
            if (!$this->db->table('users')->where('id', $userId)->sharedLock()->first(['id'])) {
                throw new ApiError('user_not_found', 404);
            }
            try {
                if ($original !== null) {
                    if ((clone $table)->where(['original_adjustment_id' => $originalId, 'status' => 'posted'])->lockForUpdate()->first(['id'])) {
                        throw new ApiError('already_reversed');
                    }
                    $transaction = $this->ledger->reverse($actor, (string) $original->transaction_id, 'wallet_reversal', $id, $balance);
                } else {
                    $transaction = $this->ledger->adjust($actor, $id, $userId, $input['currency_id'], $delta, $balance, $input['expected_revision']);
                }
                $changes = ['status' => 'posted', 'transaction_id' => $transaction, 'balance_after' => $balance + $delta];
            } catch (ApiError $error) {
                // Ledger::post has rolled its own savepoint back. Keep only deterministic business rejections.
                if (!in_array($error->reason, self::REJECTIONS, true)) {
                    throw $error;
                }
                $changes = ['status' => 'rejected', 'failure_code' => $error->reason];
            }
            $table->where('id', $row->id)->update($changes);
            Operations::record($this->db, $actor, 'wallet.audit', 'wallet.'.($original ? 'reversal' : $input['direction']),
                'wallet_adjustment', $id, $changes['status'] === 'posted' ? 'success' : 'rejected', $userId,
                $changes['transaction_id'] ?? $changes['failure_code']);

            return [(object) array_replace((array) $row, $changes), true];
        }, 3);

        if ($row->status === 'rejected') {
            throw new ApiError($row->failure_code, 409, meta: ['adjustmentId' => (string) $row->id]);
        }

        return [self::view($actor, $row), $created];
    }

    public static function view(User $actor, object $row, bool $reversed = false): array
    {
        $canReverse = !$reversed && $row->operation === 'adjustment' && $row->status === 'posted'
            && (int) $actor->id !== (int) $row->user_id && $actor->hasPermission('local-ext.wallet.reverseAdjustment')
            && $actor->hasPermission('local-ext.wallet.'.($row->direction === 'credit' ? 'debit' : 'credit'));

        return ['id' => (string) $row->id, 'actorId' => (string) $row->actor_id,
            'userId' => (string) $row->user_id, 'currencyId' => (string) $row->currency_id,
            'amount' => (string) $row->amount, 'direction' => $row->direction,
            'reason' => $row->reason, 'status' => $row->status, 'failureCode' => $row->failure_code,
            'createdAt' => Input::iso($row->created_at), 'canReverse' => $canReverse,
            'transactionId' => $row->transaction_id === null ? null : (string) $row->transaction_id,
            'balanceAfter' => $row->balance_after === null ? null : (string) $row->balance_after,
            'originalAdjustmentId' => $row->original_adjustment_id === null ? null : (string) $row->original_adjustment_id,
            ...($actor->hasPermission('local-ext.wallet.notes') ? ['note' => $row->note] : [])];
    }
}

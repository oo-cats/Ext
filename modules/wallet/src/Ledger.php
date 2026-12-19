<?php

declare(strict_types=1);

namespace Local\Ext\Wallet;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\DisplayAmount;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;

final readonly class Ledger
{
    public function __construct(private ConnectionInterface $db) {}

    public static function user(string|int $id): string
    {
        return 'user:'.$id;
    }

    public static function bounty(string|int $id): string
    {
        return 'bounty:'.$id;
    }

    public function currency(string|int $id): object
    {
        return $this->db->table('ext_currencies')->where('id', $id)->first()
            ?? throw new ApiError('currency_not_found', 404);
    }

    public function enabledCurrencyIds(array $ids): array
    {
        return $ids === [] ? [] : $this->db->table('ext_currencies')->whereIn('id', $ids)
            ->where('enabled', true)->pluck('id')->all();
    }

    public function currencyMetadata(array $ids): object
    {
        $ids = array_unique(array_filter($ids, static fn ($id) => is_string($id) || is_int($id)));
        if ($ids === []) {
            return (object) [];
        }
        $rows = $this->db->table('ext_currencies')->whereIn('id', $ids)->get(['id', 'code', 'name', 'scale']);

        return (object) $rows->mapWithKeys(static fn ($row) => [(string) $row->id => [
            'id' => (string) $row->id, 'code' => $row->code, 'name' => $row->name, 'scale' => (int) $row->scale,
        ]])->all();
    }

    public function pricingCurrencies(): array
    {
        return $this->db->table('ext_currencies')->orderBy('name')->orderBy('id')->get(['id', 'code', 'name', 'scale', 'enabled'])
            ->map(static fn ($row) => ['id' => (string) $row->id, 'code' => $row->code, 'name' => $row->name,
                'scale' => (int) $row->scale, 'enabled' => (bool) $row->enabled])->all();
    }

    public function balance(string $currency, string $account): int
    {
        return (int) $this->db->table('ext_wallet_accounts')
            ->where(['currency_id' => $currency, 'account_key' => $account])->value('amount');
    }

    public function transfer(User $actor, string $operationKey, string $currency, string $from, string $to, int $amount,
        string $sourceKind, string $sourceId, string $kind = 'transfer'): string
    {
        return $this->grant($actor, $operationKey, [['currencyId' => $currency, 'from' => $from, 'to' => $to, 'amount' => $amount]],
            $sourceKind, $sourceId, $kind);
    }

    /** @param list<array{currencyId: string, from: string, to: string, amount: int}> $transfers */
    public function grant(User $actor, string $operationKey, array $transfers, string $sourceKind, string $sourceId, string $kind = 'grant'): string
    {
        $movements = [];
        foreach ($transfers as $transfer) {
            ['currencyId' => $currency, 'from' => $from, 'to' => $to, 'amount' => $amount] = $transfer;
            if ($amount < 1 || $from === $to) {
                throw new ApiError('invalid_transfer', 422);
            }
            $movements[$currency][$from] = $this->add($movements[$currency][$from] ?? 0, -$amount);
            $movements[$currency][$to] = $this->add($movements[$currency][$to] ?? 0, $amount);
        }

        return $this->post($actor, $operationKey, $movements, $sourceKind, $sourceId, $kind);
    }

    public function awardBounty(User $actor, string $bountyId, string $holdTransactionId, string $recipientId): string
    {
        $bountyId = Input::id($bountyId, 'bountyId');
        $recipientId = Input::id($recipientId, 'recipientId');
        if ($actor->isGuest() || (string) $actor->id === $recipientId) {
            throw new ApiError('invalid_transfer', 422);
        }
        $sponsor = self::user($actor->id);
        $recipient = self::user($recipientId);
        $escrow = self::bounty($bountyId);

        $transactions = $this->db->table('ext_ledger_transactions');
        $hold = (clone $transactions)->where(['id' => $holdTransactionId, 'operation_key' => $escrow.':hold',
            'source_kind' => 'bounty', 'source_id' => $bountyId, 'kind' => 'bounty_hold', 'actor_id' => $actor->id])
            ->whereNull('reversal_of')->first(['id']);
        if ($hold === null || (clone $transactions)->where('reversal_of', $hold->id)->exists()) {
            throw new ApiError('bounty_hold_unavailable');
        }

        $lines = $this->db->table('ext_ledger_lines')->where('transaction_id', $hold->id)
            ->get(['currency_id', 'account_key', 'amount']);
        $accounts = $lines->keyBy('account_key');
        $debit = $accounts->get($sponsor);
        $credit = $accounts->get($escrow);
        $amount = (int) ($credit->amount ?? 0);
        if ($lines->count() !== 2 || $debit === null || $amount <= 0 || (int) $debit->amount !== -$amount
            || (string) $debit->currency_id !== (string) $credit->currency_id) {
            throw new ApiError('bounty_hold_unavailable');
        }

        // The hold fixes the currency, amount, and debit account even when the currency is later disabled.
        return $this->post($actor, $escrow.':award', [(string) $credit->currency_id => [$escrow => -$amount, $recipient => $amount]],
            'bounty', $bountyId, 'bounty_award', releasesBountyHold: true);
    }

    public function adjust(User $actor, string $adjustmentId, string $userId, string $currency, int $delta,
        int $expectedBalance, int $expectedRevision): string
    {
        $system = $delta > 0 ? 'system:issue' : 'system:sink';

        return $this->post($actor, 'wallet.adjustment:'.$adjustmentId, [$currency => [$system => -$delta, self::user($userId) => $delta]],
            'wallet_adjustment', $adjustmentId, 'transfer', expectedBalance: $expectedBalance, expectedRevision: $expectedRevision);
    }

    public function reverse(User $actor, string $original, string $sourceKind, string $sourceId, ?int $expectedBalance = null): string
    {
        $record = $this->db->table('ext_ledger_transactions')->where('id', $original)->first();
        if ($record === null || $record->reversal_of !== null) {
            throw new ApiError('refund_unavailable');
        }
        $movements = [];
        foreach ($this->db->table('ext_ledger_lines')->where('transaction_id', $original)->get() as $line) {
            $movements[$line->currency_id][$line->account_key] = -(int) $line->amount;
        }

        return $this->post($actor, 'reverse:'.$original, $movements, $sourceKind, $sourceId, 'reverse', $original, expectedBalance: $expectedBalance);
    }

    private function post(User $actor, string $operation, array $movements, string $sourceKind, string $sourceId,
        string $kind, ?string $reversal = null, bool $releasesBountyHold = false,
        ?int $expectedBalance = null, ?int $expectedRevision = null): string
    {
        ksort($movements, SORT_NUMERIC);
        foreach ($movements as &$accounts) {
            $accounts = array_filter($accounts);
            ksort($accounts, SORT_STRING);
        }
        unset($accounts);
        $movements = array_filter($movements);
        if ($movements === []) {
            throw new ApiError('invalid_transfer', 422);
        }
        $fingerprint = hash('sha256', Input::json([$kind, $sourceKind, $sourceId, $reversal, $movements]));

        return $this->db->transaction(function () use ($actor, $operation, $movements, $sourceKind, $sourceId, $kind, $reversal, $fingerprint,
            $releasesBountyHold, $expectedBalance, $expectedRevision): string {
            $now = gmdate('Y-m-d H:i:s');
            $inserted = $this->db->table('ext_ledger_transactions')->insertOrIgnore([
                'operation_key' => $operation, 'actor_id' => $actor->id, 'kind' => $kind,
                'source_kind' => $sourceKind, 'source_id' => $sourceId, 'reversal_of' => $reversal,
                'posted_at' => $now, 'fingerprint' => $fingerprint,
            ]);
            $transaction = $this->db->table('ext_ledger_transactions')->where('operation_key', $operation)->lockForUpdate()->first();
            if ($transaction === null || !hash_equals($transaction->fingerprint, $fingerprint)) {
                throw new ApiError('idempotency_conflict');
            }
            if (!$inserted) {
                return (string) $transaction->id;
            }

            $currencies = [];
            foreach (array_keys($movements) as $currency) {
                $row = $this->db->table('ext_currencies')->where('id', $currency);
                $posted = (clone $row)->value('posted');
                $current = $posted ? (clone $row)->sharedLock()->first() : (clone $row)->lockForUpdate()->first();
                if ($current === null || (!$current->enabled && $reversal === null && !$releasesBountyHold)) {
                    throw new ApiError('currency_unavailable');
                }
                if ($expectedRevision !== null && (int) $current->revision !== $expectedRevision) {
                    throw new ApiError('currency_changed');
                }
                if (!$current->posted) {
                    $row->update(['posted' => true]);
                }
                $currencies[$currency] = $current;
            }

            $lines = [];
            foreach ($movements as $currency => $accounts) {
                foreach ($accounts as $account => $amount) {
                    if (!in_array($account, ['system:issue', 'system:sink'], true)) {
                        $key = ['currency_id' => $currency, 'account_key' => $account];
                        $this->db->table('ext_wallet_accounts')->insertOrIgnore($key + ['amount' => 0]);
                        $row = $this->db->table('ext_wallet_accounts')->where($key);
                        $before = (int) (clone $row)->lockForUpdate()->value('amount');
                        if ($expectedBalance !== null && $before !== $expectedBalance) {
                            throw new ApiError('balance_changed');
                        }
                        $balance = $this->add($before, $amount);
                        if ($balance < 0) {
                            throw new ApiError('insufficient_funds');
                        }
                        $row->update(['amount' => $balance]);
                    }
                    $lines[] = ['transaction_id' => $transaction->id, 'line_no' => count($lines) + 1,
                        'currency_id' => $currency, 'account_key' => $account, 'amount' => $amount, 'posted_at' => $now];
                }
            }
            $this->db->table('ext_ledger_lines')->insert($lines);
            $this->recordNotices($actor, (string) $transaction->id, $sourceKind, $kind, $movements, $currencies);

            return (string) $transaction->id;
        }, 3);
    }

    private function recordNotices(User $actor, string $transaction, string $source, string $kind, array $movements, array $currencies): void
    {
        $name = match ($source) {
            'wallet_adjustment' => '人工调整',
            'wallet_reversal' => '人工冲正',
            'shop_order' => '商城入账',
            'shop_refund' => '商城退款',
            'post_tip' => '收到打赏',
            'invitation' => '邀请注册奖励',
            'task_claim' => '任务奖励支出',
            'achievement_award' => '成就奖励支出',
            'bounty' => $kind === 'reverse' ? '悬赏退回' : null,
            default => null,
        };
        if ($name === null) {
            return;
        }

        $amounts = [];
        foreach ($movements as $id => $accounts) {
            $currency = $currencies[$id];
            foreach ($accounts as $account => $amount) {
                if (!preg_match('/^user:([1-9][0-9]*)$/D', $account, $member) || $member[1] === (string) $actor->id
                    || ($amount > 0 && in_array($source, ['task_claim', 'achievement_award'], true))) {
                    continue;
                }
                $display = DisplayAmount::format((string) $amount, (int) $currency->scale);
                $amounts[$member[1]][] = ($amount > 0 ? '+' : '').$display.' '.$currency->name;
            }
        }
        if ($amounts === []) {
            return;
        }
        $recipients = $this->db->table('users')->whereIn('id', array_keys($amounts))->orderBy('id')->sharedLock()->pluck('id');
        foreach ($recipients as $recipient) {
            MemberNotices::record($this->db, $recipient, 'wallet', 'transaction:'.$transaction, [
                'title' => implode('，', $amounts[$recipient]).' · '.$name,
                'route' => 'ext.wallet', 'routeParams' => ['transactionId' => $transaction],
            ]);
        }
    }

    private function add(int $left, int $right): int
    {
        $result = $left + $right;
        if (!is_int($result) || $result === PHP_INT_MIN) {
            throw new ApiError('amount_out_of_range', 422);
        }

        return $result;
    }
}

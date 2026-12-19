<?php

declare(strict_types=1);

namespace Local\Ext\Wallet;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;
use Local\Ext\Common\Tokens;
use Local\Ext\Tasks\ActivityReceipts;

final readonly class WalletQueries
{
    private const SOURCES = ['task_claim', 'achievement_award', 'shop_order', 'shop_refund', 'post_tip', 'invitation',
        'bounty', 'wallet_adjustment', 'wallet_reversal'];

    public function __construct(private ConnectionInterface $db, private Tokens $tokens, private Ledger $ledger) {}

    public function permissions(User $actor, string $userId): array
    {
        $user = $this->db->table('users')->where('id', $userId)->first(['username']) ?? throw new ApiError('user_not_found', 404);
        $other = (string) $actor->id !== $userId;

        return ['user' => ['id' => $userId, 'username' => $user->username],
            'canCredit' => $other && $actor->hasPermission('local-ext.wallet.credit'),
            'canDebit' => $other && $actor->hasPermission('local-ext.wallet.debit'),
            'canReverse' => $other && $actor->hasPermission('local-ext.wallet.reverseAdjustment'),
            'canNote' => $actor->hasPermission('local-ext.wallet.notes')];
    }

    public function balances(string $userId, ?string $currency): array
    {
        $balances = $this->db->table('ext_wallet_accounts')->where('account_key', Ledger::user($userId))
            ->when($currency, fn ($q) => $q->where('currency_id', $currency))->pluck('amount', 'currency_id');
        $currencies = $this->db->table('ext_currencies')->when($currency, fn ($q) => $q->where('id', $currency))
            ->where(fn ($q) => $q->where('enabled', true)->orWhereIn('id', $balances->keys()->all()))->orderBy('id')->get();

        return $currencies->map(fn ($row) => ['currency' => self::currency($row),
            'amount' => (string) $balances->get($row->id, 0)])->all();
    }

    public static function currency(object $row): array
    {
        return ['id' => (string) $row->id, 'code' => $row->code, 'name' => $row->name, 'scale' => (int) $row->scale,
            'enabled' => (bool) $row->enabled, 'revision' => (int) $row->revision];
    }

    public function metadata(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            foreach ($item['movements'] as $movement) {
                $ids[$movement['currencyId']] = $movement['currencyId'];
            }
        }

        return ['currencies' => $this->ledger->currencyMetadata(array_values($ids))];
    }

    public function detail(?string $userId, string $id, ?User $auditor): array
    {
        $lines = $this->db->table('ext_ledger_lines');
        if ($auditor !== null && $userId === null) {
            $lines->where('account_key', 'like', 'user:%');
        } else {
            $lines->where('account_key', Ledger::user($userId));
        }

        return $this->transactions($userId, $lines, [$id], $auditor)[0] ?? throw new ApiError('transaction_not_found', 404);
    }

    public function page(string $userId, array $query, ?User $auditor): array
    {
        $lines = $this->db->table('ext_ledger_lines')->where('account_key', Ledger::user($userId));
        if (isset($query['currencyId'])) {
            $lines->where('currency_id', Input::id($query['currencyId'], 'currencyId'));
        }
        $page = (clone $lines)->select('transaction_id', 'posted_at')->distinct();
        if (isset($query['direction'])) {
            $income = Input::option($query['direction'], 'direction', ['income', 'expense']) === 'income';
            $page->where('amount', $income ? '>' : '<', 0);
        }
        if (isset($query['sourceKind'])) {
            $source = Input::option($query['sourceKind'], 'sourceKind', self::SOURCES);
            $page->whereIn('transaction_id', $this->db->table('ext_ledger_transactions')->select('id')->where('source_kind', $source));
        }
        Operations::filterPeriod($page, 'posted_at', $query);
        $scope = $auditor === null ? 'wallet:'.$userId : 'wallet-audit:'.$auditor->id.':'.$userId;
        [$rows, $next] = $this->tokens->page($page, $query, $scope, true, 'transaction_id', 'posted_at');

        return [$this->transactions($userId, $lines, $rows->pluck('transaction_id')->all(), $auditor), $next];
    }

    private function transactions(?string $userId, Builder $lines, array $ids, ?User $auditor): array
    {
        if ($ids === []) {
            return [];
        }
        $movements = $lines->whereIn('transaction_id', $ids)->orderBy('line_no')->get()->groupBy('transaction_id');
        if ($movements->isEmpty()) {
            return [];
        }
        $transactions = $this->db->table('ext_ledger_transactions as ledger')
            ->leftJoin('ext_ledger_transactions as purchase', 'purchase.id', '=', 'ledger.reversal_of')
            ->leftJoin('ext_ledger_transactions as reversal', 'reversal.reversal_of', '=', 'ledger.id')
            ->whereIn('ledger.id', $movements->keys()->all())
            ->get(['ledger.*', 'purchase.actor_id as original_actor_id', 'reversal.id as reversed_by'])->keyBy('id');

        $manual = $transactions->whereIn('source_kind', ['wallet_adjustment', 'wallet_reversal'])->keys()->all();
        $adjustments = $manual === [] ? [] : $this->db->table('ext_wallet_adjustments')
            ->whereIn('transaction_id', $manual)->get($auditor ? ['*'] : ['transaction_id', 'reason'])->keyBy('transaction_id')->all();

        $items = [];
        foreach ($ids as $id) {
            $row = $transactions->get($id);
            if ($row === null) {
                continue;
            }
            $receipt = $adjustments[$id] ?? null;
            $adjustment = $receipt === null ? null : ($auditor
                ? WalletAdjustments::view($auditor, $receipt, $row->reversed_by !== null)
                : ['reason' => $receipt->reason]);
            $items[] = ['id' => (string) $row->id, 'kind' => $row->kind,
                'source' => $this->source($row, $userId, $auditor), 'adjustment' => $adjustment,
                'postedAt' => Input::iso($row->posted_at),
                'reversalOf' => $row->reversal_of === null ? null : (string) $row->reversal_of,
                'reversedBy' => $row->reversed_by === null ? null : (string) $row->reversed_by,
                'movements' => $movements[$row->id]->map(static fn ($line) => [
                    'currencyId' => (string) $line->currency_id, 'amount' => (string) $line->amount,
                    ...($auditor ? ['userId' => substr($line->account_key, 5)] : []),
                ])->values()->all()];
        }

        return $items;
    }

    /** Resolve once per source type on this page. The auditor has separate visibility rules. */
    public function withLinks(User $actor, array $items): array
    {
        $groups = [];
        foreach ($items as $index => $item) {
            $source = $item['source'];
            if (isset($source['id'])) $groups[$source['kind']][$index] = $source['id'];
        }
        foreach ($groups as $kind => $ids) {
            $targets = match ($kind) {
                'task_claim', 'achievement_award' => (new ActivityReceipts($this->db))->targets((string) $actor->id, $kind, $ids),
                'post_tip' => \Local\Ext\Posts\PostTips::targets($actor, $ids),
                'invitation' => resolve(\Local\Ext\Invitations\Invitations::class)->orderLinks((int) $actor->id, $ids),
                default => [],
            };
            foreach ($ids as $index => $id) $items[$index]['source'] += $targets[$id] ?? [];
        }

        return $items;
    }

    private function source(object $row, ?string $userId, ?User $auditor): ?array
    {
        $kind = $row->source_kind;
        if (!in_array($kind, self::SOURCES, true)) {
            return null;
        }
        $source = ['kind' => $kind, 'id' => $row->source_id];
        if ($auditor !== null) {
            $allowed = match ($kind) {
                'shop_order', 'shop_refund' => $auditor->hasPermission('local-ext.shop.orders.view') || $auditor->hasPermission('local-ext.shop.refund'),
                'invitation' => $auditor->hasPermission('local-ext.invitations.view'),
                'task_claim' => $auditor->hasPermission('local-ext.tasks.manage'),
                'achievement_award' => $auditor->hasPermission('local-ext.achievements.award'),
                'bounty' => $auditor->hasPermission('local-ext.bounty.manage'),
                'wallet_adjustment', 'wallet_reversal' => true,
                default => false,
            };

            return $allowed ? $source : ['kind' => $kind];
        }
        $buyerId = match ($kind) {
            'shop_order' => $row->actor_id,
            'shop_refund' => $row->original_actor_id,
            default => null,
        };
        if ($buyerId !== null && (string) $buyerId === $userId) {
            $source['orderId'] = $row->source_id;
        }

        return $source;
    }
}

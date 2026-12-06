<?php

declare(strict_types=1);

namespace Local\Ext\Wallet;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final class WalletApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens, private readonly Ledger $ledger) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        if ($route['resource'] === 'currencies') {
            self::authorize($actor, 'wallet.manage');

            return $this->currencies($actor, $method, $route['id'] ?? null, $query, $body);
        }

        self::authorize($actor);
        $account = Ledger::user($actor->id);
        $currency = isset($query['currencyId']) ? Input::id($query['currencyId'], 'currencyId') : null;
        if ($route['resource'] === 'balances') {
            Input::fields($query, ['currencyId']);
            $balances = $this->db->table('ext_wallet_accounts')->where('account_key', $account)->pluck('amount', 'currency_id');
            $currencies = $this->db->table('ext_currencies')->when($currency, fn ($q) => $q->where('id', $currency))
                ->where(fn ($q) => $q->where('enabled', true)->orWhereIn('id', $balances->keys()->all()))->orderBy('id')->get();

            return $this->response($currencies->map(fn ($row) => ['currency' => $this->view($row),
                'amount' => (string) $balances->get($row->id, 0)])->all());
        }

        $lines = $this->db->table('ext_ledger_lines')->where('account_key', $account);
        if (isset($route['id'])) {
            Input::fields($query, []);
            $id = Input::id($route['id'], 'id');
            $item = $this->transactions($actor, $lines, [$id])[0] ?? throw new ApiError('transaction_not_found', 404);

            return $this->response($item, meta: ['currencies' => $this->ledger->currencyMetadata(array_column($item['movements'], 'currencyId'))]);
        }

        Input::fields($query, ['currencyId', 'limit', 'cursor']);
        $lines->when($currency, fn ($q) => $q->where('currency_id', $currency));
        [$rows, $next] = $this->tokens->page((clone $lines)->select('transaction_id', 'posted_at')->distinct(), $query,
            'wallet:'.$actor->id, true, 'transaction_id', 'posted_at');

        return $this->response($this->transactions($actor, $lines, $rows->pluck('transaction_id')->all()), meta: ['nextCursor' => $next]);
    }

    private function transactions(User $actor, Builder $lines, array $ids): array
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
            ->whereIn('ledger.id', $movements->keys()->all())->get(['ledger.*', 'purchase.actor_id as original_actor_id'])->keyBy('id');

        $items = [];
        foreach ($ids as $id) {
            $row = $transactions->get($id);
            if ($row === null) {
                continue;
            }
            $source = in_array($row->source_kind, ['task_claim', 'achievement_award', 'shop_order', 'shop_refund', 'post_tip', 'invitation', 'bounty'], true)
                ? ['kind' => $row->source_kind, 'id' => $row->source_id] : null;
            $buyerId = match ($row->source_kind) {
                'shop_order' => $row->actor_id,
                'shop_refund' => $row->original_actor_id,
                default => null,
            };
            if ($buyerId !== null && (int) $buyerId === (int) $actor->id) {
                $source['orderId'] = $row->source_id;
            }

            $items[] = ['id' => (string) $row->id, 'kind' => $row->kind,
                'source' => $source,
                'postedAt' => Input::iso($row->posted_at), 'reversalOf' => $row->reversal_of === null ? null : (string) $row->reversal_of,
                'movements' => $movements[$row->id]->map(static fn ($line) => ['currencyId' => (string) $line->currency_id,
                    'amount' => (string) $line->amount])->values()->all()];
        }

        return $items;
    }

    private function currencies(User $actor, string $method, ?string $id, array $query, array $body): JsonResponse
    {
        $table = $this->db->table('ext_currencies');
        if ($method === 'GET') {
            Input::fields($query, ['limit', 'cursor', 'enabled']);
            if (isset($query['enabled'])) {
                $table->where('enabled', Input::option($query['enabled'], 'enabled', ['true', 'false']) === 'true');
            }
            [$rows, $next] = $this->tokens->page($table, $query, 'currencies:'.$actor->id);

            return $this->response($rows->map($this->view(...))->all(), meta: ['nextCursor' => $next]);
        }
        if ($method === 'POST') {
            Input::fields($body, ['code', 'name', 'scale', 'enabled'], ['code', 'name', 'scale']);
            $code = Input::text($body['code'], 'code', 24);
            if (!preg_match('/^[A-Z][A-Z0-9_-]{0,23}$/D', $code)) {
                Input::bad('code');
            }
            if (!$table->insertOrIgnore(['code' => $code, 'name' => Input::text($body['name'], 'name', 80),
                'scale' => Input::integer($body['scale'], 'scale', 0, 8), 'enabled' => Input::flag($body['enabled'] ?? true, 'enabled')])) {
                throw new ApiError('currency_code_exists');
            }

            return $this->response($this->view($table->where('code', $code)->first()), 201);
        }

        Input::fields($body, ['expectedRevision', 'name', 'scale', 'enabled'], ['expectedRevision']);
        return $this->db->transaction(function () use ($table, $id, $body): JsonResponse {
            $table->where('id', Input::id($id, 'id'));
            $row = (clone $table)->lockForUpdate()->first() ?? throw new ApiError('currency_not_found', 404);
            if ((int) $row->revision !== Input::integer($body['expectedRevision'], 'expectedRevision')) {
                throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $row->revision]);
            }
            $scale = array_key_exists('scale', $body) ? Input::integer($body['scale'], 'scale', 0, 8) : (int) $row->scale;
            if ($row->posted && $scale !== (int) $row->scale) {
                throw new ApiError('currency_scale_locked');
            }
            $table->update(['scale' => $scale, 'revision' => $row->revision + 1,
                'name' => array_key_exists('name', $body) ? Input::text($body['name'], 'name', 80) : $row->name,
                'enabled' => array_key_exists('enabled', $body) ? Input::flag($body['enabled'], 'enabled') : $row->enabled]);

            return $this->response($this->view($table->first()));
        }, 3);
    }

    private function view(object $row): array
    {
        return ['id' => (string) $row->id, 'code' => $row->code, 'name' => $row->name, 'scale' => (int) $row->scale,
            'enabled' => (bool) $row->enabled, 'revision' => (int) $row->revision];
    }
}

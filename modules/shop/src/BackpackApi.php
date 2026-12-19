<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Style\Styles;
use Local\Ext\Style\StyleProduct;
use Local\Ext\Style\PostThemeProduct;
use Local\Ext\Tasks\ActivityReceipts;
use Local\Ext\Wallet\Ledger;

final class BackpackApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens,
        private readonly Orders $orders, private readonly Inventory $inventory, private readonly Ledger $ledger,
        private readonly ActivityReceipts $activities) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        if (isset($route['id'])) return $this->sources($actor, Input::id($route['id'], 'id'), $query);
        Input::fields($query, ['kind', 'q', 'order', 'item', 'cursor', 'limit']);
        $kind = Input::option($query['kind'] ?? 'all', 'kind', ['all', 'showcase', 'invitation', 'other']);
        $search = trim(Input::text($query['q'] ?? '', 'q', 100, true));
        $order = isset($query['order']) ? Input::id($query['order'], 'order') : null;
        $source = isset($query['item']) ? Input::id($query['item'], 'item') : null;

        // Rights are grouped by identity. Invitations and other individually delivered products keep their own order.
        $rights = $kind === 'invitation' ? null : $this->rights($actor, $order, $source);
        $individual = $kind === 'showcase' || $source ? null : $this->individual($actor, $order);
        if (!$rights && !$individual) return $this->response([], meta: ['nextCursor' => null, 'currencies' => []]);
        $combined = $rights && $individual ? $rights->unionAll($individual) : ($rights ?? $individual);
        $list = $this->db->query()->fromSub($combined, 'items');
        if ($search !== '') $list->whereRaw('INSTR(LOWER(name), LOWER(?)) > 0', [$search]);
        if ($kind === 'showcase') $list->where('type_key', StyleProduct::TYPE);
        if ($kind === 'invitation') $list->where('type_key', 'invitation.code');
        if ($kind === 'other') $list->whereNotIn('type_key', [StyleProduct::TYPE, PostThemeProduct::TYPE, 'invitation.code']);
        [$page, $next] = $this->tokens->page($list, $query, 'items:'.$actor->id, true, 'id', 'acquired');

        $ids = $page->whereNull('entitlement_id')->pluck('order_id');
        $orders = $ids->isEmpty() ? [] : $this->orders->project($this->db->table('ext_shop_orders')
            ->where('buyer_id', $actor->id)->where('status', 'completed')->whereIn('id', $ids)->get());
        $available = array_column($orders, null, 'id');
        $items = $currencies = [];
        $now = gmdate('Y-m-d H:i:s');
        $this->extendRenewals($page, $now);
        foreach ($page as $row) {
            if ($row->entitlement_id === null) {
                if ($entry = $available[$row->order_id] ?? null) {
                    $currencies[] = $entry['currencyId'];
                    $items[] = $entry;
                }
                continue;
            }
            $id = (string) $row->entitlement_id;
            $active = $row->starts_at <= $now && ($row->expires_at === null || $row->expires_at > $now);
            $items[] = ['id' => 'right-'.$id, 'entitlementId' => $id, 'sourceCount' => (int) $row->source_count,
                'orderId' => $row->order_id === null ? null : (string) $row->order_id, 'active' => $active,
                'product' => ['typeKey' => $row->type_key, 'typeVersion' => (int) $row->type_version, 'name' => $row->name],
                'delivery' => ['startsAt' => Input::iso($row->starts_at), 'expiresAt' => Input::iso($row->expires_at),
                    'styleVersionId' => $row->style_id]];
        }
        $items = $this->inventory->project($actor, $items);
        foreach ($items as $item) {
            $currencies[] = $item['delivery']['invitation']['reward']['currencyId'] ?? null;
        }

        return $this->response($items, meta: ['nextCursor' => $next, 'currencies' => $this->ledger->currencyMetadata($currencies)]);
    }

    /** Show one continuous validity period, stopping at any gap left by a refund. */
    private function extendRenewals(iterable $page, string $now): void
    {
        $current = [];
        foreach ($page as $row) {
            if ($row->source_count > 1 && $row->expires_at !== null && $row->expires_at > $now) {
                $current[$row->entitlement_id] = $row;
            }
        }
        if (!$current) return;

        $intervals = $this->db->table('ext_shop_entitlements as r')
            ->join('ext_shop_entitlements as t', static fn ($join) => $join->on('r.user_id', '=', 't.user_id')
                ->on('r.entitlement_key', '=', 't.entitlement_key')->on('r.variant', '=', 't.variant'))
            ->whereIn('r.id', array_keys($current))->whereNull('t.revoked_at')->where('t.expires_at', '>', $now)
            ->select('r.id', 't.starts_at', 't.expires_at')->orderBy('t.starts_at')->cursor();
        foreach ($intervals as $interval) {
            $row = $current[$interval->id];
            if ($interval->starts_at <= $row->expires_at) $row->expires_at = max($row->expires_at, $interval->expires_at);
        }
    }

    private function rights(User $actor, ?string $order, ?string $source): Builder
    {
        $rows = $this->db->table('ext_shop_entitlements')->where('user_id', $actor->id)->whereNull('revoked_at')
            ->groupBy('entitlement_key', 'variant')
            ->selectRaw('COUNT(*) AS source_count, MAX(starts_at) AS acquired,
                COALESCE(MAX(IF(starts_at <= UTC_TIMESTAMP() AND expires_at IS NULL, id, NULL)),
                MAX(IF(starts_at <= UTC_TIMESTAMP() AND expires_at > UTC_TIMESTAMP(), id, NULL)),
                MIN(IF(starts_at > UTC_TIMESTAMP(), id, NULL)), MAX(id)) AS representative');
        if ($order) $rows->havingRaw('MAX(order_id = ?) = 1', [$order]);
        if ($source) $rows->havingRaw('MAX(id = ?) = 1', [$source]);
        $q = $this->db->query()->fromSub($rows, 'rights')
            ->join('ext_shop_entitlements as e', 'e.id', '=', 'rights.representative')
            ->leftJoin('ext_shop_grants as g', 'g.entitlement_id', '=', 'e.id')
            ->leftJoin('ext_shop_orders as o', 'o.id', '=', 'e.order_id');
        $wrap = $q->getGrammar()->wrap(...);
        $member = "JSON_EXTRACT({$wrap('o.receipt')}, CONCAT('$.delivery.items[', {$wrap('e.item_no')} - 1, ']'))";
        $field = static fn ($key) => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT($member, '$.$key')), ".$wrap('o.snapshot->product->'.$key).')';

        return $q->selectRaw("CONCAT('r', {$wrap('e.id')}) AS id, {$wrap('rights.acquired')} AS acquired,
            COALESCE({$wrap('g.name')}, {$field('name')}) AS name, COALESCE({$wrap('g.type_key')}, {$field('typeKey')}) AS type_key,
            COALESCE({$wrap('g.type_version')}, {$field('typeVersion')}) AS type_version,
            {$wrap('e.id')} AS entitlement_id, {$wrap('e.order_id')} AS order_id, {$wrap('rights.source_count')} AS source_count,
            {$wrap('e.starts_at')} AS starts_at, {$wrap('e.expires_at')} AS expires_at,
            IF({$wrap('e.entitlement_key')} = ?, {$wrap('e.variant')}, NULL) as style_id", [Styles::RIGHT]);
    }

    private function individual(User $actor, ?string $order): Builder
    {
        return $this->db->table('ext_shop_orders as o')->where('o.buyer_id', $actor->id)->where('o.status', 'completed')
            ->when($order, static fn ($q) => $q->where('o.id', $order))
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ext_shop_entitlements as e')->whereColumn('e.order_id', 'o.id'))
            ->selectRaw("CONCAT('o', ".$this->db->getQueryGrammar()->wrap('o.id').') as id')
            ->addSelect('o.completed_at as acquired', 'o.snapshot->product->name as name', 'o.snapshot->product->typeKey as type_key',
                'o.snapshot->product->typeVersion as type_version', $this->db->raw('NULL AS entitlement_id'), 'o.id as order_id',
                $this->db->raw('1 as source_count, NULL as starts_at, NULL as expires_at, NULL as style_id'));
    }

    private function sources(User $actor, string $id, array $query): JsonResponse
    {
        Input::fields($query, ['cursor', 'limit']);
        $item = $this->db->table('ext_shop_entitlements')->where('user_id', $actor->id)->where('id', $id)
            ->first(['entitlement_key', 'variant']) ?? throw new ApiError('item_not_found', 404);
        $list = $this->db->table('ext_shop_entitlements as e')->where('e.user_id', $actor->id)
            ->where('e.entitlement_key', $item->entitlement_key)->where('e.variant', $item->variant)
            ->leftJoin('ext_shop_grants as g', 'g.entitlement_id', '=', 'e.id')
            ->leftJoin('ext_shop_orders as o', 'o.id', '=', 'e.order_id')
            ->select('e.id', 'e.order_id', 'e.starts_at', 'e.expires_at', 'e.revoked_at',
                'g.source_kind', 'g.source_id', 'o.snapshot->product->name as name', 'o.snapshot->product->typeKey as type_key');
        [$rows, $next] = $this->tokens->page($list, $query, 'item-sources:'.$actor->id.':'.$id, true, 'e.id');
        $targets = [];
        foreach (['task_claim','achievement_award'] as $kind) {
            $targets[$kind] = $this->activities->targets((string) $actor->id, $kind, $rows->where('source_kind', $kind)->pluck('source_id')->all());
        }
        $items = [];
        foreach ($rows as $row) {
            $kind = $row->source_kind ?? ($row->type_key === BundleProduct::TYPE ? 'bundle' : 'order');
            $items[] = ['id' => (string) $row->id, 'kind' => $kind, 'orderId' => $row->order_id ? (string) $row->order_id : null,
                'name' => $row->name, 'startsAt' => Input::iso($row->starts_at), 'expiresAt' => Input::iso($row->expires_at),
                'revokedAt' => Input::iso($row->revoked_at)] + ($targets[$kind][$row->source_id] ?? []);
        }

        return $this->response($items, meta: ['nextCursor' => $next]);
    }
}

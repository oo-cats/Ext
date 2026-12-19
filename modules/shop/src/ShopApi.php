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
use Local\Ext\Style\StyleProduct;
use Local\Ext\Style\Styles;
use Local\Ext\Wallet\Ledger;

final class ShopApi extends Api
{
    private const PRODUCTS_PER_GROUP = 3;

    public function __construct(private readonly ConnectionInterface $db, private readonly Catalog $catalog,
        private readonly Orders $orders, private readonly Registry $registry, private readonly Tokens $tokens,
        private readonly Inventory $inventory, private readonly Ledger $ledger, private readonly Styles $styles,
        private readonly RefundRequests $refundRequests) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        if (($route['action'] ?? null) === 'refund-requests') {
            [$result, $created] = $this->refundRequests->submit($actor, $id, $body);

            return $this->response($result, $created ? 201 : 200);
        }
        if (($route['action'] ?? null) === 'refund-rejections') {
            return $this->response($this->refundRequests->reject($actor, $id, $body));
        }
        if (isset($route['admin'])) {
            return $this->management($actor, $method, $route['resource'], $id, $query, $body);
        }
        if ($route['resource'] === 'products') {
            $actor->assertCan('viewForum');
            $canBuy = !$actor->isGuest() && $actor->hasPermission('local-ext.shop.buy');
            if ($id !== null) {
                $row = $this->catalog->product($id);
                if ($row->status !== 'active') {
                    throw new ApiError('product_not_found', 404);
                }

                if (isset($route['action'])) {
                    Input::fields($query, ['revision', 'variant'], ['revision']);
                    if (!is_string($query['revision']) || !preg_match('/^[1-9][0-9]{0,9}$/D', $query['revision'])) {
                        Input::bad('revision');
                    }

                    $variant = isset($query['variant']) ? Input::typeKey($query['variant'], 'variant') : null;

                    return $this->response($this->catalog->preview($row, Input::integer((int) $query['revision'], 'revision'), $variant));
                }
                $offers = $this->catalog->offers($actor, [$row], true);

                return $this->response($offers[0], meta: ['currencies' => $this->productCurrencies($offers), 'canBuy' => $canBuy]);
            }
            $grouped = isset($query['view']);
            Input::fields($query, $grouped ? ['view', 'currencyId', 'q', 'facets']
                : ['typeKey', 'currencyId', 'q', 'limit', 'cursor', 'template', 'templateVersion', 'frame', 'facets']);
            if ($grouped) {
                Input::option($query['view'], 'view', ['groups']);
            }
            $products = $this->db->table('ext_shop_products')->where('status', 'active');
            if (isset($query['facets'])) Input::option($query['facets'], 'facets', ['0']);
            $includeFacets = !isset($query['cursor']) && !isset($query['facets']);
            unset($query['facets']); // The display of filters does not change the rows paged by a cursor.
            $types = $grouped || $includeFacets ? $this->catalogTypes($products) : [];
            $facets = $includeFacets ? $this->catalogFacets($products, $types) : null;
            if (isset($query['typeKey'])) {
                $products->where('type_key', Input::typeKey($query['typeKey']));
            }
            $this->filterShowcaseProducts($products, $query);
            if (isset($query['currencyId'])) {
                $products->whereJsonContains('details->prices', [['currencyId' => Input::id($query['currencyId'], 'currencyId')]]);
            }
            Catalog::searchProducts($products, $query['q'] ?? '');
            [$rows, $next] = $grouped ? [$this->groupPreviews($products, $types), null]
                : $this->tokens->page($products, $query, 'shop-products:'.$actor->id);

            $offers = $this->catalog->offers($actor, $rows);

            return $this->response($offers, meta: ['nextCursor' => $next,
                'currencies' => $this->productCurrencies($offers, $facets['currencies'] ?? []), 'canBuy' => $canBuy]
                + ($facets === null ? [] : ['facets' => $facets]));
        }
        if ($route['resource'] === 'quotes') {
            $quote = $this->orders->quote($actor, $body);
            $fulfillment = (array) ($quote['fulfillment'] ?? []);

            return $this->response($quote, meta: ['currencies' => $this->ledger->currencyMetadata([
                $quote['currencyId'], $fulfillment['currencyId'] ?? null,
            ])]);
        }
        if ($method === 'POST') {
            [$order, $created] = $this->orders->purchase($actor, $body);

            return $this->orderResponse($actor, [$order], $created ? 201 : 200);
        }
        self::authorize($actor);
        if ($id !== null) {
            Input::fields($query, []);
            $record = $this->orders->record($id);
            if ((int) $record->buyer_id !== (int) $actor->id) {
                throw new ApiError('order_not_found', 404);
            }
            $item = $this->orders->project([$record])[0];
            $item['refundRequest'] = $this->refundRequests->latest($id);
            $item['canRequestRefund'] = ($item['refundRequest']['status'] ?? null) !== 'pending'
                && $this->orders->eligibility($actor, $record, member: true)['allowed'];

            return $this->orderResponse($actor, [$item]);
        }
        if (isset($query['requestId'])) {
            Input::fields($query, ['requestId']);
            $request = Input::requestId($query['requestId']);
            // Wait for the buyer's concurrent purchase before declaring an expired quote unfilled.
            [$row, $checkedAt] = $this->db->transaction(function () use ($actor, $request): array {
                $this->db->table('users')->where('id', $actor->id)->sharedLock()->first(['id']);
                return [$this->orders->findRequest($actor, $request), gmdate('Y-m-d\TH:i:s\Z')];
            });

            return $this->orderResponse($actor, $this->orders->project($row ? [$row] : []),
                page: ['nextCursor' => null, 'checkedAt' => $checkedAt]);
        }
        Input::fields($query, ['status', 'limit', 'cursor']);
        $table = $this->db->table('ext_shop_orders')->where('buyer_id', $actor->id);

        return $this->purchaseHistory($actor, $table, $query);
    }

    private function purchaseHistory(User $actor, Builder $orders, array $query): JsonResponse
    {
        if (isset($query['status'])) {
            $status = Input::option($query['status'], 'status', ['completed', 'refunded', 'pending']);
            if ($status === 'pending') {
                $orders->whereIn('id', $this->db->table('ext_shop_refund_requests')->whereNotNull('pending_order_id')
                    ->select('pending_order_id'));
            } else {
                $orders->where('status', $status);
            }
        }
        $orders->select('id', 'product_id', 'request_id', 'status', 'completed_at',
            'snapshot->product->name as product_name', 'snapshot->currencyId as currency_id', 'snapshot->totalAmount as total_amount')
            ->selectSub($this->db->table('ext_shop_refund_requests')->whereColumn('order_id', 'ext_shop_orders.id')
                ->orderByDesc('id')->limit(1)
                ->selectRaw("CASE WHEN pending_order_id IS NOT NULL THEN 'pending' WHEN refund_id IS NULL THEN 'rejected' ELSE 'approved' END"),
                'refund_status');
        [$rows, $next] = $this->tokens->page($orders, $query, 'shop-orders:'.$actor->id, true, 'id', 'completed_at');
        $items = $rows->map(static fn ($row) => [
            'id' => (string) $row->id, 'requestId' => $row->request_id, 'status' => $row->status,
            'product' => ['id' => (string) $row->product_id, 'name' => $row->product_name],
            'currencyId' => $row->currency_id === 'null' ? null : $row->currency_id,
            'totalAmount' => $row->total_amount, 'completedAt' => Input::iso($row->completed_at),
            'refundStatus' => $row->refund_status,
        ])->all();

        return $this->orderResponse(null, $items, page: ['nextCursor' => $next]);
    }

    private function filterShowcaseProducts(Builder $products, array $params): void
    {
        if (!isset($params['template'])) {
            if (isset($params['templateVersion']) || isset($params['frame'])) {
                Input::bad('template');
            }
            return;
        }

        $template = Input::typeKey($params['template'], 'template');
        $version = $params['templateVersion'] ?? null;
        if ($version !== null && (!is_string($version) || !preg_match('/^[1-9][0-9]{0,9}$/D', $version))) {
            Input::bad('templateVersion');
        }
        $includeFrame = isset($params['frame']) && Input::option($params['frame'], 'frame', ['1']) === '1';
        $versions = $this->styles->showcaseCatalogVersions($template, $version === null ? null : (int) $version, $includeFrame);
        $styleId = $products->getGrammar()->wrap('ext_shop_products.details->config->styleVersionId');
        $versionId = $versions->getGrammar()->wrap('versions.id');
        $products->where('type_key', StyleProduct::TYPE)
            ->whereExists($versions->whereRaw("$versionId = CAST($styleId AS UNSIGNED)"));
    }

    private function groupPreviews(Builder $products, array $types): iterable
    {
        $preview = null;
        foreach ($types as $type) {
            // Each branch can stop early using the type_key, status, id index.
            $branch = (clone $products)->where('type_key', $type['key'])->orderBy('id')->limit(self::PRODUCTS_PER_GROUP);
            $preview = $preview === null ? $branch : $preview->unionAll($branch);
        }

        return $preview === null ? [] : $this->db->query()->fromSub($preview, 'group_previews')->orderBy('id')->get();
    }

    private function catalogTypes(Builder $products): array
    {
        return (clone $products)->distinct()->orderBy('type_key')->pluck('type_key')->map(fn ($key) => [
            'key' => $key, 'label' => $this->registry->find('products', $key)['definition']['label'] ?? $key,
        ])->all();
    }

    private function catalogFacets(Builder $products, array $types): array
    {
        $prices = $this->db->raw("JSON_TABLE(details, '$.prices[*]' COLUMNS (currency_id VARCHAR(20) PATH '$.currencyId')) AS prices");
        $ids = (clone $products)->crossJoin($prices)->distinct()->whereNotNull('currency_id')->pluck('currency_id')->all();

        return ['types' => $types, 'currencies' => array_values((array) $this->ledger->currencyMetadata($ids))];
    }

    private function productCurrencies(array $products, array $known = []): object
    {
        $ids = [];
        foreach ($products as $product) {
            foreach ($product['prices'] as $price) {
                $ids[] = $price['currencyId'];
            }
            $preview = (array) ($product['preview'] ?? []);
            $ids[] = $preview['currencyId'] ?? null;
        }

        if (!$known) return $this->ledger->currencyMetadata($ids);
        $currencies = array_column($known, null, 'id');
        $page = array_fill_keys(array_filter($ids), true);

        return (object) (array_intersect_key($currencies, $page)
            + (array) $this->ledger->currencyMetadata(array_keys(array_diff_key($page, $currencies))));
    }

    private function orderResponse(?User $buyer, array $orders, int $status = 200, ?array $page = null): JsonResponse
    {
        if ($buyer !== null) $orders = $this->inventory->project($buyer, $orders);
        $currencyIds = [];
        foreach ($orders as $order) {
            $currencyIds[] = $order['currencyId'];
            $currencyIds[] = $order['delivery']['invitation']['reward']['currencyId'] ?? null;
        }

        return $this->response($page === null ? $orders[0] : $orders, $status,
            ($page ?? []) + ['currencies' => $this->ledger->currencyMetadata($currencyIds)]);
    }

    private function managedOrders(iterable $rows, bool $review, bool $detail): array
    {
        $items = $this->orders->project($rows, audit: true, detail: $detail);
        foreach ($items as &$item) {
            unset($item['requestId']);
            if (!$review) unset($item['refundAudit']);
        }

        return $items;
    }

    private function management(User $actor, string $method, string $resource, ?string $id, array $query, array $body): JsonResponse
    {
        if ($resource === 'orders') {
            if ($method === 'GET') {
                $review = $actor->hasPermission('local-ext.shop.refund');
                self::authorize($actor, $review ? 'shop.refund' : 'shop.orders.view');
                if ($id !== null) {
                    Input::fields($query, []);
                    $order = $this->orders->record($id);
                    $item = $this->managedOrders([$order], $review, true)[0];
                    $item['refundEligibility'] = $this->orders->eligibility($actor, $order);
                    $item['refundRequest'] = $this->refundRequests->latest($id);
                    if (!$review && $item['refundRequest']) {
                        unset($item['refundRequest']['reason'], $item['refundRequest']['rejection']);
                    }

                    return $this->orderResponse(null, [$item]);
                }
                Input::fields($query, ['orderId', 'buyerId', 'status', 'pending', 'from', 'until', 'cursor', 'limit']);
                $table = $this->db->table('ext_shop_orders');
                if (isset($query['pending'])) {
                    Input::option($query['pending'], 'pending', ['1']);
                    $table->whereIn('id', $this->db->table('ext_shop_refund_requests')
                        ->whereNotNull('pending_order_id')->select('pending_order_id'));
                }
                foreach (['orderId' => 'id', 'buyerId' => 'buyer_id'] as $key => $column) {
                    if (isset($query[$key])) $table->where($column, Input::id($query[$key], $key));
                }
                if (isset($query['status'])) $table->where('status', Input::option($query['status'], 'status', ['completed', 'refunded']));
                foreach (['from' => '>=', 'until' => '<'] as $key => $operator) {
                    if (isset($query[$key])) {
                        $utc = Input::time($query[$key], $key);
                        $table->where('completed_at', $operator, str_replace('T', ' ', substr($utc, 0, 19)));
                    }
                }
                if (isset($query['from'], $query['until']) && $query['from'] >= $query['until']) Input::bad('until');
                [$rows, $next] = $this->tokens->page($table, $query, 'shop-admin-orders:'.$actor->id, true, 'id', 'completed_at');
                return $this->orderResponse(null, $this->managedOrders($rows, $review, false), page: ['nextCursor' => $next]);
            }
            [$result, $created] = $this->orders->refund($actor, $id, $body);

            return $this->response($result, $created ? 201 : 200);
        }
        self::authorize($actor, 'shop.manage');
        if ($resource === 'product-types') {
            return $this->response($this->registry->definitions('products'), meta: ['currencies' => $this->ledger->pricingCurrencies()]);
        }
        if ($method !== 'GET') {
            return $this->response($this->editableProduct($actor, $this->catalog->save($actor, $body, $id)), $id === null ? 201 : 200);
        }
        if ($id !== null) {
            return $this->response($this->editableProduct($actor, Catalog::view($this->catalog->product($id))));
        }
        if (isset($query['view'])) {
            Input::option($query['view'], 'view', ['bundle-items']);

            return $this->bundleCandidates($actor, $query);
        }
        Input::fields($query, ['typeKey', 'status', 'limit', 'cursor']);
        $products = $this->db->table('ext_shop_products');
        if (isset($query['typeKey'])) {
            $products->where('type_key', Input::typeKey($query['typeKey']));
        }
        if (isset($query['status'])) {
            $products->where('status', Input::option($query['status'], 'status', ['draft', 'active', 'paused', 'archived']));
        }
        [$rows, $next] = $this->tokens->page($products, $query, 'shop-admin:'.$actor->id);

        return $this->response($rows->map(static fn ($row) => array_diff_key(Catalog::view($row), ['styleDraftId' => true]))->all(),
            meta: ['nextCursor' => $next]);
    }

    private function bundleCandidates(User $actor, array $query): JsonResponse
    {
        $bundle = $this->registry->require('products', BundleProduct::TYPE, 1)['provider'];
        $products = $this->db->table('ext_shop_products');
        if (isset($query['ids'])) {
            Input::fields($query, ['view', 'ids']);
            $ids = Input::list(explode(',', Input::text($query['ids'], 'ids', BundleProduct::MAX_ITEMS * 20)), 'ids', BundleProduct::MAX_ITEMS);
            $ids = array_map(static fn ($id) => Input::id($id, 'ids'), $ids);

            return $this->response($bundle->candidates($actor, $products->whereIn('id', $ids)->get()), meta: ['nextCursor' => null]);
        }

        Input::fields($query, ['view', 'q', 'limit', 'cursor']);
        $types = array_filter($this->registry->definitions('products'), static fn ($type): bool => $type['bundleItem']);
        if ($types === []) {
            return $this->response([], meta: ['nextCursor' => null]);
        }
        $products->where('status', 'active')->whereIn('type_key', array_unique(array_column($types, 'typeKey')));
        Catalog::searchProducts($products, $query['q'] ?? '');
        [$rows, $next] = $this->tokens->page($products, $query, 'shop-admin-bundle-items:'.$actor->id);

        return $this->response($bundle->candidates($actor, $rows), meta: ['nextCursor' => $next]);
    }

    private function editableProduct(User $actor, array $product): array
    {
        if (isset($product['styleDraftId']) && !$this->styles->canEditDraft($actor, $product['styleDraftId'])) {
            unset($product['styleDraftId']);
        }

        return $product;
    }
}

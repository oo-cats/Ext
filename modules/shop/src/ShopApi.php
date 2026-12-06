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
use Local\Ext\Invitations\Invitations;
use Local\Ext\Style\PostThemeProduct;
use Local\Ext\Style\StyleProduct;
use Local\Ext\Style\Styles;
use Local\Ext\Wallet\Ledger;

final class ShopApi extends Api
{
    private const PRODUCTS_PER_GROUP = 3;

    public function __construct(private readonly ConnectionInterface $db, private readonly Catalog $catalog,
        private readonly Orders $orders, private readonly Registry $registry, private readonly Tokens $tokens,
        private readonly Invitations $invitations, private readonly Ledger $ledger, private readonly Styles $styles) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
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
            Input::fields($query, $grouped ? ['view', 'currencyId', 'q']
                : ['typeKey', 'currencyId', 'q', 'limit', 'cursor', 'template', 'templateVersion', 'frame']);
            if ($grouped) {
                Input::option($query['view'], 'view', ['groups']);
            }
            $products = $this->db->table('ext_shop_products')->where('status', 'active');
            $facets = isset($query['cursor']) ? null : $this->catalogFacets($products);
            if (isset($query['typeKey'])) {
                $products->where('type_key', Input::typeKey($query['typeKey']));
            }
            $this->filterShowcaseProducts($products, $query);
            if (isset($query['currencyId'])) {
                $products->whereJsonContains('details->prices', [['currencyId' => Input::id($query['currencyId'], 'currencyId')]]);
            }
            $this->searchProducts($products, $query['q'] ?? '');
            [$rows, $next] = $grouped ? [$this->groupPreviews($products, $facets['types']), null]
                : $this->tokens->page($products, $query, 'shop-products:'.$actor->id);

            $offers = $this->catalog->offers($actor, $rows);

            return $this->response($offers, meta: ['nextCursor' => $next, 'currencies' => $this->productCurrencies($offers), 'canBuy' => $canBuy]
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
        $backpack = $route['resource'] === 'backpack';
        if ($id !== null) {
            Input::fields($query, $backpack ? [] : ['scope']);
            $mine = isset($query['scope']) && Input::option($query['scope'], 'scope', ['mine']) === 'mine';
            $record = $this->orders->record($id);
            $audit = !$backpack && !$mine && $actor->hasPermission('local-ext.shop.refund');
            $ownsOrder = (int) $record->buyer_id === (int) $actor->id;
            if ((!$ownsOrder && !$audit) || ($backpack && $record->status !== 'completed')) {
                throw new ApiError('order_not_found', 404);
            }

            return $this->orderResponse($ownsOrder ? $actor : null, $this->orders->project([$record], $audit),
                backpack: $backpack, styleStatus: $ownsOrder && $record->status === 'completed');
        }
        if (!$backpack && isset($query['requestId'])) {
            Input::fields($query, ['requestId']);
            $row = $this->orders->findRequest($actor, Input::requestId($query['requestId']));

            return $this->orderResponse($actor, $this->orders->project($row ? [$row] : []), page: ['nextCursor' => null]);
        }
        Input::fields($query, $backpack ? ['limit', 'cursor', 'excludeType'] : ['status', 'limit', 'cursor']);
        $table = $this->db->table('ext_shop_orders')->where('buyer_id', $actor->id);
        if ($backpack) {
            $table->where('status', 'completed');
            if (isset($query['excludeType'])) {
                $table->where('snapshot->product->typeKey', '!=', Input::option($query['excludeType'], 'excludeType', [PostThemeProduct::TYPE]));
            }
        } elseif (isset($query['status'])) {
            $table->where('status', Input::option($query['status'], 'status', ['completed', 'refunded']));
        }
        [$rows, $next] = $this->tokens->page($table, $query, ($backpack ? 'shop-backpack:' : 'shop-orders:').$actor->id,
            true, 'id', 'completed_at');

        return $this->orderResponse($actor, $this->orders->project($rows, detail: $backpack),
            page: ['nextCursor' => $next], backpack: $backpack);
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

    private function searchProducts(Builder $products, mixed $term): void
    {
        if (($name = trim(Input::text($term, 'q', 100, true))) !== '') {
            $column = $products->getGrammar()->wrap('details->name');
            $pattern = '%'.strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $products->whereRaw("LOWER($column) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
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

    private function catalogFacets(Builder $products): array
    {
        $types = (clone $products)->distinct()->orderBy('type_key')->pluck('type_key')->map(fn ($key) => [
            'key' => $key, 'label' => $this->registry->find('products', $key)['definition']['label'] ?? $key,
        ])->all();
        $prices = $this->db->raw("JSON_TABLE(details, '$.prices[*]' COLUMNS (currency_id VARCHAR(20) PATH '$.currencyId')) AS prices");
        $ids = (clone $products)->crossJoin($prices)->distinct()->whereNotNull('currency_id')->pluck('currency_id')->all();

        return ['types' => $types, 'currencies' => array_values((array) $this->ledger->currencyMetadata($ids))];
    }

    private function productCurrencies(array $products): object
    {
        $ids = [];
        foreach ($products as $product) {
            foreach ($product['prices'] as $price) {
                $ids[] = $price['currencyId'];
            }
            $preview = (array) ($product['preview'] ?? []);
            $ids[] = $preview['currencyId'] ?? null;
        }

        return $this->ledger->currencyMetadata($ids);
    }

    private function orderResponse(?User $buyer, array $orders, int $status = 200, ?array $page = null,
        bool $backpack = false, bool $styleStatus = false): JsonResponse
    {
        $inviteOrderIds = [];
        $styleIds = [PostThemeProduct::TYPE => [], StyleProduct::TYPE => []];
        if ($buyer !== null) {
            foreach ($orders as $index => $order) {
                if (isset($order['delivery']['invitationId'])) {
                    $inviteOrderIds[] = $order['id'];
                }
                if (!$backpack && !$styleStatus) {
                    continue;
                }
                $type = $order['product']['typeKey'];
                $items = $type === BundleProduct::TYPE ? $order['delivery']['items']
                    : [$order['delivery'] + ['state' => 'granted', 'typeKey' => $type]];
                foreach ($items as $item) {
                    if ($item['state'] === 'granted' && isset($item['styleVersionId'], $styleIds[$item['typeKey']])) {
                        $styleIds[$item['typeKey']][$item['styleVersionId']] = $item['styleVersionId'];
                    }
                }
            }
        }
        $summaries = $buyer === null ? [] : $this->invitations->orderSummaries($buyer->id, $inviteOrderIds);
        $themes = $styleIds[PostThemeProduct::TYPE];
        $showcases = $styleIds[StyleProduct::TYPE];
        $availability = [
            PostThemeProduct::TYPE => $themes === [] ? [] : $this->styles->postThemeAvailability($buyer, array_values($themes)),
            StyleProduct::TYPE => $showcases === [] ? [] : $this->styles->showcaseAvailability($buyer, array_values($showcases)),
        ];
        $currencyIds = [];
        foreach ($orders as $index => $order) {
            $currencyIds[] = $order['currencyId'];
            $type = $order['product']['typeKey'];
            $version = $order['delivery']['styleVersionId'] ?? null;
            if (isset($availability[$type][$version])) {
                $orders[$index]['delivery']['styleAvailability'] = $availability[$type][$version];
            }
            if ($type === BundleProduct::TYPE && isset($order['delivery']['items'])) {
                $items = [];
                foreach ($order['delivery']['items'] as $item) {
                    if ($item['state'] === 'granted') {
                        $version = $item['styleVersionId'] ?? null;
                        if (isset($availability[$item['typeKey']][$version])) {
                            $item['styleAvailability'] = $availability[$item['typeKey']][$version];
                        }
                    } elseif ($backpack) {
                        continue;
                    }
                    $items[] = $item;
                }
                $orders[$index]['delivery']['items'] = $items;
            }
            if (isset($summaries[$order['id']])) {
                $summary = $summaries[$order['id']];
                $orders[$index]['delivery']['invitation'] = $summary;
                $currencyIds[] = $summary['reward']['currencyId'];
            }
        }

        return $this->response($page === null ? $orders[0] : $orders, $status,
            ($page ?? []) + ['currencies' => $this->ledger->currencyMetadata($currencyIds)]);
    }

    private function management(User $actor, string $method, string $resource, ?string $id, array $query, array $body): JsonResponse
    {
        if ($resource === 'orders') {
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
        $this->searchProducts($products, $query['q'] ?? '');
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

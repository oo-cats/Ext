<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wallet\Ledger;

final readonly class Catalog
{
    public function __construct(private ConnectionInterface $db, private Registry $registry, private Ledger $ledger) {}

    public static function searchProducts(Builder $products, mixed $term): void
    {
        if (($name = trim(Input::text($term, 'q', 100, true))) !== '') {
            $column = $products->getGrammar()->wrap('details->name');
            $pattern = '%'.strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $products->whereRaw("LOWER($column) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
    }

    public function product(string $id, bool $lock = false): object
    {
        $query = $this->db->table('ext_shop_products')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('product_not_found', 404);
    }

    public static function view(object $row): array
    {
        $details = Input::decode($row->details);
        $details['config'] = (object) $details['config'];

        return ['id' => (string) $row->id, 'typeKey' => $row->type_key, 'typeVersion' => (int) $row->type_version,
            'revision' => (int) $row->revision, 'status' => $row->status, ...$details];
    }

    public function save(User $actor, array $body, ?string $id): array
    {
        Api::authorize($actor, 'shop.manage');
        $fields = ['name', 'typeKey', 'typeVersion', 'config', 'prices', 'description', 'status', 'settlement',
            'supplyLimit', 'perBuyerLimit', 'refundable', 'styleDraftId'];
        Input::fields($body, $id === null ? $fields : [...$fields, 'expectedRevision'],
            $id === null ? ['name', 'typeKey', 'typeVersion', 'config', 'prices'] : ['expectedRevision']);

        return $this->db->transaction(function () use ($actor, $body, $id): array {
            $old = $id === null ? null : $this->product($id, true);
            if ($old && (int) $old->revision !== Input::integer($body['expectedRevision'], 'expectedRevision')) {
                throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $old->revision]);
            }
            $oldDetails = $old ? Input::decode($old->details) : [];
            $input = array_replace($old ? $oldDetails + ['typeKey' => $old->type_key,
                'typeVersion' => (int) $old->type_version, 'status' => $old->status] : [
                'description' => '', 'status' => 'draft', 'settlement' => ['mode' => 'sink'],
                'supplyLimit' => null, 'perBuyerLimit' => null, 'refundable' => false,
            ], $body);
            $key = Input::typeKey($input['typeKey']);
            $version = Input::integer($input['typeVersion'], 'typeVersion');
            $status = Input::option($input['status'], 'status', ['draft', 'active', 'paused', 'archived']);
            $entry = $this->registry->find('products', $key, $version);
            $config = Input::object($input['config'], 'config');
            $styleDraftId = $input['styleDraftId'] ?? null;
            if ($entry !== null) {
                $provider = $entry['provider'];
                if ($provider instanceof DraftProductType) {
                    if ($styleDraftId !== null) {
                        $styleDraftId = Input::id($styleDraftId, 'styleDraftId');
                        if (($oldDetails['styleDraftId'] ?? null) !== $styleDraftId
                            || $old?->type_key !== $key || (int) $old->type_version !== $version) {
                            $provider->validateDraftReference($actor, $styleDraftId);
                        }
                    }
                } else {
                    $styleDraftId = null;
                }
                $retiring = in_array($status, ['paused', 'archived'], true) && $old?->type_key === $key
                    && (int) $old->type_version === $version && !array_key_exists('config', $body);
                if (!$retiring) {
                    $config = $status === 'draft' && $provider instanceof DraftProductType
                        ? $provider->validateDraftConfig($actor, $config)
                        : $provider->validateConfig($actor, Input::schema($config, $entry['definition']['configSchema'], 'config'));
                    if ($provider instanceof DraftProductType && isset($config['styleVersionId'])
                        && ($old?->type_key !== $key || ($oldDetails['config']['styleVersionId'] ?? null) !== $config['styleVersionId'])) {
                        $provider->validateVersionSelection($config['styleVersionId']);
                    }
                }
            } elseif (!$old || $key !== $old->type_key || $version !== (int) $old->type_version || $status === 'active' || isset($body['config'])) {
                throw new ApiError('provider_unavailable');
            }
            $refundable = Input::flag($input['refundable'], 'refundable');
            if ($entry !== null && $refundable && !$entry['definition']['refundable']) {
                Input::bad('refundable');
            }
            $prices = [];
            foreach (Input::list($input['prices'], 'prices', 16) as $price) {
                $price = Input::object($price, 'prices');
                Input::fields($price, ['currencyId', 'unitAmount'], ['currencyId', 'unitAmount']);
                $currency = Input::id($price['currencyId'], 'prices/currencyId');
                if (isset($prices[$currency])) {
                    Input::bad('prices/currencyId');
                }
                $prices[$currency] = ['currencyId' => $currency, 'unitAmount' => (string) Input::amount($price['unitAmount'], 'prices/unitAmount')];
                if ($status === 'active' && !$this->ledger->currency($currency)->enabled) {
                    throw new ApiError('currency_unavailable');
                }
            }
            $settlement = Input::object($input['settlement'], 'settlement');
            $mode = Input::option($settlement['mode'] ?? null, 'settlement/mode', ['sink', 'account']);
            Input::fields($settlement, $mode === 'sink' ? ['mode'] : ['mode', 'accountId']);
            if ($mode === 'account') {
                $receiver = Input::id($settlement['accountId'] ?? null, 'settlement/accountId');
                if (!User::query()->whereKey($receiver)->exists()) {
                    Input::bad('settlement/accountId');
                }
                if ((string) $actor->id !== $receiver) {
                    Api::authorize($actor, 'wallet.manage');
                }
            }
            if ($status === 'active' && ($entry['provider'] ?? null) instanceof BundleProduct) {
                $entry['provider']->validateComposition($actor, $id, $config['productIds'], $settlement);
            }
            $supply = $input['supplyLimit'] === null ? null : Input::integer($input['supplyLimit'], 'supplyLimit');
            if ($supply !== null && $old && $supply < (int) $old->sold) {
                throw new ApiError('limit_below_usage');
            }
            $record = ['type_key' => $key, 'type_version' => $version, 'status' => $status,
                'revision' => $old ? $old->revision + 1 : 1, 'details' => Input::json([
                    'name' => Input::text($input['name'], 'name', 200), 'description' => Input::text($input['description'], 'description', 10000, true),
                    'config' => (object) $config, 'prices' => array_values($prices), 'settlement' => $settlement,
                    ...($styleDraftId === null ? [] : ['styleDraftId' => $styleDraftId]),
                    'supplyLimit' => $supply, 'perBuyerLimit' => $input['perBuyerLimit'] === null ? null
                        : Input::integer($input['perBuyerLimit'], 'perBuyerLimit'), 'refundable' => $refundable,
                ])];
            $query = $this->db->table('ext_shop_products');
            if ($old) {
                $query->where('id', $id)->update($record);
            } else {
                $id = (string) $query->insertGetId($record);
            }

            return self::view($this->product($id));
        }, 3);
    }

    public function offers(User $buyer, iterable $rows, bool $detail = false): array
    {
        $output = [];
        $selections = [];
        $providers = [];
        $limits = [];
        $soldOut = [];
        foreach ($rows as $row) {
            $product = self::view($row);
            $id = $product['id'];
            $definition = $this->registry->find('products', $product['typeKey'], $product['typeVersion']);
            $output[$id] = array_intersect_key($product, array_flip(['id', 'name', 'description', 'typeKey', 'typeVersion', 'revision', 'prices']));
            $output[$id]['typeLabel'] = $definition['definition']['label'] ?? null;
            $output[$id]['maxQuantity'] = $definition['definition']['maxQuantity'] ?? 1;
            $output[$id]['offer'] = ['available' => false, 'reasonCode' => $definition ? 'sold_out' : 'provider_unavailable'];
            if ($product['supplyLimit'] !== null && $row->sold >= $product['supplyLimit']) {
                $soldOut[$id] = true;
            }
            if ($definition && (!isset($soldOut[$id]) || $definition['provider'] instanceof ProductPreview
                || $definition['provider'] instanceof BundleProduct)) {
                $group = $product['typeKey'].'@'.$product['typeVersion'];
                $providers[$group] = $definition;
                $selections[$group][] = self::selection($product, null, 1, []);
                if (!$buyer->isGuest() && $product['perBuyerLimit'] !== null) {
                    $limits[$id] = $product['perBuyerLimit'];
                }
            }
        }
        foreach ($selections as $group => $batch) {
            $definition = $providers[$group];
            $offers = $definition['provider']->inspectMany($buyer, $batch);
            foreach ($batch as $selection) {
                $id = $selection['productId'];
                $offer = $offers[$id] ?? ['available' => false, 'reasonCode' => 'provider_unavailable'];
                if (!isset($soldOut[$id])) {
                    $output[$id]['offer'] = ['available' => (bool) $offer['available'], 'reasonCode' => $offer['reasonCode'] ?? null];
                }
                if (isset($offer['summary'])) {
                    $output[$id]['offer']['summary'] = $offer['summary'];
                }
                if ($detail) {
                    $output[$id]['inputSchema'] = $definition['definition']['inputSchema'];
                    $provider = $definition['provider'];
                    if (!$provider instanceof ProductPreview) {
                        $output[$id]['preview'] = $offer['preview'] ?? null;
                    }
                }
            }
        }
        if ($limits !== []) {
            $usage = $this->db->table('ext_shop_buyer_usage')->where('buyer_id', $buyer->id)
                ->whereIn('product_id', array_keys($limits))->pluck('quantity', 'product_id');
            foreach ($limits as $id => $limit) {
                if ($output[$id]['offer']['available'] && (int) ($usage[$id] ?? 0) >= $limit) {
                    $output[$id]['offer']['available'] = false;
                    $output[$id]['offer']['reasonCode'] = 'purchase_limit';
                }
            }
        }

        return array_values($output);
    }

    public function preview(object $row, int $revision, ?string $variant = null): array
    {
        if ((int) $row->revision !== $revision) {
            throw new ApiError('product_changed', 409);
        }
        $product = self::view($row);
        $provider = $this->registry->find('products', $product['typeKey'], $product['typeVersion'])['provider'] ?? null;

        $input = $variant === null ? [] : ['variant' => $variant];

        return ($provider instanceof ProductPreview ? $provider->preview(self::selection($product, null, 1, $input)) : null)
            ?? throw new ApiError('style_unavailable', 404);
    }

    public static function selection(array $product, ?string $currency, int $quantity, array $input): array
    {
        return ['selectionKey' => $product['id'], 'productId' => $product['id'], 'currencyId' => $currency,
            'quantity' => $quantity, 'input' => (object) $input, 'config' => (array) $product['config'],
            'settlement' => $product['settlement']];
    }
}

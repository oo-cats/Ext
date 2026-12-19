<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Flarum\User\User;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Shop\BundleItemProductType;
use Local\Ext\Shop\DeliveryContext;
use Local\Ext\Shop\DraftProductType;
use Local\Ext\Shop\Entitlements;
use Local\Ext\Shop\GrantableProductType;
use Local\Ext\Shop\ProductPreview;
use Local\Ext\Shop\RefundableProductType;

readonly class StyleProduct implements RefundableProductType, GrantableProductType, DraftProductType, ProductPreview, BundleItemProductType, \Local\Ext\Shop\InventoryProduct
{
    public const TYPE = 'style.access';
    protected const LABEL = '个人资料展柜';
    protected const TARGET_RENDERER = 'showcase';
    protected const PREVIEW = 'showcase.style';

    public function __construct(private Styles $styles, private Entitlements $rights) {}

    public function inventoryMany(User $buyer, array $lines): array
    {
        $ids = array_values(array_unique(array_column(array_column($lines, 'delivery'), 'styleVersionId')));
        $states = static::TARGET_RENDERER === 'showcase' ? $this->styles->showcaseAvailability($buyer, $ids)
            : $this->styles->postThemeAvailability($buyer, $ids);
        return array_map(static fn ($line) => ['styleAvailability' => $states[$line['delivery']['styleVersionId'] ?? ''] ?? 'unavailable'], $lines);
    }

    public function definition(): array
    {
        return ['typeKey' => static::TYPE, 'typeVersion' => 1, 'label' => static::LABEL, 'maxQuantity' => 1,
            'configSchema' => ['type' => 'object', 'properties' => [
                'styleVersionId' => ['type' => 'string', 'title' => '已发布款式', 'maxLength' => 19],
                'days' => ['type' => 'integer', 'title' => '使用天数（0 为永久）', 'minimum' => 0, 'maximum' => 3650, 'default' => 0],
            ], 'required' => ['styleVersionId'], 'additionalProperties' => false],
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false], 'previewRendererKey' => static::PREVIEW];
    }

    public function validateConfig(User $actor, array $config): array
    {
        $id = Input::id($config['styleVersionId'], 'config/styleVersionId');
        $this->version($id);
        return ['styleVersionId' => $id, 'days' => $config['days']];
    }

    public function validateDraftConfig(User $actor, array $input): array
    {
        $schema = $this->definition()['configSchema'];
        $schema['required'] = [];
        $config = Input::schema($input, $schema, 'config');

        return isset($config['styleVersionId']) ? $this->validateConfig($actor, $config) : $config;
    }

    public function validateDraftReference(User $actor, string $id): void
    {
        Api::authorize($actor, 'styles.design');
        $target = $this->styles->draftTarget($actor, $id);
        if (($target['renderer'] ?? null) !== static::TARGET_RENDERER) {
            Input::bad('styleDraftId');
        }
    }

    public function validateVersionSelection(string $id): void
    {
        $style = $this->version($id, lock: true);
        if ($style['archived'] || !empty($style['showcaseTemplate']['archived'])) {
            Input::bad('config/styleVersionId', 'style_unavailable');
        }
    }

    public function grantTerms(array $config): array
    {
        $this->validateVersionSelection($config['styleVersionId']);

        return ['key' => Styles::RIGHT, 'variant' => $config['styleVersionId'], 'days' => $config['days']];
    }

    public function inspectMany(User $buyer, array $selections): array
    {
        $ids = array_values(array_unique(array_map(static fn ($row) => $row['config']['styleVersionId'], $selections)));
        $versions = $this->styles->versions($ids, includeCss: false);
        $owned = array_fill_keys($this->rights->variants($buyer, Styles::RIGHT, $ids), true);
        $output = [];
        foreach ($selections as $row) {
            $config = $row['config'];
            $id = $config['styleVersionId'];
            $style = $versions[$id] ?? null;
            $target = $style ? $this->target($style) : null;
            $available = $target !== null && empty($target['archived']);
            $ownedStyle = isset($owned[$id]) || ($style && $style['authorId'] === (string) $buyer->id);
            $output[$row['selectionKey']] = ['available' => $available && !$ownedStyle,
                'reasonCode' => !$available ? 'style_unavailable' : ($ownedStyle ? 'style_owned' : null),
                'evidence' => ['styleVersionId' => $id],
                'fulfillment' => ['label' => $style['name'] ?? '', 'days' => $config['days'], 'styleVersionId' => $id],
                'summary' => $target !== null ? ['styleVersionId' => $id, 'targetKey' => $style['targetKey'], 'targetVersion' => $style['targetVersion'],
                    'targetLabel' => $target['name'], 'days' => $config['days'], 'owned' => $ownedStyle]
                    + (isset($target['type']) ? ['targetType' => $target['type']] : [])
                    + array_intersect_key($style, ['thumbnail' => true]) : null];
        }
        return $output;
    }

    public function preview(array $selection): ?array
    {
        $id = $selection['config']['styleVersionId'];
        $style = $this->styles->previewVersion($id, $selection['input']->variant ?? null);
        $target = $style ? $this->target($style) : null;

        return $target === null ? null : [...$style, 'targetLabel' => $target['name'], 'days' => $selection['config']['days']];
    }

    public function inspectBundleItems(User $buyer, array $selections, bool $lock = false): array
    {
        $permanent = array_filter($selections, static fn ($selection) => ($selection['config']['days'] ?? null) === 0);
        $ids = array_unique(array_column(array_column($permanent, 'config'), 'styleVersionId'));
        $versions = $this->styles->versions($ids, includeCss: false, lock: $lock);
        $items = [];
        foreach ($permanent as $selection) {
            $id = $selection['config']['styleVersionId'];
            $style = $versions[$id] ?? null;
            $target = $style === null ? null : $this->target($style);
            if ($target !== null && empty($target['archived'])) {
                $items[$selection['selectionKey']] = ['key' => Styles::RIGHT, 'variant' => $id,
                    'intrinsicOwned' => !$buyer->isGuest() && $style['authorId'] === (string) $buyer->id,
                    'styleVersionId' => $id];
            }
        }

        return $items;
    }

    public function deliver(DeliveryContext $context): array
    {
        $config = $context->snapshot['config'];
        $id = $config['styleVersionId'];
        $style = $this->version($id, lock: true);
        if (!empty($style['showcaseTemplate']['archived'])) {
            throw new ApiError('style_unavailable', 422);
        }
        if ($style['authorId'] === $context->buyerId || $this->rights->owns($context->actor, Styles::RIGHT, $id)) {
            throw new ApiError('style_owned');
        }
        $receipt = $this->rights->grant($context, Styles::RIGHT, $id, $style['name'], $config['days']);
        $receipt['delivery']['styleVersionId'] = $id;
        return $receipt;
    }

    public function refundBlocker(DeliveryContext $context, array $receipt): ?string
    {
        return $this->rights->refundBlocker($context, $receipt);
    }

    public function revoke(DeliveryContext $context, array $receipt): void
    {
        $this->rights->revoke($context, $receipt);
    }

    private function version(string $id, bool $lock = false): array
    {
        $style = $this->styles->versions([$id], includeCss: false, lock: $lock)[$id] ?? throw new ApiError('style_unavailable', 422);
        if ($this->target($style) === null) {
            throw new ApiError('style_unavailable', 422);
        }
        return $style;
    }

    private function target(array $style): ?array
    {
        $target = StyleTargets::forStyle($style);

        return ($target['renderer'] ?? null) === static::TARGET_RENDERER ? $target : null;
    }
}

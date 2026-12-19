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
use Local\Ext\Posts\PostThemeChoices;
use Local\Ext\Posts\PostThemeTarget;
use Local\Ext\Profile\Profiles;
use Local\Ext\Style\Styles;

final class GrantApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens,
        private readonly Registry $registry, private readonly ManualGrants $grants, private readonly Styles $styles,
        private readonly PostThemeChoices $themes, private readonly Profiles $profiles) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $staff = isset($route['admin']);
        self::authorize($actor, $staff ? 'shop.grants' : null);
        if (!$staff) return $this->listing($actor, $actor, $query, false);
        if (($route['resource'] ?? '') === 'grant-products') return $this->products($actor, $query);

        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        if ($method === 'POST') {
            Input::fields($query, []);
            if ($id === null) {
                [$id, $created] = $this->grants->issue($actor, $body);

                return $this->response(['id' => $id], $created ? 201 : 200);
            }
            $this->grants->revoke($actor, $id, $body);

            return $this->response(['id' => $id]);
        }
        if ($id !== null) {
            Input::fields($query, []);

            return $this->response($this->detail($actor, $id));
        }
        Input::fields($query, ['userId', 'cursor', 'limit'], ['userId']);
        $owner = $this->owner($actor, Input::id($query['userId'], 'userId'));

        return $this->listing($actor, $owner, $query, true);
    }

    private function owner(User $actor, string $id): User
    {
        return User::query()->whereVisibleTo($actor)->find($id) ?? throw new ApiError('user_not_found', 404);
    }

    private function products(User $actor, array $query): JsonResponse
    {
        Input::fields($query, ['q', 'limit', 'cursor']);
        $eligible = [];
        foreach ($this->registry->definitions('products') as $type) {
            $provider = $this->registry->find('products', $type['typeKey'], $type['typeVersion'])['provider'] ?? null;
            if ($provider instanceof GrantableProductType) {
                $eligible[] = ['type_key' => $type['typeKey'], 'type_version' => $type['typeVersion']];
            }
        }
        if (!$eligible) return $this->response([], meta: ['nextCursor' => null]);
        $products = $this->db->table('ext_shop_products')->where('status', 'active')
            ->where(static function (Builder $q) use ($eligible): void {
                foreach ($eligible as $type) {
                    $q->orWhere(static fn (Builder $pair) => $pair->where($type));
                }
            });
        Catalog::searchProducts($products, $query['q'] ?? '');
        [$rows, $next] = $this->tokens->page($products, $query, 'grant-products:'.$actor->id, true);

        return $this->response($rows->map(static function ($row) {
            $item = Catalog::view($row);

            return ['id' => $item['id'], 'name' => $item['name'], 'revision' => $item['revision'],
                'days' => $item['config']->days ?? null];
        })->all(), meta: ['nextCursor' => $next]);
    }

    private function sources(bool $staff): Builder
    {
        $query = $this->db->table('ext_shop_entitlements as e')
            ->leftJoin('ext_shop_grants as g', 'e.id', '=', 'g.entitlement_id')
            ->select('e.*', 'g.name', 'g.type_key', 'g.product_id', 'g.source_kind', 'g.source_id');
        if ($staff) {
            $query->leftJoin('ext_shop_orders as o', 'o.id', '=', 'e.order_id')
                ->addSelect('o.snapshot->product->name as order_name', 'g.actor_id',
                    'g.reason', 'g.revoked_by', 'g.revocation_reason');
        } else {
            $query->whereNull('e.order_id');
        }

        return $query;
    }

    private function listing(User $actor, User $owner, array $query, bool $staff): JsonResponse
    {
        if (!$staff) Input::fields($query, ['cursor', 'limit']);
        $rows = $this->sources($staff)->where('e.user_id', $owner->id);
        [$page, $next] = $this->tokens->page($rows, $query, ($staff ? 'admin-grants:' : 'member-grants:').$actor->id, true, 'e.id');
        $data = $page->map(self::summary(...))->all();
        if (!$staff) {
            $ids = array_filter(array_column($data, 'styleVersionId'));
            $active = $ids ? $this->styles->usable($owner, $ids, false) : [];
            foreach ($data as &$item) {
                if ($item['styleVersionId'] && $item['status'] === 'active' && !isset($active[$item['styleVersionId']])) {
                    $item['status'] = 'unavailable';
                }
            }
            unset($item);
        }

        return $this->response($data, meta: ['nextCursor' => $next, 'user' => [
            'id' => (string) $owner->id, 'displayName' => $owner->display_name,
        ]]);
    }

    private static function summary(object $row): array
    {
        $status = match (true) {
            $row->revoked_at !== null => 'revoked',
            $row->starts_at > gmdate('Y-m-d H:i:s') => 'scheduled',
            $row->expires_at !== null && $row->expires_at <= gmdate('Y-m-d H:i:s') => 'expired',
            default => 'active',
        };

        return ['id' => (string) $row->id, 'userId' => (string) $row->user_id, 'status' => $status,
            'source' => $row->source_kind ?? 'order', 'sourceId' => isset($row->source_id) ? (string) $row->source_id : null,
            'name' => $row->name ?? $row->order_name ?? '权益', 'typeKey' => $row->type_key,
            'orderId' => $row->order_id === null ? null : (string) $row->order_id,
            'itemNo' => (int) $row->item_no, 'styleVersionId' => $row->entitlement_key === Styles::RIGHT ? $row->variant : null,
            'startsAt' => Input::iso($row->starts_at), 'expiresAt' => Input::iso($row->expires_at),
            'revokedAt' => Input::iso($row->revoked_at)];
    }

    private function detail(User $actor, string $id): array
    {
        $row = $this->sources(true)->where('e.id', $id)->first() ?? throw new ApiError('grant_not_found', 404);
        $owner = $this->owner($actor, (string) $row->user_id);
        $data = self::summary($row) + ['owner' => $owner->display_name,
            'key' => $row->entitlement_key, 'variant' => $row->variant];
        $now = gmdate('Y-m-d H:i:s');
        $other = $this->db->table('ext_shop_entitlements')->where([
            'user_id' => $row->user_id, 'entitlement_key' => $row->entitlement_key, 'variant' => $row->variant,
        ])->where('id', '<>', $id)->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(static fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))->count();
        if ($row->order_id === null) {
            $data += ['actorId' => (string) $row->actor_id, 'reason' => $row->reason, 'productId' => (string) $row->product_id,
                'revokedBy' => $row->revoked_by === null ? null : (string) $row->revoked_by,
                'revocationReason' => $row->revocation_reason];
        }
        if ($version = $data['styleVersionId']) {
            $style = $this->styles->versions([$version], false)[$version] ?? null;
            if ($style === null) {
                $data['equipment'] = 'unavailable';
            } elseif ($style['targetKey'] === PostThemeTarget::KEY) {
                $theme = $this->themes->read((int) $owner->id);
                $data['equipment'] = ($theme['presentation']['versionId'] ?? null) === $version ? 'theme' : 'unused';
            } else {
                $visible = $this->profiles->visibleStyleIds($actor, (int) $owner->id);
                $data['equipment'] = in_array($version, $visible, true)
                    && isset($this->styles->usable($owner, [$version], false)[$version]) ? 'showcase' : 'unused';
            }
            if (($style['authorId'] ?? null) === (string) $owner->id) ++$other;
        }

        return $data + ['otherSources' => $other, 'canRevoke' => $row->source_kind === 'manual' && $row->order_id === null
            && $data['status'] === 'active' && (int) $row->user_id !== (int) $actor->id];
    }
}

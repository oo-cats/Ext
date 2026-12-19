<?php

declare(strict_types=1);

namespace Local\Ext\Wallet;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final class WalletApi extends Api
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Tokens $tokens,
        private readonly WalletQueries $queries,
        private readonly WalletAdjustments $adjustments,
    ) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $resource = $route['resource'];
        if ($resource === 'currencies') {
            self::authorize($actor, 'wallet.manage');

            return $this->currencies($actor, $method, $route['id'] ?? null, $query, $body);
        }

        $audit = isset($route['admin']);
        self::authorize($actor, $audit ? 'wallet.audit' : null);
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        if ($resource === 'adjustments') {
            Input::fields($query, []);
            if ($method === 'GET') {
                return $this->response($this->adjustments->show($actor, $id));
            }
            [$receipt, $created] = $this->adjustments->submit($actor, $id, $body);

            return $this->response($receipt, $created ? 201 : 200);
        }

        $userId = (string) $actor->id;
        if ($audit) {
            $target = $route['userId'] ?? $query['userId'] ?? null;
            $userId = $target === null && $id !== null ? null : Input::id($target, 'userId');
        }
        if ($resource === 'balances') {
            Input::fields($query, ['currencyId']);
            $currency = isset($query['currencyId']) ? Input::id($query['currencyId'], 'currencyId') : null;
            $meta = $audit ? $this->queries->permissions($actor, $userId) : null;

            return $this->response($this->queries->balances($userId, $currency), meta: $meta);
        }

        $auditor = $audit ? $actor : null;
        if ($id !== null) {
            Input::fields($query, $audit ? ['userId'] : []);
            $item = $this->queries->detail($userId, $id, $auditor);

            if (!$auditor) [$item] = $this->queries->withLinks($actor, [$item]);
            return $this->response($item, meta: $this->queries->metadata([$item]));
        }

        Input::fields($query, $audit
            ? ['userId', 'currencyId', 'sourceKind', 'from', 'until', 'limit', 'cursor']
            : ['currencyId', 'sourceKind', 'direction', 'from', 'until', 'limit', 'cursor']);
        [$items, $cursor] = $this->queries->page($userId, $query, $auditor);
        if (!$auditor) $items = $this->queries->withLinks($actor, $items);
        $meta = ['nextCursor' => $cursor] + ($audit ? $this->queries->metadata($items) : []);

        return $this->response($items, meta: $meta);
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

            return $this->response($rows->map(WalletQueries::currency(...))->all(), meta: ['nextCursor' => $next]);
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

            return $this->response(WalletQueries::currency($table->where('code', $code)->first()), 201);
        }

        Input::fields($body, ['expectedRevision', 'name', 'scale', 'enabled'], ['expectedRevision']);
        return $this->db->transaction(function () use ($table, $id, $body): JsonResponse {
            $table->where('id', Input::id($id, 'id'));
            $row = (clone $table)->lockForUpdate()->first() ?? throw new ApiError('currency_not_found', 404);
            if ((int) $row->revision !== Input::integer($body['expectedRevision'], 'expectedRevision')) {
                throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $row->revision]);
            }
            $scale = array_key_exists('scale', $body) ? Input::integer($body['scale'], 'scale', 0, 8) : (int) $row->scale;
            if ($scale !== (int) $row->scale) {
                throw new ApiError('currency_scale_locked');
            }
            $table->update(['scale' => $scale, 'revision' => $row->revision + 1,
                'name' => array_key_exists('name', $body) ? Input::text($body['name'], 'name', 80) : $row->name,
                'enabled' => array_key_exists('enabled', $body) ? Input::flag($body['enabled'], 'enabled') : $row->enabled]);

            return $this->response(WalletQueries::currency($table->first()));
        }, 3);
    }
}

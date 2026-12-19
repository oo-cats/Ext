<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\Guest;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class ReferenceApi extends Api
{
    public function __construct(private readonly StableReferences $references) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        $code = $route['reference'] ?? null;
        if ($method === 'GET') {
            Input::fields($body, []);
            if ($code !== null) {
                Input::fields($query, []);
                $found = $this->references->resolve($actor, [$code]);
                return $this->response($found[$code] ?? throw new ApiError('reference_unavailable', 404));
            }
            if (isset($query['entry'])) {
                if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
                Input::fields($query, ['entry']);
                return $this->response($this->references->choices($actor, Input::id($query['entry'], 'entry')));
            }
            Input::fields($query, ['q','scope']);
            $viewer = Input::option($query['scope'] ?? 'viewer', 'scope', ['public','viewer']) === 'public' ? new Guest() : $actor;
            $term = trim(Input::text($query['q'] ?? '', 'q', 100, true));
            return $this->response($viewer->can('viewForum') ? $this->references->search($viewer, $term) : []);
        }
        Input::fields($query, []);
        if (($route['action'] ?? '') === 'resolve') {
            Input::fields($body, ['codes'], ['codes']);
            $codes = Input::list($body['codes'], 'codes', 50);
            foreach ($codes as $item) {
                if (!is_string($item) || !preg_match('/^[A-Z2-9]{6}$/D', $item)) Input::bad('codes');
            }
            return $this->response(array_values($this->references->resolve($actor, $codes)));
        }
        self::authorize($actor);
        return $this->response($this->references->change($actor, $code, $body));
    }
}

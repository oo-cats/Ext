<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class CoverApi extends Api
{
    public function __construct(private readonly CoverSources $covers) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        if ($method === 'GET') {
            Input::fields($query, ['catalogueId', 'cursor', 'assetId']);
            Input::fields($body, []);
            return $this->response($this->covers->choices($actor,
                isset($query['catalogueId']) ? (int) Input::id($query['catalogueId'], 'catalogueId') : null,
                isset($query['cursor']) ? Input::id($query['cursor'], 'cursor') : null,
                isset($query['assetId']) ? Input::text($query['assetId'], 'assetId', 32) : null));
        }
        Input::fields($query, []);
        if ($method === 'PUT') {
            Input::fields($body, ['allow'], ['allow']);
            return $this->response($this->covers->grant($actor, (int) Input::id($route['catalogue'], 'catalogue'),
                Input::flag($body['allow'], 'allow')));
        }
        if ($method === 'DELETE') {
            Input::fields($body, []);
            $this->covers->withdraw($actor, $route['asset']);
            return $this->response(['assetId' => $route['asset']]);
        }
        return $this->response($this->covers->select($actor, $body), 201);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class CollectionApi extends Api
{
    public function __construct(private readonly Collection $collection) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        Input::fields($query, []);
        $id = Input::id($route['id'], 'id');
        if ($method === 'GET') {
            Input::fields($body, []);

            return $this->response($this->collection->read($actor, $id));
        }

        Input::fields($body, ['status', 'favorite', 'episode']);
        if ($body === []) {
            Input::bad('/');
        }
        if (isset($body['status'])) {
            Input::option($body['status'], 'status', Collection::STATUSES);
        }
        if (isset($body['episode'])) {
            Input::integer($body['episode'], 'episode');
        }
        if (array_key_exists('favorite', $body)) {
            Input::flag($body['favorite'], 'favorite');
        }

        return $this->response($this->collection->patch($actor, $id, $body));
    }
}

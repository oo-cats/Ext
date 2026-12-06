<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class PostActivityApi extends Api
{
    public function __construct(private readonly PostActivity $activity, private readonly PostRatings $ratings, private readonly PostTips $tips) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $id = Input::id($route['id'], 'id');
        if ($method === 'GET') {
            [$page, $cursor] = $this->activity->read($actor, $id, $query);

            return $this->response($page, meta: ['nextCursor' => $cursor]);
        }
        Input::fields($query, []);
        if ($method === 'PUT') {
            return $this->response($this->ratings->save($actor, $id, $body));
        }
        [$receipt, $created] = $this->tips->send($actor, $id, $body);

        return $this->response($receipt, $created ? 201 : 200);
    }
}

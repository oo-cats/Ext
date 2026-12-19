<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class MoveApi extends Api
{
    public function __construct(private readonly PostMoves $moves) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        if ($method === 'GET') {
            Input::fields($body, []);
            return $this->response($this->moves->redirect($actor, (int) Input::id($route['discussion'], 'discussion'),
                (int) Input::id($route['number'], 'number')));
        }
        self::authorize($actor, PostMoves::PERMISSION);
        $actor->assertCan('viewForum');
        $root = (int) Input::id($route['id'], 'id');
        if (isset($route['preview'])) {
            $fields = ['discussionId', 'reason'];
            Input::fields($body, $fields, $fields);
            return $this->response($this->moves->preview($actor, $root, (int) Input::id($body['discussionId'], 'discussionId'),
                trim(Input::text($body['reason'], 'reason', 300))));
        }
        Input::fields($body, ['token'], ['token']);
        return $this->response($this->moves->apply($actor, $root, Input::text($body['token'], 'token', 16384)));
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;

final class RevisionRestoreApi extends Api
{
    public function __construct(private readonly DomainRevisionRestore $restore) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertAdmin();
        Input::fields($query, []);
        Input::fields($body, ['expected'], ['expected']);
        return $this->response($this->restore->restore($actor, (int) Input::id($route['id'], 'id'), Input::object($body['expected'], 'expected')));
    }
}

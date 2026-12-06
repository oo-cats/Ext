<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class TypeApi extends Api
{
    public function __construct(private readonly Rules $rules) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        $actor->assertCan('viewForum');
        $manage = isset($route['admin']);
        if ($manage) {
            self::authorize($actor, 'posts.types.manage');
        }
        if ($method === 'PUT') {
            Input::fields($body, ['expectedRevision', 'rules'], ['expectedRevision', 'rules']);
            $this->rules->save(Input::integer($body['expectedRevision'], 'expectedRevision'), Input::list($body['rules'], 'rules', 256));
        }

        return $this->response($this->rules->directory($actor, $manage));
    }
}

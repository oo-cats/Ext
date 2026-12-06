<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class PostThemeApi extends Api
{
    public function __construct(private readonly PostThemeChoices $choices) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        Input::fields($query, $route['resource'] === 'theme-options' ? ['version'] : []);
        $userId = (int) $actor->id;
        if ($method === 'PUT') {
            Input::fields($body, ['styleVersionId'], ['styleVersionId']);
            $id = $body['styleVersionId'];

            return $this->response($this->choices->save($userId, $id === null ? null : Input::id($id, '/styleVersionId')));
        }

        if ($route['resource'] === 'theme-options') {
            $version = isset($query['version']) ? Input::id($query['version'], 'version') : null;

            return $this->response($this->choices->options($actor, $version), meta: ['current' => $this->choices->read($userId)]);
        }

        return $this->response($this->choices->read($userId));
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class PublicationPresetApi extends Api
{
    public function __construct(private readonly PublicationPresets $presets, private readonly CatalogueGrants $grants) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $key = $route['key'] ?? null;
        if ($method === 'GET') {
            if (!$this->grants->hasAny($actor)) throw new ApiError('permission_denied', 403);
            Input::fields($body, []);
            Input::fields($query, $key === null ? ['before'] : []);
            return $this->response($key === null ? $this->presets->listing($query['before'] ?? null) : $this->presets->get($key));
        }

        if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
        Input::fields($query, []);
        if ($method === 'DELETE') {
            Input::fields($body, ['version'], ['version']);
            $this->presets->remove($key, Input::integer($body['version'], 'version'));
            return $this->response(['deleted' => true]);
        }
        return $this->response($this->presets->save($key, $body));
    }
}

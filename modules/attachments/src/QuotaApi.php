<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class QuotaApi extends Api
{
    public function __construct(private readonly Quota $quota) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        if (!$actor->isAdmin()) {
            throw new ApiError('permission_denied', 403);
        }
        Input::fields($query, []);
        $owner = $route['id'] ?? null;
        if ($owner === null) {
            return $this->response($method === 'PUT' ? $this->quota->configure($body) : $this->quota->defaults());
        }

        $user = User::query()->findOrFail($owner);

        return $this->response($method === 'PUT'
            ? $this->quota->configureUser((int) $user->id, $body)
            : $this->quota->read((int) $user->id));
    }
}

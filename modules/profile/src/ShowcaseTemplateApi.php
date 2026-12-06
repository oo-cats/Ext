<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class ShowcaseTemplateApi extends Api
{
    public function __construct(private readonly ShowcaseTemplates $templates) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        if (!$actor->isAdmin()) {
            throw new ApiError('permission_denied', 403);
        }
        $action = $route['action'] ?? null;
        if (!isset($route['key'])) {
            if ($method === 'GET') {
                Input::fields($query, ['q', 'state', 'limit', 'cursor']);
                [$items, $cursor] = $this->templates->page($query);

                return $this->response($items, meta: ['nextCursor' => $cursor]);
            }
            Input::fields($query, []);
            Input::fields($body, ['key', 'version', ...ShowcaseTemplateDraft::FIELDS], ['name', 'source']);
            $key = isset($body['key']) ? self::key($body['key']) : null;
            $version = isset($body['version']) ? Input::integer($body['version'], 'version') : null;

            return $this->response($this->templates->create($key, $version, $body), 201);
        }
        $key = self::key($route['key']);
        $version = Input::integer((int) $route['version'], 'version');
        if ($action === 'releases') {
            Input::fields($query, ['limit', 'cursor']);
            [$items, $cursor] = $this->templates->releasePage($key, $version, $query);

            return $this->response($items, meta: ['nextCursor' => $cursor]);
        }
        Input::fields($query, []);
        if ($method === 'GET') {
            return $this->response($this->templates->detail($key, $version));
        }
        $templateId = Input::id($body['templateId'] ?? null, 'templateId');
        if ($method === 'DELETE') {
            Input::fields($body, ['templateId', 'revision'], ['revision']);
            $this->templates->delete($key, $version, $templateId, Input::integer($body['revision'], 'revision'));

            return $this->response(null);
        }
        if ($action === 'archive') {
            Input::fields($body, ['templateId', 'revision', 'archived'], ['revision', 'archived']);

            return $this->response($this->templates->setArchived($key, $version, $templateId,
                Input::integer($body['revision'], 'revision'), Input::flag($body['archived'], 'archived')));
        }
        if ($action === 'publications') {
            Input::fields($body, ['templateId', 'revision'], ['revision']);

            return $this->response($this->templates->publish($actor, $key, $version, $templateId, Input::integer($body['revision'], 'revision')));
        }
        if ($action === 'active') {
            Input::fields($body, ['templateId', 'releaseId'], ['releaseId']);
            $release = $body['releaseId'] === null ? null : Input::id($body['releaseId'], 'releaseId');

            return $this->response($this->templates->setActive($actor, $key, $version, $templateId, $release));
        }
        Input::fields($body, ['templateId', 'revision', ...ShowcaseTemplateDraft::FIELDS], ['revision', 'name', 'source']);
        return $this->response($this->templates->save($key, $version, $templateId, Input::integer($body['revision'], 'revision'), $body));
    }

    private static function key(mixed $key): string
    {
        $key = Input::typeKey($key, 'key');
        if ($key === Templates::CUSTOM_SHELL || !str_starts_with($key, 'custom.')) {
            Input::bad('key');
        }

        return $key;
    }
}

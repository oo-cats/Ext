<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class PostCleanupApi extends Api
{
    public function __construct(private readonly PostCleanup $cleanup) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor, PostCleanup::PERMISSION);
        $actor->assertCan('viewForum');
        if ($method === 'GET') {
            Input::fields($query, ['action', 'userId', 'discussionId', 'limit', 'cursor'], ['action']);
            if (!isset($query['userId']) && !isset($query['discussionId'])) Input::bad('userId', 'required_field');
            [$page, $nextCursor] = $this->cleanup->page($actor, $query);
            return $this->response($page, meta: compact('nextCursor'));
        }
        Input::fields($query, []);
        if (isset($route['preview'])) {
            $fields = ['action', 'postIds', 'reason'];
            Input::fields($body, $fields, $fields);
            $action = Input::option($body['action'], 'action', ['hide', 'restore']);
            $ids = array_map(static fn ($id) => Input::id($id, 'postIds'), Input::list($body['postIds'], 'postIds', 20));
            if (!$ids || count($ids) !== count(array_unique($ids))) Input::bad('postIds');
            $reason = trim(Input::text($body['reason'], 'reason', 300));
            return $this->response($this->cleanup->preview($actor, $action, $ids, $reason));
        }
        Input::fields($body, ['token'], ['token']);
        return $this->response($this->cleanup->apply($actor, Input::text($body['token'], 'token', 16384)));
    }
}

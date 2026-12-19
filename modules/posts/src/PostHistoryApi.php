<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

final class PostHistoryApi extends Api
{
    public function __construct(private readonly RevisionHistory $history, private readonly ConnectionInterface $db) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        Input::fields($body, []);
        Input::fields($query, isset($route['revision']) ? [] : ['before']);
        $id = Input::id($route['id'], 'id');

        return $this->db->transaction(function () use ($id, $route, $actor, $query): JsonResponse {
            $post = PostHistory::visible($actor)->find($id) ?? throw new ApiError('post_not_found', 404);
            $actor->assertCan('edit', $post);
            if (isset($route['revision'])) {
                $commit = $this->history->get(PostHistory::KIND, $id, (int) Input::id($route['revision'], 'revision'));
                if (!$commit['published']) throw new ApiError('revision_not_found', 404);
                unset($commit['authorId']);
                return $this->response($commit + [
                    'headId' => $this->history->head(PostHistory::KIND, $id),
                    'currentContent' => (string) $post->content,
                ]);
            }

            $before = isset($query['before']) ? (int) Input::id($query['before'], 'before') : null;
            $rows = $this->history->log(PostHistory::KIND, $id, $before, 21);
            $page = array_slice($rows, 0, 20);
            $nextCursor = count($rows) > 20 ? (string) end($page)['id'] : null;
            $names = User::query()->whereVisibleTo($actor)->whereIntegerInRaw('id', array_filter(array_column($page, 'authorId')))
                ->pluck('username', 'id');
            foreach ($page as &$row) {
                $row['authorName'] = $names[$row['authorId']] ?? null;
                if ($row['authorName'] === null) $row['authorId'] = null;
            }
            return $this->response($page, meta: compact('nextCursor'));
        });
    }
}

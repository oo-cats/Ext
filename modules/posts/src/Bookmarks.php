<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final class Bookmarks extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        Input::fields($body, []);
        Input::fields($query, $method === 'GET' ? ['cursor', 'limit'] : []);
        $owned = $this->db->table('ext_post_bookmarks')->where('user_id', $actor->id);
        if ($method === 'DELETE') {
            // A user may always remove their own bookmark, even after losing access to the post.
            $owned->where('post_id', Input::id($route['id'], 'id'))->delete();
            return $this->response(['bookmarked' => false]);
        }

        $visible = Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')
            ->where('posts.type', CommentPost::$type)->whereRelation('discussion', 'discussions.hidden_at', null);
        if ($method === 'PUT') {
            $id = Input::id($route['id'], 'id');
            $this->db->transaction(function () use ($actor, $visible, $id): void {
                if (!$visible->where('posts.id', $id)->toBase()->sharedLock()->first(['posts.id'])) {
                    throw new ApiError('post_not_found', 404);
                }
                $this->db->table('ext_post_bookmarks')->upsert([[
                    'user_id' => $actor->id, 'post_id' => $id, 'created_at' => gmdate('Y-m-d H:i:s'),
                ]], ['user_id', 'post_id'], ['post_id']);
            }, 3);
            return $this->response(['bookmarked' => true]);
        }

        [$rows, $nextCursor] = $this->tokens->page($owned, $query, 'bookmarks:'.$actor->id, true);
        $posts = $visible->whereIntegerInRaw('posts.id', $rows->pluck('post_id')->all())
            ->with('discussion:id,title')->get(['posts.id', 'posts.discussion_id', 'posts.type', 'posts.number'])->keyBy('id');
        $page = $rows->map(static function (object $row) use ($posts): array {
            $post = $posts->get($row->post_id);
            $item = ['id' => (string) $row->post_id, 'savedAt' => Input::iso($row->created_at)];
            if (!$post?->discussion) return $item;

            return $item + ['discussionId' => (string) $post->discussion_id, 'title' => $post->discussion->title,
                'number' => (int) $post->number];
        })->values()->all();
        return $this->response($page, meta: compact('nextCursor'));
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class AssignmentApi extends Api
{
    public function __construct(private readonly Assignments $assignments) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $book = isset($route['manuscript']) ? (int) Input::id($route['manuscript'], 'manuscript') : null;
        if ($method === 'GET') {
            Input::fields($body, []);
            $required = $book ? ['chapterId'] : [];
            Input::fields($query, ['before', ...$required], $required);
            $before = isset($query['before']) ? (int) Input::id($query['before'], 'before') : null;
            $chapter = $book ? Input::text($query['chapterId'], 'chapterId', 48) : null;
            return $this->response($this->assignments->listing($actor, $book, $chapter, $before));
        }
        Input::fields($query, []);
        if ($book) return $this->response($this->assignments->invite($actor, $book, $body), 201);
        $id = (int) Input::id($route['assignment'], 'assignment');
        return $this->response($this->assignments->change($actor, $id, $method === 'DELETE', $body));
    }
}

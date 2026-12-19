<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class PublicationApi extends Api
{
    public function __construct(private readonly TagDocuments $tags, private readonly PublicationPlans $plans, private readonly ChapterFiles $chapters) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if (isset($route['chapter'])) {
            self::authorize($actor);
            Input::fields($body, []);
            Input::fields($query, []);
            $data = $this->chapters->retry($actor, $route['edition'], $route['chapter']);
            return $this->response($data, $data['status'] === 'ready' ? 200 : 202);
        }
        if ($method === 'GET') Input::fields($body, []);
        else self::authorize($actor);
        if (isset($route['catalogue'])) {
            self::authorize($actor);
            Input::fields($query, []);
            $book = (int) Input::id($route['catalogue'], 'catalogue');
            if (isset($route['trial'])) return $this->response($this->plans->preview($actor, $book, $body));
            if ($method === 'GET') return $this->response($this->plans->read($actor, $book));
            if ($method === 'PUT') return $this->response($this->plans->update($actor, $book, $body));
            return $this->response($this->plans->request($actor, $book, $body), 202);
        }
        if (isset($route['tagId'])) {
            $tag = (int) Input::id($route['tagId'], 'tagId');
            if ($method === 'PUT') {
                Input::fields($query, []);
                return $this->response($this->tags->update($actor, $tag, $body));
            }
            if (isset($route['settings'])) {
                self::authorize($actor);
                Input::fields($query, ['before']);
                return $this->response($this->tags->settings($actor, $tag, isset($query['before']) ? (int) Input::id($query['before'], 'before') : null));
            }
            Input::fields($query, ['book','after','issue']);
            return $this->response($this->tags->documents($actor, $tag, isset($query['book']) ? (int) Input::id($query['book'], 'book') : null,
                isset($query['after']) ? (int) Input::id($query['after'], 'after') : 0, isset($query['issue']) ? IssueSchedule::period($query['issue']) : null));
        }
        Input::fields($query, ['tagIds'], ['tagIds']);
        $list = explode(',', Input::text($query['tagIds'], 'tagIds', 400));
        $ids = array_map(static fn ($v) => (int) Input::id($v, 'tagIds'), Input::list($list, 'tagIds', 20));
        return $this->response(['items' => $this->tags->summaries($actor, $ids)]);
    }
}

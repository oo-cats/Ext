<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class EditionApi extends Api
{
    public function __construct(private readonly Catalogues $catalogues, private readonly Editions $editions) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        $id = isset($route['catalogue']) ? (int) Input::id($route['catalogue'], 'catalogue') : null;
        $edition = $route['edition'] ?? null;
        if ($method === 'GET' && ($edition || !$id || isset($route['list']))) {
            Input::fields($body, []);
            if ($edition) {
                Input::fields($query, []);
                $entry = isset($route['entry']) ? (int) Input::id($route['entry'], 'entry') : null;
                return $this->response($this->editions->read($actor, $edition, $entry));
            }
            Input::fields($query,['before','manage','manuscriptId']);
            $before = isset($query['before']) ? Input::text($query['before'],'before',32) : null;
            $manage = ($query['manage'] ?? '') === '1';
            if (!$id && $manage) {
                self::authorize($actor);
                return $this->response($this->catalogues->listing($actor,$before ? (int) Input::id($before,'before') : null));
            }
            $mid = isset($query['manuscriptId']) ? (int) Input::id($query['manuscriptId'],'manuscriptId') : null;
            return $this->response($this->editions->listing($actor,$id,$before,$manage,$mid));
        }
        self::authorize($actor);
        Input::fields($query, []);
        if ($method === 'GET') return $this->response($this->catalogues->draft($actor, $id));
        if ($edition) {
            Input::fields($body, []);
            return $this->response($this->editions->change($actor, $edition));
        }
        return $id ? $this->response($this->catalogues->settings($actor,$id,$body))
            : $this->response($this->catalogues->create($actor,$body),201);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class TemplateApi extends Api
{
    public function __construct(private readonly Templates $templates, private readonly \Local\Ext\Common\EditorHistory $history) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if (!isset($route['admin'])) {
            self::authorize($actor);
            Input::fields($query, ['tagIds']);

            return $this->response($this->templates->effective($actor, Rules::tagIds(self::csv($query['tagIds'] ?? '', 'tagIds'))));
        }
        self::authorize($actor, 'posts.types.manage');
        if (isset($route['history'])) {
            Input::fields($query, isset($route['id']) ? ['tagIds'] : ['tagIds', 'before'], ['tagIds']);
            $subject = TemplateHistory::subject(self::tagGroup(self::csv($query['tagIds'], 'tagIds')));
            if (isset($route['id'])) {
                return $this->response($this->history->read($actor, TemplateHistory::KIND, $subject, (int) Input::id($route['id'], 'id')));
            }
            [$items, $meta] = $this->history->page($actor, TemplateHistory::KIND, $subject,
                isset($query['before']) ? (int) Input::id($query['before'], 'before') : null);
            return $this->response($items, meta: $meta);
        }
        if ($method === 'GET') {
            if ($query === []) {
                return $this->response(['templates' => $this->templates->configured()]);
            }
            Input::fields($query, ['tagIds'], ['tagIds']);

            return $this->response($this->templates->read(self::tagGroup(self::csv($query['tagIds'], 'tagIds'))));
        }
        Input::fields($query, []);
        if ($method === 'POST') {
            Input::fields($body, ['tagIds', 'expectedSelection', 'source'], ['tagIds', 'expectedSelection', 'source']);

            return $this->response(['html' => $this->templates->preview($actor, self::tagGroup($body['tagIds']),
                Input::text($body['expectedSelection'], 'expectedSelection', 112),
                Input::text($body['source'], 'source', 63000, true))]);
        }
        $fields = ['tagIds', 'expectedSelection', 'expectedRevision', 'source'];
        Input::fields($body, [...$fields, 'bountyLimits', 'fromRevision', 'expectedHead'], $fields);
        $revision = $body['expectedRevision'];
        if ($revision !== null && (!is_string($revision) || !preg_match('/^[a-f0-9]{32}$/D', $revision))) {
            Input::bad('expectedRevision');
        }
        $source = $body['source'] === null ? null : Input::text($body['source'], 'source', 63000, true);
        $selection = $source === null ? null : Input::text($body['expectedSelection'], 'expectedSelection', 112);

        $limits = array_key_exists('bountyLimits', $body) ? Input::list($body['bountyLimits'], 'bountyLimits', 100) : null;

        return $this->response($this->templates->save($actor, self::tagGroup($body['tagIds']), $selection, $revision, $source, $limits,
            isset($body['fromRevision']) ? (int) Input::id($body['fromRevision'], 'fromRevision') : null,
            isset($body['expectedHead']) ? (int) Input::id($body['expectedHead'], 'expectedHead') : null));
    }

    private static function tagGroup(mixed $input): array
    {
        $ids = Rules::tagIds($input, 'tagIds', 16);

        return $ids;
    }

    private static function csv(mixed $value, string $field): array
    {
        $value = Input::text($value, $field, 2000, true);

        return $value === '' ? [] : explode(',', $value);
    }
}

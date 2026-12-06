<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class TemplateApi extends Api
{
    public function __construct(private readonly Templates $templates) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if (!isset($route['admin'])) {
            self::authorize($actor);
            Input::fields($query, ['tagIds']);

            return $this->response($this->templates->effective($actor, Rules::tagIds(self::csv($query['tagIds'] ?? '', 'tagIds'))));
        }
        self::authorize($actor, 'posts.types.manage');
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
        Input::fields($body, [...$fields, 'bountyLimits'], $fields);
        $revision = $body['expectedRevision'];
        if ($revision !== null && (!is_string($revision) || !preg_match('/^[a-f0-9]{32}$/D', $revision))) {
            Input::bad('expectedRevision');
        }
        $source = $body['source'] === null ? null : Input::text($body['source'], 'source', 63000, true);
        $selection = $source === null ? null : Input::text($body['expectedSelection'], 'expectedSelection', 112);

        $limits = array_key_exists('bountyLimits', $body) ? Input::list($body['bountyLimits'], 'bountyLimits', 100) : null;

        return $this->response($this->templates->save($actor, self::tagGroup($body['tagIds']), $selection, $revision, $source, $limits));
    }

    private static function tagGroup(mixed $input): array
    {
        $ids = Rules::tagIds($input, 'tagIds', 16);
        if ($ids === []) {
            Input::bad('tagIds', 'post_template_tags_required');
        }

        return $ids;
    }

    private static function csv(mixed $value, string $field): array
    {
        $value = Input::text($value, $field, 2000, true);

        return $value === '' ? [] : explode(',', $value);
    }
}

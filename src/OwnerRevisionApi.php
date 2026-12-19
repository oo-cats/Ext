<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Profile\Profiles;
use Local\Ext\Style\Styles;

final class OwnerRevisionApi extends Api
{
    public function __construct(private readonly RevisionHistory $history, private readonly DomainRevisionRestore $restore,
        private readonly ConnectionInterface $db, private readonly Profiles $profiles, private readonly Styles $styles) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        $style = isset($route['styleId']);
        self::authorize($actor, $style ? 'styles.design' : null);
        $kind = $style ? 'style' : 'profile';
        $subject = $style ? Input::id($route['styleId'], 'styleId') : (string) $actor->id;
        if ($style && !$this->styles->canEditDraft($actor, $subject)) {
            throw new ApiError('style_not_found', 404);
        }

        $id = isset($route['revisionId']) ? (int) Input::id($route['revisionId'], 'revisionId') : null;
        Input::fields($query, $id === null ? ['before'] : []);
        Input::fields($body, $method === 'POST' ? ['expected'] : [], $method === 'POST' ? ['expected'] : []);
        if ($id === null) {
            $before = isset($query['before']) ? (int) Input::id($query['before'], 'before') : null;
            $rows = $this->history->log($kind, $subject, $before, 21);
            $page = array_slice($rows, 0, 20);
            return $this->response($page, meta: ['nextCursor' => count($rows) > 20 ? (string) end($page)['id'] : null]);
        }
        if ($method === 'POST') {
            $expected = Input::object($body['expected'], 'expected');
            return $this->response($this->db->transaction(function () use ($actor, $kind, $subject, $id, $expected, $style): array {
                $this->restore->restorePublished($actor, $kind, $subject, $id, $expected);
                return $style ? Styles::draft($this->styles->design($actor, $subject)) : $this->profiles->draft((int) $subject);
            }, 3));
        }

        $commit = $this->history->get($kind, $subject, $id);
        if (!$commit['published']) {
            throw new ApiError('revision_not_found', 404);
        }
        return $this->response($commit + ['restore' => $this->restore->availability($actor, $commit + compact('kind', 'subject'))]);
    }
}

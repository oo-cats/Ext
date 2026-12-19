<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Posts\Documents\Rules;

final class BountyApi extends Api
{
    public function __construct(private readonly Bounties $bounties, private readonly Policy $policy,
        private readonly Tokens $tokens) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $action = $route['action'] ?? null;
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        if (!isset($route['admin'])) {
            $actor->assertCan('viewForum');
            if ($action === 'inbox') {
                [$rows, $next] = $this->bounties->inbox($actor, $query, $this->tokens);
                return $this->response($rows, meta: ['nextCursor' => $next]);
            }
            return $this->response(match ($action) {
                'options' => $this->options($actor, $query),
                'award' => $this->bounties->award($actor, $id, $body),
                'publish-requests' => $this->receipt($actor, $route['requestId']),
                default => $this->bounties->detail($actor, $id),
            });
        }
        if ($action === 'config') {
            self::authorize($actor, 'posts.types.manage');

            return $this->response($this->policy->adminConfig());
        }
        self::authorize($actor, 'bounty.manage');
        if ($id !== null) {
            $retry = $action === 'retry-refund';
            Input::fields($body, $retry ? ['expectedRevision'] : ['expectedRevision', 'reason'],
                $retry ? ['expectedRevision'] : ['expectedRevision', 'reason']);
            $reason = $retry ? null : trim(Input::text($body['reason'], 'reason', 1000));
            return $this->response($this->bounties->admin($actor, $id, $retry,
                Input::integer($body['expectedRevision'], 'expectedRevision'), $reason));
        }
        Input::fields($query, ['status', 'limit', 'cursor']);
        [$items, $cursor] = $this->bounties->adminRows($actor, $query, $this->tokens);

        return $this->response($items, meta: ['nextCursor' => $cursor]);
    }

    private function options(User $actor, array $query): array
    {
        Input::fields($query, ['tagIds']);
        $tags = Input::text($query['tagIds'] ?? '', 'tagIds', 2000, true);

        return $this->policy->view($actor, Rules::tagIds($tags === '' ? [] : explode(',', $tags)));
    }

    private function receipt(User $actor, string $id): array
    {
        self::authorize($actor);

        return $this->bounties->receipt($actor, Input::requestId($id));
    }
}

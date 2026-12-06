<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\Guest;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class ProfileApi extends Api
{
    public function __construct(private readonly Profiles $profiles, private readonly Showcases $showcases,
        private readonly ProfileActivity $activity) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if (($route['action'] ?? null) === 'preview-activity') {
            self::authorize($actor);
            Input::fields($query, ['tab', 'audience'], ['tab', 'audience']);
            $tab = Input::option($query['tab'], 'tab', ['posts', 'discussions']);
            $viewer = Input::option($query['audience'], 'audience', ['owner', 'guest']) === 'owner' ? $actor : new Guest();

            return $this->response(['tab' => $tab, 'items' => $this->activity->read($actor, $viewer, $tab)]);
        }
        if (isset($route['type'])) {
            self::authorize($actor);
            $type = $route['type'];
            Input::fields($query, in_array($type, ['recent', 'ownPosts'], true) ? ['q', 'scope', 'offset'] : ['q', 'offset']);
            $scope = Input::option($query['scope'] ?? 'all', 'scope', ['all', 'topics', 'replies']);
            $offset = $query['offset'] ?? '0';
            if (!is_string($offset) || !preg_match('/^(?:0|[1-9][0-9]{0,4})$/D', $offset)) {
                Input::bad('offset');
            }
            [$rows, $hasMore] = $this->showcases->options($actor, $type, $scope,
                trim(Input::text($query['q'] ?? '', 'q', 80, true)), (int) $offset);
            return $this->response($rows, meta: ['hasMore' => $hasMore && (int) $offset + Showcases::PAGE_SIZE <= 99999]);
        }
        $action = $route['action'] ?? null;
        Input::fields($query, $action === 'draft' && $method === 'GET' ? ['editor'] : []);
        if (isset($route['id'])) {
            $id = (int) $route['id'];
            return $this->response(isset($route['appearance'])
                ? $this->profiles->appearance($actor, $id) : $this->profiles->read($actor, $id, $route['tabId'] ?? null));
        }

        self::authorize($actor);
        $id = (int) $actor->id;
        return match ($action) {
            'draft' => $method === 'GET' ? $this->response($this->profiles->draft($id,
                includeCatalog: Input::option($query['editor'] ?? '0', 'editor', ['0', '1']) === '0')) : $this->save($id, $body),
            'showcase-catalog' => $this->response($this->profiles->showcaseCatalog($actor)),
            'preview' => $this->preview($actor, $body),
            'publications' => $this->publish($id, $body),
        };
    }

    private function save(int $id, array $body): JsonResponse
    {
        Input::fields($body, ['revision', 'profile'], ['revision', 'profile']);

        return $this->response($this->profiles->save($id, Input::integer($body['revision'], 'revision', 0),
            ProfileDocument::normalize($body['profile'])));
    }

    private function preview(User $actor, array $body): JsonResponse
    {
        Input::fields($body, ['profile', 'audience'], ['profile', 'audience']);
        $owner = Input::option($body['audience'], 'audience', ['owner', 'guest']) === 'owner';
        $viewer = $owner ? $actor : new Guest();
        $profile = null;
        if ($viewer->can('viewForum')) {
            $document = ProfileDocument::normalize($body['profile']);
            $this->profiles->validateBackground($actor, $document);
            $profile = ProfileDocument::visible($document, $owner);
        }

        return $this->response($this->profiles->project($profile, $viewer, (int) $actor->id, previewStorage: !$owner));
    }

    private function publish(int $id, array $body): JsonResponse
    {
        Input::fields($body, ['revision'], ['revision']);

        return $this->response($this->profiles->publish($id, Input::integer($body['revision'], 'revision')));
    }
}

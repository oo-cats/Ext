<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class ShowcaseStorageApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Profiles $profiles,
        private readonly ShowcaseStorage $storage) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $id = Input::requestId($route['cardId']);
        if ($method === 'GET') {
            Input::fields($body, []);
            Input::fields($query, ['templateKey', 'templateVersion'], ['templateKey', 'templateVersion']);
            $version = $query['templateVersion'];
            if (!is_string($version) || !preg_match('/^[1-9][0-9]{0,9}$/D', $version)) {
                Input::bad('templateVersion');
            }
            $identity = self::identity($query['templateKey'], (int) $version);
            [$card, $definition, $published] = $this->profiles->storageCard($actor, $id, $identity, false);
            $state = $this->storage->read((int) $actor->id, $card, $definition);

            return $this->response(self::withPending($state, $definition, $published));
        }

        Input::fields($query, []);
        Input::fields($body, ['templateKey', 'templateVersion', 'expectedRevision', 'changes', 'remove'],
            ['templateKey', 'templateVersion', 'expectedRevision']);
        $identity = self::identity($body['templateKey'], $body['templateVersion']);
        $revision = Input::integer($body['expectedRevision'], 'expectedRevision', 0);
        $changes = Input::object($body['changes'] ?? [], 'changes');
        if (count($changes) > ShowcaseStorage::MAX_KEYS) {
            Input::bad('changes', 'showcase_storage_limit');
        }
        $remove = Input::list($body['remove'] ?? [], 'remove', ShowcaseStorage::MAX_KEYS);

        $state = $this->db->transaction(function () use ($actor, $id, $identity, $revision, $changes, $remove): array {
            $owner = User::query()->lockForUpdate()->findOrFail($actor->id);
            [$card, $definition, $published] = $this->profiles->storageCard($owner, $id, $identity, true);
            $state = $this->storage->write((int) $owner->id, $card, $definition, $revision, $changes, $remove);

            return self::withPending($state, $definition, $published);
        }, 3);

        return $this->response($state);
    }

    private static function identity(mixed $key, mixed $version): string
    {
        return Input::typeKey($key, 'templateKey').'@'.Input::integer($version, 'templateVersion');
    }

    private static function withPending(array $state, array $definition, array|object $published): array
    {
        return $state + ['pending' => ShowcaseStorage::published($state['values'], $definition)
            !== ShowcaseStorage::published($published, $definition)];
    }
}

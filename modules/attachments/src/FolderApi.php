<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class FolderApi extends Api
{
    public function __construct(private readonly FolderTree $tree) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $owner = (int) $actor->id;
        Input::fields($query, []);
        if (($route['view'] ?? null) === 'paths') {
            Input::fields($body, ['path', 'kind'], ['path']);
            $kind = Input::option($body['kind'] ?? 'all', 'kind', ['all', 'image', 'audio', 'document']);
            $path = Input::text($body['path'], 'path', (FolderTree::MAX_DEPTH + 1) * 256);

            return $this->response($this->tree->suggest($owner, $path, Kind::tryFrom($kind)));
        }

        if ($method === 'GET') {
            return $this->response($this->tree->list($owner));
        }
        if ($method === 'DELETE') {
            Input::fields($body, []);
            $id = Input::id($route['folder'], 'folderId');
            $this->tree->delete($owner, $id);

            return $this->response(['id' => $id]);
        }

        Input::fields($body, ['folderId', 'name'], $method === 'POST' ? ['name'] : []);
        if ($body === []) {
            Input::bad('name', 'required_field');
        }
        $folder = array_key_exists('folderId', $body) ? FolderTree::id($body['folderId']) : null;
        $name = array_key_exists('name', $body) ? AttachmentName::entry($body['name']) : null;
        if ($method === 'POST') {
            return $this->response($this->tree->create($owner, $folder ?? FolderTree::ROOT, $name), 201);
        }

        return $this->response(isset($route['folder'])
            ? $this->tree->updateFolder($owner, Input::id($route['folder'], 'folderId'), $folder, $name)
            : $this->tree->updateFile($owner, $route['attachment'], $folder, $name));
    }
}

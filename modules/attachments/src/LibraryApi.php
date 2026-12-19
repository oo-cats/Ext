<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final class LibraryApi extends Api
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Tokens $tokens,
        private readonly UrlGenerator $url,
        private readonly Attachments $files,
        private readonly References $references,
        private readonly Quota $quota,
        private readonly FolderTree $tree,
    ) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        if ($method === 'GET') {
            Input::fields($query, ['kind', 'state', 'folderId', 'q', 'limit', 'cursor']);
            $owner = (int) $actor->id;
            $kind = Input::option($query['kind'] ?? 'image', 'kind', ['all', 'image', 'audio', 'document']);
            $state = Input::option($query['state'] ?? 'active', 'state', ['active', 'library', 'trash']);
            $files = $this->files->owned($owner, Kind::tryFrom($kind))
                ->join('ext_attachment_entries as entry', 'entry.attachment_id', '=', 'ext_attachments.id')
                ->where('entry.user_id', $owner)
                ->select('ext_attachments.*', 'entry.name', 'entry.folder_id');
            if (array_key_exists('folderId', $query)) {
                $folder = FolderTree::id($query['folderId']);
                $this->tree->assertFolder($owner, $folder);
                $files->where('entry.folder_id', $folder);
            }
            if (array_key_exists('q', $query)) {
                $search = trim(Input::text($query['q'], 'q', 255));
                if (!mb_check_encoding($search, 'UTF-8')) {
                    Input::bad('q');
                }
                $files->whereRaw("name LIKE ? ESCAPE '!'", [AttachmentName::pattern($search)]);
            }
            if ($state === 'trash') {
                $files->whereNotNull('trashed_at');
            } else {
                $files->whereNull('trashed_at');
                if ($state === 'active') {
                    $files->whereNull('restricted_at');
                }
            }
            [$rows, $next] = $this->tokens->page($files, $query, "attachments:$owner:$kind:$state",
                descending: true, column: 'ext_attachments.id', time: $state === 'trash' ? 'trashed_at' : 'uploaded_at');
            if ($state === 'active') {
                return $this->response($rows->map(fn ($row) => $this->view($row))->all(), meta: ['nextCursor' => $next]);
            }
            $inUse = $state !== 'trash' ? array_fill_keys($this->references->inUse($rows->pluck('id')->all()), true) : [];

            return $this->response($rows->map(fn ($row) => $this->view($row, isset($inUse[$row->id])))->all(),
                meta: ['nextCursor' => $next, 'quota' => $this->quota->read($owner)]);
        }

        Input::fields($body, []);
        Input::fields($query, []);
        $kind = match ($route['kind']) {
            'images' => Kind::Image,
            'audio' => Kind::Audio,
            'documents' => Kind::Document,
        };
        $id = $route['id'];
        $restore = $method === 'POST';

        return $this->db->transaction(function () use ($actor, $kind, $id, $restore): JsonResponse {
            $file = $this->files->owned((int) $actor->id, $kind)->where('id', $id);
            $row = (clone $file)->lockForUpdate()->first() ?? throw new ApiError('attachment_not_found', 404);
            if ($restore && $row->trashed_at !== null) {
                $file->update(['trashed_at' => null]);
            } elseif (!$restore && $row->trashed_at === null) {
                if ($this->references->inUse([$id]) !== []) {
                    throw new ApiError('attachment_in_use');
                }
                $file->update(['trashed_at' => gmdate('Y-m-d H:i:s')]);
            }

            return $this->response(['id' => $id, 'state' => $restore ? 'active' : 'trash']);
        }, 3);
    }

    private function view(object $row, ?bool $inUse = null): array
    {
        $kind = Kind::from($row->kind);
        $url = $row->trashed_at === null && $row->restricted_at === null
            ? $this->url->to('api')->path('ext/attachments/'.$kind->segment().'/'.$row->id) : null;
        $file = [
            'id' => $row->id, 'kind' => $kind->value, 'filename' => $row->filename, 'mime' => $row->mime, 'bytes' => (int) $row->bytes,
            'name' => $row->name, 'folderId' => (string) $row->folder_id,
            'url' => $url,
            'thumbnailUrl' => $kind === Kind::Image && $url !== null ? $url.'/thumbnail' : null,
        ];
        if ($inUse === null) return $file;

        return $file + [
            'uploadedAt' => $row->uploaded_at === '1970-01-01 00:00:00' ? null : Input::iso($row->uploaded_at),
            'trashedAt' => $row->trashed_at === null ? null : Input::iso($row->trashed_at),
            'inUse' => $inUse, 'restricted' => $row->restricted_at !== null,
        ];
    }
}

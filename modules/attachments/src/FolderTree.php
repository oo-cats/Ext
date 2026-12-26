<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class FolderTree
{
    public const ROOT = '0';
    public const MAX_FOLDERS = 512;
    public const MAX_DEPTH = 12;

    public function __construct(private ConnectionInterface $db, private Quota $quota, private ?AudioTitles $titles = null) {}

    public static function id(mixed $value): string
    {
        return $value === self::ROOT ? self::ROOT : Input::id($value, 'folderId');
    }

    public function entries(int $owner): Builder
    {
        return $this->db->table('ext_attachment_entries')->where('ext_attachment_entries.user_id', $owner);
    }

    private function folders(int $owner): Builder
    {
        return $this->entries($owner)->whereNull('attachment_id');
    }

    public function list(int $owner): array
    {
        return $this->folders($owner)->orderBy('name')->get()->map(self::folderView(...))->all();
    }

    public function assertFolder(int $owner, string $folder): void
    {
        if ($folder !== self::ROOT && !$this->folders($owner)->where('id', $folder)->exists()) {
            throw new ApiError('attachment_folder_not_found', 404);
        }
    }

    /** The upload transaction holds the owner's quota lock. Never rename a member's existing file. */
    public function importDirectory(int $owner, string $name): string
    {
        $name = AttachmentName::entry($name);
        $entry = $this->sibling($owner, self::ROOT, $name)->first(['id', 'attachment_id']);
        if ($entry) {
            return $entry->attachment_id === null ? (string) $entry->id : self::ROOT;
        }
        if ($this->folders($owner)->count() >= self::MAX_FOLDERS) {
            return self::ROOT;
        }

        return (string) $this->entries($owner)->insertGetId(['user_id' => $owner, 'folder_id' => self::ROOT, 'name' => $name]);
    }

    public function create(int $owner, string $folder, string $name): array
    {
        return $this->db->transaction(function () use ($owner, $folder, $name): array {
            $this->quota->lock($owner);
            $folders = $this->folders($owner)->get(['id', 'folder_id'])->keyBy('id')->all();
            if (count($folders) >= self::MAX_FOLDERS) {
                throw new ApiError('attachment_folder_limit');
            }
            $this->checkDepth($folders, $folder);
            $this->checkName($owner, $folder, $name);
            $id = $this->entries($owner)->insertGetId(['user_id' => $owner, 'folder_id' => $folder, 'name' => $name]);

            return ['id' => (string) $id, 'folderId' => $folder, 'name' => $name];
        }, 3);
    }

    public function updateFolder(int $owner, string $id, ?string $folder, ?string $name): array
    {
        return $this->db->transaction(function () use ($owner, $id, $folder, $name): array {
            $this->quota->lock($owner);
            $entry = $this->folders($owner)->where('id', $id)->first() ?? throw new ApiError('attachment_folder_not_found', 404);
            if ($folder !== null && $folder !== (string) $entry->folder_id) {
                $tree = $this->folders($owner)->get(['id', 'folder_id'])->keyBy('id')->all();
                $this->checkDepth($tree, $folder, $id);
            }

            return ['id' => $id, ...$this->updateEntry($owner, $entry, $folder, $name)];
        }, 3);
    }

    public function delete(int $owner, string $id): void
    {
        $this->db->transaction(function () use ($owner, $id): void {
            $this->quota->lock($owner);
            $this->assertFolder($owner, $id);
            if ($this->entries($owner)->where('folder_id', $id)->exists()) {
                throw new ApiError('attachment_folder_not_empty');
            }
            $this->folders($owner)->where('id', $id)->delete();
        }, 3);
    }

    public function updateFile(int $owner, string $id, ?string $folder, ?string $name): array
    {
        return $this->db->transaction(function () use ($owner, $id, $folder, $name): array {
            $this->quota->lock($owner);
            if ($this->db->table('ext_attachments')->where(['id' => $id, 'user_id' => $owner])->whereNull('trashed_at')
                ->lockForUpdate()->first(['id']) === null) {
                throw new ApiError('attachment_not_found', 404);
            }
            $entry = $this->entries($owner)->where('attachment_id', $id)->first() ?? throw new ApiError('attachment_not_found', 404);
            if ($folder !== null) {
                $this->assertFolder($owner, $folder);
            }

            return ['id' => $id, ...$this->updateEntry($owner, $entry, $folder, $name)];
        }, 3);
    }

    private function updateEntry(int $owner, object $entry, ?string $folder, ?string $name): array
    {
        $folder ??= (string) $entry->folder_id;
        $name ??= $entry->name;
        $this->checkName($owner, $folder, $name, (string) $entry->id);
        $this->entries($owner)->where('id', $entry->id)->update(['folder_id' => $folder, 'name' => $name]);

        return ['name' => $name, 'folderId' => $folder];
    }

    private function checkDepth(array $folders, string $parent, ?string $subject = null): void
    {
        $depth = 1;
        for ($id = $parent; $id !== self::ROOT; $id = (string) $folder->folder_id) {
            if ($id === $subject) {
                throw new ApiError('attachment_folder_cycle');
            }
            $folder = $folders[$id] ?? throw new ApiError('attachment_folder_not_found', 404);
            if (++$depth > self::MAX_DEPTH) {
                throw new ApiError('attachment_path_too_deep');
            }
        }
        if ($subject === null) {
            return;
        }
        $children = [];
        foreach ($folders as $row) {
            $children[$row->folder_id][] = $row->id;
        }
        $pending = [[$subject, $depth]];
        while ($pending !== []) {
            [$id, $level] = array_pop($pending);
            if ($level > self::MAX_DEPTH) {
                throw new ApiError('attachment_path_too_deep');
            }
            foreach ($children[$id] ?? [] as $child) {
                $pending[] = [$child, $level + 1];
            }
        }
    }

    private function checkName(int $owner, string $folder, string $name, ?string $except = null): void
    {
        $siblings = $this->sibling($owner, $folder, $name);
        if ($except !== null) {
            $siblings->where('id', '!=', $except);
        }
        if ($siblings->exists()) {
            throw new ApiError('attachment_name_conflict', 409, '/name');
        }
    }

    private function sibling(int $owner, string $folder, string $name): Builder
    {
        return $this->entries($owner)->where(['folder_id' => $folder, 'name' => $name]);
    }

    /** Called after checking the parent and inserting the attachment, under the owner's quota lock. */
    public function place(int $owner, string $folder, string $id, ?string $filename, Kind $kind): array
    {
        $initial = $name = AttachmentName::initial($filename, $kind, $id);
        $suffix = substr($id, 0, 8);
        while ($this->sibling($owner, $folder, $name)->exists()) {
            $name = AttachmentName::suffix($initial, $suffix);
            $suffix = bin2hex(random_bytes(6));
        }
        $this->entries($owner)->insert(['user_id' => $owner, 'folder_id' => $folder, 'attachment_id' => $id, 'name' => $name]);

        return ['name' => $name, 'folderId' => $folder];
    }

    public function location(int $owner, string $id): array
    {
        $entry = $this->entries($owner)->where('attachment_id', $id)->first(['name', 'folder_id'])
            ?? throw new ApiError('attachment_not_found', 404);

        return ['name' => $entry->name, 'folderId' => (string) $entry->folder_id];
    }

    /** An optional projection provides display titles for audio files that have music metadata. */
    public function suggest(int $owner, string $path, ?Kind $kind): array
    {
        if (!str_starts_with($path, '/') || !mb_check_encoding($path, 'UTF-8')) {
            Input::bad('path');
        }
        $parts = explode('/', substr($path, 1), self::MAX_DEPTH + 2);
        $prefix = array_pop($parts);
        if (count($parts) > self::MAX_DEPTH || mb_strlen($prefix) > 255) {
            Input::bad('path');
        }
        $folder = self::ROOT;
        $base = '/';
        foreach ($parts as $part) {
            $entry = $this->sibling($owner, $folder, AttachmentName::entry($part, 'path'))->whereNull('attachment_id')->first(['id', 'name']);
            if ($entry === null) {
                return [];
            }
            $folder = (string) $entry->id;
            $base .= $entry->name.'/';
        }

        $matches = $this->entries($owner)->where('folder_id', $folder)
            ->leftJoin('ext_attachments as asset', 'asset.id', '=', 'ext_attachment_entries.attachment_id')
            ->whereNull('asset.trashed_at')->whereNull('asset.restricted_at');
        if ($prefix !== '') {
            $matches->whereRaw("name LIKE ? ESCAPE '!'", [AttachmentName::pattern($prefix, true)]);
        }
        if ($kind !== null) {
            $matches->where(static fn (Builder $query) => $query->whereNull('attachment_id')->orWhere('asset.kind', $kind->value));
        }
        $columns = ['ext_attachment_entries.id', 'name', 'attachment_id', 'asset.kind'];
        if ($this->titles && ($kind === null || $kind === Kind::Audio)) {
            $matches->leftJoinSub($this->titles->query($this->db), 'track', 'track.id', '=', 'asset.id');
            $columns[] = 'track.title as track_title';
        }

        return $matches->orderBy('name')->limit(10)->get($columns)
            ->map(static function (object $row) use ($base): array {
                $folder = $row->attachment_id === null;

                return ['type' => $folder ? 'folder' : 'file', 'id' => $folder ? (string) $row->id : $row->attachment_id,
                    'name' => $row->name, 'kind' => $row->kind, 'path' => $base.$row->name.($folder ? '/' : ''),
                    ...(!isset($row->track_title) ? [] : ['trackTitle' => $row->track_title])];
            })->all();
    }

    private static function folderView(object $entry): array
    {
        return ['id' => (string) $entry->id, 'name' => $entry->name, 'folderId' => (string) $entry->folder_id];
    }
}

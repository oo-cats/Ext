<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;

final readonly class AttachmentModeration
{
    public function __construct(private ConnectionInterface $db, private References $references) {}

    public function read(User $actor, string $id, bool $moderator, bool $lock): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new ApiError('target_not_found', 404);
        }
        $query = $this->db->table('ext_attachments')->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null || (!$moderator && ($row->trashed_at !== null ||
            ((int) $row->user_id !== (int) $actor->id && !$this->references->allowed($actor, $id))))) {
            throw new ApiError('target_not_found', 404);
        }

        return ['version' => (string) $row->moderation_revision, 'hidden' => $row->restricted_at !== null,
            'ownerId' => $row->user_id === null ? null : (string) $row->user_id, 'kind' => $row->kind,
            'trashed' => $row->trashed_at !== null, 'bytes' => (int) $row->bytes, 'mime' => $row->mime,
            'label' => implode(' · ', [$row->filename ?? $row->kind, $row->mime, $row->bytes.' B'])];
    }

    public function change(string $id, bool $hidden): void
    {
        $this->db->table('ext_attachments')->where('id', $id)
            ->increment('moderation_revision', 1, ['restricted_at' => $hidden ? gmdate('Y-m-d H:i:s') : null]);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use RuntimeException;

final readonly class Cleanup
{
    private const RETENTION = 7 * 86400;

    public function __construct(
        private ConnectionInterface $db,
        private BlobStore $blobs,
        private Quota $quota,
        private References $references,
    ) {}

    public function work(int $limit): array
    {
        $expired = $this->reclaimable()->whereNotExists($this->db->table('ext_attachment_refs')
            ->selectRaw('1')->whereColumn('attachment_id', 'ext_attachments.id'))
            ->orderBy('trashed_at')->orderBy('id')->limit($limit)->pluck('id');
        $removed = 0;
        foreach ($expired as $id) {
            $removed += (int) $this->purgeExpired($id);
        }

        $due = $this->blobs->query()->where('collect_after', '<=', gmdate('Y-m-d H:i:s'))
            ->orderBy('collect_after')->orderBy('id')->limit($limit)->pluck('id');
        $collected = $deferred = 0;
        foreach ($due as $id) {
            match ($this->collect((int) $id)) {
                'deleted' => $collected++,
                'retry' => $deferred++,
                default => null,
            };
        }

        return ['attachments' => $removed, 'originals' => $collected, 'deferred' => $deferred];
    }

    private function reclaimable(): Builder
    {
        return $this->db->table('ext_attachments')->where(static fn (Builder $files) => $files
            ->where('trashed_at', '<=', gmdate('Y-m-d H:i:s', time() - self::RETENTION))->orWhereNull('user_id'));
    }

    public function purgeExpired(string $id): bool
    {
        $candidate = $this->reclaimable()->where('id', $id)->first(['blob_id', 'user_id']);
        if ($candidate === null) {
            return false;
        }

        return $this->db->transaction(function () use ($id, $candidate): bool {
            // Same lock order as upload: original, account, attachment.
            $blob = $this->blobs->query()->where('id', $candidate->blob_id)->lockForUpdate()->first(['id']);
            if ($blob === null) {
                return false;
            }
            $usage = $candidate->user_id === null ? null : $this->quota->lock((int) $candidate->user_id);
            $file = $this->reclaimable()->where('id', $id)->lockForUpdate()->first();
            if ($file === null || $file->user_id !== $candidate->user_id || $this->references->inUse([$id]) !== []) {
                return false;
            }

            $this->db->table('ext_attachments')->where('id', $id)->delete();
            if ($usage !== null) {
                $this->quota->adjust($usage, Kind::from($file->kind), -(int) $file->bytes);
            }
            $this->blobs->query()->where('id', $blob->id)->update(['collect_after' => gmdate('Y-m-d H:i:s')]);

            return true;
        }, 3);
    }

    public function collect(int $id): string
    {
        return $this->db->transaction(function () use ($id): string {
            $original = $this->blobs->query()->where('id', $id);
            $blob = (clone $original)->where('collect_after', '<=', gmdate('Y-m-d H:i:s'))->lockForUpdate()->first();
            if ($blob === null) {
                return 'skipped';
            }
            if ($this->db->table('ext_attachments')->where('blob_id', $id)->lockForUpdate()->first(['id']) !== null) {
                $original->update(['collect_after' => null]);

                return 'retained';
            }

            if (!$this->blobs->remove($blob)) {
                $original->update(['collect_after' => gmdate('Y-m-d H:i:s', time() + 300)]);

                return 'retry';
            }
            if ($original->delete() !== 1) {
                throw new RuntimeException('The locked attachment original could not be removed.');
            }

            return 'deleted';
        }, 3);
    }
}

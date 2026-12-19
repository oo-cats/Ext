<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** Immutable content and one published branch per business object. */
final readonly class RevisionHistory
{
    public function __construct(private ConnectionInterface $db) {}

    public function head(string $kind, string $subject): ?int
    {
        $id = $this->heads($kind, $subject)->value('commit_id');

        return $id === null ? null : (int) $id;
    }

    public function commit(string $kind, string $subject, ?int $parent, array $snapshot, ?int $author, ?string $recordedAt = null): int
    {
        return $this->db->transaction(function () use ($kind, $subject, $parent, $snapshot, $author, $recordedAt): int {
            if ($parent !== null && $this->commits($kind, $subject)->where('id', $parent)->sharedLock()->first(['id']) === null) {
                throw new ApiError('revision_parent_mismatch', 409);
            }
            $content = Input::json($snapshot);
            $digest = hash('sha256', $content);
            $this->db->table('ext_revision_blobs')->insertOrIgnore(['digest' => $digest, 'content' => $content]);

            return (int) $this->db->table('ext_revision_commits')->insertGetId([
                'kind' => $kind, 'subject' => $subject, 'parent_id' => $parent, 'digest' => $digest,
                'author_id' => $author, 'created_at' => $recordedAt ?? gmdate('Y-m-d H:i:s'),
            ]);
        });
    }

    public function advance(string $kind, string $subject, ?int $expected, int $commit): void
    {
        $this->db->transaction(function () use ($kind, $subject, $expected, $commit): void {
            $current = $this->lockHead($kind, $subject);
            if ($current === $commit) {
                return;
            }
            if ($current !== $expected) {
                throw new ApiError('revision_conflict', 409, meta: ['head' => $current]);
            }
            $candidate = $this->commits($kind, $subject)->where('id', $commit)->lockForUpdate()->first(['parent_id', 'published']);
            if (!$candidate || $candidate->published ||
                ($candidate->parent_id === null ? null : (int) $candidate->parent_id) !== $expected) {
                throw new ApiError('revision_parent_mismatch', 409);
            }
            $this->commits($kind, $subject)->where('id', $commit)->update(['published' => true]);
            $this->heads($kind, $subject)->update(['commit_id' => $commit]);
        });
    }

    /** Direct publication for modules whose existing business operation authorizes publication. */
    public function publish(string $kind, string $subject, array $snapshot, ?int $author = null, ?string $recordedAt = null): int
    {
        return $this->db->transaction(function () use ($kind, $subject, $snapshot, $author, $recordedAt): int {
            $parent = $this->lockHead($kind, $subject);
            $id = $this->commit($kind, $subject, $parent, $snapshot, $author, $recordedAt);
            $this->commits($kind, $subject)->where('id', $id)->update(['published' => true]);
            $this->heads($kind, $subject)->update(['commit_id' => $id]);

            return $id;
        });
    }

    public function get(string $kind, string $subject, int $commit): array
    {
        return $this->getMany($kind, $subject, [$commit])[$commit] ?? throw new ApiError('revision_not_found', 404);
    }

    /** Return content for an authorized selection. Callers own subject and revision visibility. */
    public function getMany(string $kind, string $subject, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->commits($kind, $subject)
            ->join('ext_revision_blobs as blob', 'blob.digest', '=', 'ext_revision_commits.digest')
            ->whereIntegerInRaw('ext_revision_commits.id', $ids)->get(['ext_revision_commits.*', 'blob.content']);
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->id] = self::metadata($row) + [
                'snapshot' => json_decode($row->content, true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        return $result;
    }

    /** List published commit metadata, newest first, without loading content blobs. */
    public function log(string $kind, string $subject, ?int $before = null, int $limit = 20): array
    {
        return $this->commits($kind, $subject)->where('published', true)
            ->when($before !== null, static fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(max(1, min($limit, 100)))->get()->map(self::metadata(...))->all();
    }

    /** Erase an owned stream when its source is permanently deleted. Identical blobs may belong to other streams. */
    public function forget(string $kind, string $subject): void
    {
        $this->db->transaction(function () use ($kind, $subject): void {
            $this->lockHead($kind, $subject);
            $digests = $this->commits($kind, $subject)->distinct()->orderBy('digest')->pluck('digest');
            $this->heads($kind, $subject)->delete();
            $this->commits($kind, $subject)->delete();
            foreach ($digests->chunk(250) as $chunk) {
                $this->db->table('ext_revision_blobs')->whereIn('digest', $chunk->values()->all())
                    ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ext_revision_commits')
                        ->whereColumn('ext_revision_commits.digest', 'ext_revision_blobs.digest'))->delete();
            }
        });
    }

    private function lockHead(string $kind, string $subject): ?int
    {
        $this->db->table('ext_revision_heads')->upsert([['kind' => $kind, 'subject' => $subject]], ['kind', 'subject'], ['subject']);
        $id = $this->heads($kind, $subject)->lockForUpdate()->value('commit_id');

        return $id === null ? null : (int) $id;
    }

    private function heads(string $kind, string $subject): Builder
    {
        return $this->db->table('ext_revision_heads')->where(['kind' => $kind, 'subject' => $subject]);
    }

    private function commits(string $kind, string $subject): Builder
    {
        return $this->db->table('ext_revision_commits')->where(['kind' => $kind, 'subject' => $subject]);
    }

    public static function metadata(object $row): array
    {
        return ['id' => (int) $row->id, 'parentId' => $row->parent_id === null ? null : (int) $row->parent_id,
            'authorId' => $row->author_id === null ? null : (int) $row->author_id, 'createdAt' => $row->created_at,
            'published' => (bool) $row->published, 'digest' => $row->digest];
    }
}

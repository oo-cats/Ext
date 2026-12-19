<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Failure;

final readonly class DomainRevisionRestore
{
    public function __construct(private ConnectionInterface $db, private RevisionTypes $types, private RevisionHistory $history) {}

    public function availability(User $actor, array $commit): array
    {
        try {
            $editor = $this->types->editor($commit['kind']);
            $expected = $editor->restoreState($actor, $commit['subject'], $commit['snapshot'], false);
            $expected['headId'] = $this->history->head($commit['kind'], $commit['subject']);
            return ['available' => true, 'expected' => $expected];
        } catch (ApiError|Failure $error) {
            return ['available' => false, 'reason' => $error->reason];
        }
    }

    public function restore(User $actor, int $id, array $expected): array
    {
        $actor->assertAdmin();
        $row = $this->db->table('ext_revision_commits')->where('id', $id)->where('published', true)->first(['kind', 'subject'])
            ?? throw new ApiError('revision_not_found', 404);
        return $this->restorePublished($actor, $row->kind, $row->subject, $id, $expected);
    }

    public function restorePublished(User $actor, string $kind, string $subject, int $id, array $expected): array
    {
        if (!$this->types->published($actor, $kind)->where(['id' => $id, 'subject' => $subject])->exists()) {
            throw new ApiError('revision_not_found', 404);
        }
        $editor = $this->types->editor($kind);
        $commit = $this->history->get($kind, $subject, $id);
        if (!$commit['published']) {
            throw new ApiError('revision_not_found', 404);
        }
        return $this->db->transaction(function () use ($actor, $commit, $kind, $subject, $editor, $expected): array {
            $actual = $editor->restoreState($actor, $subject, $commit['snapshot'], true);
            $head = $this->db->table('ext_revision_heads')->where(['kind' => $kind, 'subject' => $subject])
                ->lockForUpdate()->value('commit_id');
            $actual['headId'] = $head === null ? null : (int) $head;
            ksort($actual);
            ksort($expected);
            if ($expected !== $actual) {
                throw new ApiError('revision_restore_conflict', 409);
            }
            $revision = $editor->restoreDraft($actor, $subject, $commit['snapshot'], $actual);
            return ['state' => 'draft', 'kind' => $kind, 'subject' => $subject, 'draftRevision' => $revision];
        }, 3);
    }
}

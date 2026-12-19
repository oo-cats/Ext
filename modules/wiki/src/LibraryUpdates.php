<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Console\AbstractCommand;
use Flarum\Discussion\Discussion;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\MemberNotices;

final class LibraryUpdates extends AbstractCommand
{
    public function __construct(private readonly ConnectionInterface $db)
    {
        parent::__construct();
    }

    /** Publishing records one job, regardless of the number of readers. A newer release supersedes pending alerts. */
    public static function enqueue(Discussion $entry, int $head): void
    {
        $entry->getConnection()->table('ext_wiki_follow_updates')->upsert([[
            'discussion_id' => $entry->id, 'commit_id' => $head, 'after_user_id' => 0,
        ]], ['discussion_id'], ['commit_id', 'after_user_id']);
    }

    protected function configure(): void
    {
        $this->setName('ext:wiki:notify-followers')->setDescription('Queue alerts for readers of updated documents');
    }

    protected function fire(): int
    {
        for ($i = 0; $i < 10 && $this->batch(); ++$i) {
            // Each batch commits separately to release the queue and subscription locks.
        }

        \Local\Ext\Common\Operations::finished('followers');
        return 0;
    }

    public function batch(?int $discussionId = null): bool
    {
        return $this->db->transaction(function () use ($discussionId): bool {
            $queue = $this->db->table('ext_wiki_follow_updates');
            $job = (clone $queue)->when($discussionId, fn ($q) => $q->where('discussion_id', $discussionId))
                ->orderBy('discussion_id')->lock('for update skip locked')->first();
            if ($job === null) {
                return false;
            }
            $id = (string) $job->discussion_id;
            $members = $this->db->table('ext_wiki_follows')->where('discussion_id', $id)
                ->where('user_id', '>', $job->after_user_id)->where('read_commit_id', '!=', $job->commit_id)
                ->orderBy('user_id')->limit(100)->sharedLock()->get(['user_id', 'read_commit_id']);
            foreach ($members as $member) {
                MemberNotices::record($this->db, $member->user_id, LibraryNotice::KIND, $id, [
                    'title' => '关注的文档已更新 · #'.$id, 'revisionId' => (string) $job->commit_id,
                    'route' => 'ext.wiki.history', 'routeParams' => [
                        'entry' => $id, 'revision' => (string) $job->commit_id, 'from' => (string) $member->read_commit_id,
                    ],
                ], replace: true);
            }
            $queue->where('discussion_id', $id);
            if ($members->count() < 100) {
                $queue->delete();
            } else {
                $queue->update(['after_user_id' => $members->last()->user_id]);
            }

            return true;
        }, 3);
    }
}

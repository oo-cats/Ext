<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Log\LoggerInterface;

/** Claim due proofs independently so a pending review cannot block other manuscripts. */
final readonly class IssueWorker
{
    public function __construct(private ConnectionInterface $db, private IssuePlans $plans,
        private IssuePublication $publication, private LoggerInterface $logger) {}

    private function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $row = $this->db->table(IssuePlans::TABLE)->where('available_at', '<=', gmdate('Y-m-d H:i:s'))
                ->orderBy('available_at')->orderBy('id')->lock('for update skip locked')->first();
            if (!$row) return null;
            $row->lease = bin2hex(random_bytes(16));
            $this->db->table(IssuePlans::TABLE)->where('id', $row->id)->update([
                'lease' => $row->lease, 'available_at' => gmdate('Y-m-d H:i:s', time() + 300),
            ]);
            return $row;
        }, 3);
    }

    private function run(object $row): void
    {
        $id = $row->catalogue_id;
        $actor = User::find($row->publisher_id);
        if (!$actor || !$actor->can('viewForum')) throw new ApiError('permission_denied', 403);
        if ($row->state === 'scheduled' || $row->state === 'ready') {
            $this->publication->act($actor, $id, $row->id, 'approve',
                ['version' => $row->version, 'proofId' => $row->proof_id], $row->lease);
        } elseif ($row->state === 'failed' && $row->proof_id) {
            $this->db->transaction(function () use ($id, $row, $actor): void {
                $this->plans->book($id, true);
                $locked = $this->plans->find($id, $row->id, true);
                if ($locked && $locked->lease === $row->lease) $this->publication->retry($actor, $locked);
            }, 3);
        } elseif (!$row->proof_id && in_array($row->state, ['editing','held','skipped','failed'], true)) {
            $this->publication->produce($actor, $row, bin2hex(random_bytes(16)));
        } else {
            throw new ApiError('issue_conflict');
        }
    }

    private function failure(object $row, \Throwable $error): void
    {
        $reason = $error instanceof ApiError ? $error->reason : 'publication_check_failed';
        $schedule = Input::decode($row->schedule);
        $next = null;
        $now = gmdate('Y-m-d H:i:s');
        if (in_array($reason, ['renderer_pending','cover_archive_missing','board_unavailable'], true) && $now < $row->release_at) {
            $next = min($row->release_at, gmdate('Y-m-d H:i:s', time() + min(900, 60 * ($row->attempts + 1))));
        } elseif ((!$error instanceof ApiError || $error->status >= 500) && $row->attempts < 2) {
            $next = gmdate('Y-m-d H:i:s', time() + 120);
        }
        $skip = $reason === 'issue_empty' && ($schedule['empty'] ?? 'hold') === 'skip';
        $this->db->transaction(function () use ($row, $next, $reason, $skip): void {
            $changes = ['error' => $reason, 'lease' => null, 'attempts' => min(250, $row->attempts + 1), 'available_at' => $next];
            if (!$next) {
                $state = $row->proof_id ? ($row->state === 'failed' ? 'failed' : 'ready') : 'held';
                $changes += ['state' => $skip ? 'skipped' : $state, 'automatic' => false,
                    'approval' => null, 'approved_by' => null, 'approved_at' => null, 'version' => $row->version + 1];
            }
            $changed = $this->db->table(IssuePlans::TABLE)->where(['id' => $row->id, 'lease' => $row->lease])->update($changes);
            if ($changed && !$next && !$skip) IssueNotice::editor($this->db, $row, '稿本需要复核');
        });
        $this->logger->warning('Publication preparation postponed', ['manuscript' => $row->id, 'reason' => $reason]);
    }

    public function due(int $limit = 3): int
    {
        $deadline = microtime(true) + 10;
        $count = 0;
        while ($count < $limit && microtime(true) < $deadline && ($row = $this->claim())) {
            ++$count;
            try {
                $this->run($row);
            } catch (\Throwable $error) {
                $this->failure($row, $error);
            }
        }
        IssueNotice::distribute($this->db);
        return $count;
    }
}

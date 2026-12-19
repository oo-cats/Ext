<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Log\LoggerInterface;

/** A lease belongs to one approved plan generation. No catalogue locks are held while reading source posts. */
final readonly class PublicationWorker
{
    public function __construct(private ConnectionInterface $db, private IssuePlans $rows,
        private PublicationPlans $plans, private IssuePublication $publication, private CatalogueGrants $grants,
        private ExportPlan $sources, private LoggerInterface $logger) {}

    public function due(int $limit = 3): int
    {
        $deadline = microtime(true) + 12;
        $count = 0;
        while ($count < $limit && microtime(true) < $deadline && ($plan = $this->claim())) {
            ++$count;
            try {
                $this->process($plan);
            } catch (\Throwable $e) {
                $reason = $e instanceof ApiError ? $e->reason : 'publication_check_failed';
                $this->logger->warning('Publication check failed', ['catalogue' => $plan->catalogue_id, 'reason' => $reason]);
                $retry = (!$e instanceof ApiError || $e->status >= 500) && $plan->attempts < 2;
                $this->owned($plan)->update(['lease' => null, 'state' => $retry ? 'active' : 'review',
                    'checked_at' => gmdate('Y-m-d H:i:s'), 'result' => $reason, 'attempts' => $plan->attempts + 1,
                    'available_at' => gmdate('Y-m-d H:i:s', time() + 60 * (1 + $plan->attempts))]);
            }
        }
        return $count;
    }

    private function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $now = gmdate('Y-m-d H:i:s');
            $plan = $this->db->table(PublicationPlans::TABLE)->where('state', 'active')->where('available_at', '<=', $now)
                ->orderBy('available_at')->orderBy('catalogue_id')->lock('for update skip locked')->first();
            if (!$plan) return null;
            $plan->lease = bin2hex(random_bytes(16));
            $this->db->table(PublicationPlans::TABLE)->where('catalogue_id', $plan->catalogue_id)
                ->update(['lease' => $plan->lease, 'available_at' => gmdate('Y-m-d H:i:s', time() + 300)]);
            return $plan;
        }, 3);
    }

    private function owned(object $plan)
    {
        return $this->db->table(PublicationPlans::TABLE)->where(['catalogue_id' => $plan->catalogue_id,
            'generation' => $plan->generation, 'lease' => $plan->lease, 'state' => 'active']);
    }

    private function process(object $plan): void
    {
        $actor = User::find($plan->publisher_id);
        if (!$actor || !$actor->can('viewForum')) throw new ApiError('permission_denied', 403);
        $this->grants->requirePublish($actor, $plan->catalogue_id);
        $s = Input::decode($plan->schedule);
        $now = gmdate('Y-m-d H:i:s');
        if ($s['target'] === 'new') {
            if ($now < $plan->next_at) {
                // Checking the calendar does not open a future issue ahead of an editor's explicit choice.
                $this->owned($plan)->update(['lease' => null, 'slot_utc' => null, 'checked_at' => $now,
                    'available_at' => $plan->next_at, 'result' => 'upcoming']);
                return;
            }
            $this->db->transaction(function () use ($actor, $plan): void {
                $book = $this->rows->book($plan->catalogue_id, true);
                if (!$this->owned($plan)->lockForUpdate()->first(['catalogue_id'])) return;
                $this->plans->openNext($actor, $book, $plan);
            }, 3);
            return;
        }

        // Catch up a single missed check, preserving the original anchor even after a short month.
        $date = $plan->period_key;
        if ($plan->next_at <= $now) {
            $current = IssueSchedule::current($s, time());
            $start = IssueSchedule::dates($current, $s)['starts_at'];
            $date = IssueSchedule::current($s, strtotime($start.' UTC') - 1);
        }
        $span = IssueSchedule::dates($date, $s);
        $result = $this->check($actor, $plan, $s, $span);
        $next = $span['cutoff_at'] > $now ? $date : $span['next'];
        $nextAt = IssueSchedule::dates($next, $s)['cutoff_at'];
        $this->owned($plan)->update(['lease' => null, 'slot_utc' => null, 'attempts' => 0, 'checked_at' => $now,
            'result' => $result, 'period_key' => $next, 'next_at' => $nextAt, 'available_at' => $nextAt]);
    }

    private function check(User $actor, object $plan, array $s, array $span): string
    {
        $basis = Input::decode($plan->basis);
        $row = $this->rows->find($plan->catalogue_id, (int) $basis['manuscriptId'], false, true);
        if (!$row) throw new ApiError('manuscript_missing', 404);
        if ($row->proof_id || $row->lease) return 'edition_pending';
        $selection = $basis['selection'];
        if (!hash_equals($basis['scope'], $this->sources->issueScope($actor, $selection))) {
            throw new ApiError('publication_review_required');
        }
        $result = $this->sources->issueSelection($actor, $selection, (object) ($span + ['locked_at' => null]));
        if ($result['overflow']) throw new ApiError('export_scope_too_large', 422);
        if (!$result['total']) {
            if ($s['empty'] === 'skip') return 'skipped';
            throw new ApiError('issue_empty', 422);
        }
        $manifest = $this->plans->snapshot($actor, $result['selection'], $basis['template']);
        $row->label = $basis['meta']['label'];
        $row->note = $basis['meta']['note'];
        $row->issue_date = $basis['meta']['date'] ?? $row->issue_date;
        $manifest['catalogueRevision'] = $plan->revision_id;
        $manifest['title'] = $selection['title'];
        $manifest['issue'] = ['period' => substr($row->issue_date ?? '', 0, 7), 'label' => $row->label,
            'revision' => $row->last_number + 1];
        $row->schedule = Input::json($s + ['scope' => $basis['scope']]);
        $row->cutoff_at = $span['cutoff_at'];
        $row->release_at = $span['release_at'];
        $row->plan_generation = $plan->generation;
        $row->automatic = $s['approval'] === 'auto' && ($s['follow']
            || ($basis['review'] ?? []) == PublicationContent::basis($manifest)['review']);
        // Reusing an approved revision never replaces a newer working draft.
        return $this->publication->stage($actor, $row, $manifest, $selection['cover'] ?? null,
            bin2hex(random_bytes(16)), null, $plan);
    }
}

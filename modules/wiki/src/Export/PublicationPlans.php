<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** A single approved calendar. Opening a new manuscript and checking an existing one share the same windows. */
final readonly class PublicationPlans
{
    public const TABLE = 'ext_wiki_publication_plans';

    public function __construct(private ConnectionInterface $db, private CatalogueGrants $grants,
        private IssuePlans $rows, private Catalogues $books, private Manuscripts $manuscripts,
        private PdfTemplates $templates, private ExportPlan $sources, private CoverSources $covers,
        private SettingsRepositoryInterface $settings, private ExportJobs $jobs) {}

    public function read(User $actor, int $id): array
    {
        $this->grants->requirePublish($actor, $id);
        $row = $this->rows->plan($id);
        if (!$row) {
            $zone = $this->settings->get('timezone', 'UTC');
            return ['state' => 'manual', 'generation' => 0, 'schedule' => null,
                'zone' => in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC'];
        }
        $s = Input::decode($row->schedule);
        $basis = Input::decode($row->basis);
        return ['generation' => (int) $row->generation, 'state' => $row->state, 'schedule' => $s, 'zone' => $s['zone'],
            'revisionId' => (int) $row->revision_id, 'manuscriptId' => $basis['manuscriptId'],
            'mine' => $row->publisher_id == $actor->id, 'nextAt' => Input::iso($row->next_at),
            'checkedAt' => Input::iso($row->checked_at), 'result' => $row->result,
            'upcoming' => IssueSchedule::upcoming($s, $row->period_key)];
    }

    /** Only the approved structure and rendering choices are persisted, never a preview of suggested matches. */
    private function prepare(User $actor, int $id, array $body): array
    {
        $this->grants->requirePublish($actor, $id);
        Input::fields($body, ['expectedGeneration','signature','revisionId','manuscriptId','schedule'],
            ['revisionId','schedule']);
        $s = PublicationSchedule::validate(Input::object($body['schedule'], 'schedule'));
        $mid = isset($body['manuscriptId']) ? Input::id($body['manuscriptId'], 'manuscriptId') : null;
        $reuse = $s['target'] === 'reuse';
        if ($reuse && $s['bindCurrent']) Input::bad('bindCurrent');
        if (($reuse || $s['bindCurrent']) && !$mid) Input::bad('manuscriptId');
        $book = $this->rows->book($id);
        $row = $mid ? $this->rows->issue($actor, $book, (int) $mid) : null;
        $revision = $reuse ? $row->head_id : $book->head_id;
        if ($revision !== $body['revisionId']) throw new ApiError('catalogue_conflict');
        $basis = ['manuscriptId' => $mid];
        $selection = $reuse ? Input::decode($row->draft)['selection'] : $this->books->selection($actor, $book);
        $basis['template'] = $reuse ? Input::decode($row->template) : $this->templates->freeze($selection['template']);
        $basis['scope'] = $this->sources->issueScope($actor, $selection);
        $basis['selection'] = $selection;
        if ($reuse) $basis['meta'] = ['label' => $row->label, 'note' => $row->note, 'date' => $row->issue_date];
        if ($s['bindCurrent']) {
            $selection = Input::decode($row->draft)['selection'];
            $basis['firstScope'] = $this->sources->issueScope($actor, $selection);
            $basis['firstVersion'] = $row->version;
        }
        $span = IssueSchedule::dates($s['start'], $s);
        $sample = $this->sources->issueSelection($actor, $selection, (object) ($span + ['locked_at' => null]));
        $ids = BookOutline::ids($sample['selection']);
        if (count($sample['titles']) !== count($ids)) throw new ApiError('export_access_changed', 403);
        $guest = new Guest();
        $sample['guest'] = !$ids ? null : $guest->can('viewForum')
            && ExportPlan::documents($guest)->whereIntegerInRaw('discussions.id', $ids)->count() === count($ids);
        $basis['approvedContent'] = ['review' => [], 'replies' => []];
        $selectedReplies = array_column($sample['selection']['chapters'], 'replies');
        if ($ids && ($selectedReplies || ($reuse && $s['approval'] === 'auto' && !$s['follow']))) {
            $template = $s['bindCurrent'] ? Input::decode($row->template) : $basis['template'];
            $manifest = $this->snapshot($actor, $sample['selection'], $template);
            $basis['approvedContent'] = PublicationContent::basis($manifest);
            $sample['guest'] = (bool) $this->jobs->permitted($guest, [ExportJobs::scope($manifest)]);
        }
        $sample['signature'] = hash('sha256', Input::json([$id, $revision, $s, $basis]));
        $sample['upcoming'] = IssueSchedule::upcoming($s, $s['start']);
        return [$sample, $basis, $s];
    }

    public function preview(User $actor, int $id, array $body): array
    {
        return $this->prepare($actor, $id, $body)[0];
    }

    /** Covers are captured at cutoff, after selecting the pages and before enqueueing. */
    public function snapshot(User $actor, array $selection, array $template): array
    {
        unset($selection['cover']);
        $selection['approvedTemplate'] = $template;
        return $this->db->transaction(fn () => $this->jobs->freeze($actor, $selection));
    }

    private function lock(User $actor, int $id, array $body): array
    {
        $book = $this->rows->book($id, true);
        $this->grants->requirePublish($actor, $id, true);
        $prior = $this->rows->plan($id, true);
        $generation = (int) ($prior->generation ?? 0);
        if ($generation !== ($body['expectedGeneration'] ?? null)) {
            throw new ApiError('publication_plan_changed', 409, meta: compact('generation'));
        }
        return [$book, $prior, $generation + 1];
    }

    public function update(User $actor, int $id, array $body): array
    {
        $pause = Input::flag($body['pause'] ?? false, 'pause');
        $prepared = null;
        if ($pause) {
            Input::fields($body, ['pause','expectedGeneration'], ['expectedGeneration']);
        } else {
            $prepared = $this->prepare($actor, $id, $body);
            if (!hash_equals($prepared[0]['signature'], Input::text($body['signature'] ?? null, 'signature', 64))) {
                throw new ApiError('export_preview_changed');
            }
        }
        $this->db->transaction(function () use ($actor, $id, $body, $pause, $prepared): void {
            [$book, $prior, $generation] = $this->lock($actor, $id, $body);
            if ($prior) {
                // Cancel only actions queued by that plan. Independently signed, dated proofs stay scheduled.
                $this->db->table(IssuePlans::TABLE)->where(['catalogue_id' => $id, 'plan_generation' => $prior->generation])
                    ->whereNotIn('state', ['published','skipped'])->where(static function ($query) {
                        $query->where('automatic', true)->orWhere('state', 'editing');
                    })->update(['automatic' => false, 'available_at' => null, 'lease' => null,
                        'state' => $this->db->raw("IF(state='scheduled','ready',state)"), 'approved_at' => null,
                        'approved_by' => null, 'approval' => null, 'version' => $this->db->raw('version+1')]);
            }
            if ($pause) {
                $this->db->table(self::TABLE)->where('catalogue_id', $id)->update([
                    'state' => 'paused', 'generation' => $generation, 'lease' => null, 'slot_utc' => null,
                ]);
                $this->covers->release('plan:'.$id);
                return;
            }
            [, $basis, $s] = $prepared;
            $mid = $basis['manuscriptId'];
            $row = $mid ? $this->rows->issue($actor, $book, (int) $mid, true) : null;
            $reuse = $s['target'] === 'reuse';
            if (($reuse ? $row->head_id : $book->head_id) !== $body['revisionId']) throw new ApiError('catalogue_conflict');
            $span = IssueSchedule::dates($s['start'], $s);
            if (!$reuse) {
                if ($span['cutoff_at'] <= gmdate('Y-m-d H:i:s')) Input::bad('start');
                $conflict = $this->db->table(IssuePlans::TABLE)->where('catalogue_id', $id)->whereNotNull('slot_key')
                    ->where(static fn ($query) => $query->where('cutoff_at', '>', $span['starts_at'])->orWhere('slot_key', $s['start']))
                    ->orderBy('slot_key')->first(['id']);
                if ($conflict) throw new ApiError('issue_period_started', 409, meta: ['manuscriptId' => (string) $conflict->id]);
                if ($s['bindCurrent'] && ($row->version !== $basis['firstVersion'] || $row->slot_key || $row->locked_at
                    || $row->proof_id || $row->current_id || $row->lease || $row->state !== 'editing')) throw new ApiError('issue_locked');
            }
            $this->covers->hold($actor, 'plan:'.$id, $basis['selection']['cover'] ?? null, $id);
            $next = $reuse ? $span['cutoff_at'] : $span['starts_at'];
            $this->db->table(self::TABLE)->updateOrInsert(['catalogue_id' => $id], [
                'generation' => $generation, 'revision_id' => $body['revisionId'], 'publisher_id' => $actor->id,
                'period_key' => $s['start'], 'state' => 'active', 'schedule' => Input::json($s), 'basis' => Input::json($basis),
                'available_at' => $next, 'next_at' => $next, 'slot_utc' => null, 'lease' => null, 'attempts' => 0,
                'result' => null, 'checked_at' => null, 'request_id' => null,
            ]);
            if (!$reuse && ($s['bindCurrent'] || $next <= gmdate('Y-m-d H:i:s'))) {
                $this->openNext($actor, $book, $this->rows->plan($id), $s['bindCurrent']);
            }
        }, 3);
        return $this->read($actor, $id);
    }

    /** Caller holds catalogue and plan locks. A manually opened window uses the same key as the worker. */
    public function openNext(User $actor, object $book, object $plan, bool $early = false): object
    {
        $s = Input::decode($plan->schedule);
        if ($s['target'] !== 'new' || $plan->state !== 'active') throw new ApiError('publication_plan_changed');
        $date = $plan->period_key;
        $span = IssueSchedule::dates($date, $s);
        if (!$early && $span['starts_at'] > gmdate('Y-m-d H:i:s')) throw new ApiError('publication_plan_changed');
        $basis = Input::decode($plan->basis);
        $bind = $s['bindCurrent'] && $date === $s['start'];
        $next = $span['next'];
        unset($span['next']);
        $publisher = $actor->id == $plan->publisher_id ? $actor : User::find($plan->publisher_id);
        if (!$publisher || !$publisher->can('viewForum')) throw new ApiError('permission_denied', 403);
        $this->grants->requirePublish($publisher, $book->id, true);
        $existing = $this->db->table(IssuePlans::TABLE)->where(['catalogue_id' => $book->id, 'slot_key' => $date])->first();
        if (!$existing) {
            $options = $span + [
                'slot_key' => $date, 'issue_date' => $date, 'publisher_id' => $publisher->id,
                'schedule' => Input::json($s + [
                    'scope' => $bind ? $basis['firstScope'] : $basis['scope'],
                    'approvedContent' => $bind ? $basis['approvedContent'] : ['review' => [], 'replies' => []],
                ]),
                'plan_generation' => $plan->generation, 'automatic' => $s['approval'] === 'auto',
                'available_at' => $span['cutoff_at'],
            ];
            if ($bind) {
                $row = $this->rows->issue($publisher, $book, (int) $basis['manuscriptId'], true);
                if ($row->version !== $basis['firstVersion'] || $row->slot_key) throw new ApiError('issue_conflict');
                if ($row->label !== '') unset($options['label']);
                if ($row->issue_date !== null) unset($options['issue_date']);
                $this->db->table(IssuePlans::TABLE)->where('id', $row->id)->update($options + ['version' => $row->version + 1]);
                $existing = $this->rows->find($book->id, $row->id);
            } else {
                $defaults = clone $book;
                $defaults->head_id = $plan->revision_id;
                $existing = $this->manuscripts->create($publisher, $defaults, $options + [
                    'revision_id' => $plan->revision_id, 'template' => Input::json($basis['template']),
                ]);
            }
        }
        $changed = $this->db->table(self::TABLE)->where(['catalogue_id' => $book->id, 'generation' => $plan->generation,
            'period_key' => $date, 'state' => 'active'])->update(['period_key' => $next, 'lease' => null, 'slot_utc' => null,
                'available_at' => $span['cutoff_at'], 'next_at' => $span['cutoff_at'], 'checked_at' => gmdate('Y-m-d H:i:s'),
                'attempts' => 0, 'result' => 'opened']);
        if (!$changed) throw new ApiError('publication_plan_changed');
        return $existing;
    }

    public function request(User $actor, int $id, array $body): array
    {
        Input::fields($body, ['expectedGeneration','requestId'], ['expectedGeneration','requestId']);
        $request = Input::text($body['requestId'], 'requestId', 32);
        if (!preg_match('/^[a-f0-9]{32}$/D', $request)) Input::bad('requestId');
        $this->db->transaction(function () use ($actor, $id, $body, $request): void {
            [, $plan] = $this->lock($actor, $id, $body);
            if (!$plan || $plan->state !== 'active' || $plan->publisher_id != $actor->id) throw new ApiError('publication_plan_changed');
            if ($plan->request_id === $request || $plan->lease) return;
            $now = gmdate('Y-m-d H:i:s');
            $this->db->table(self::TABLE)->where('catalogue_id', $id)->update(['available_at' => $now,
                'slot_utc' => min($plan->next_at, $now), 'request_id' => $request, 'result' => 'requested']);
        }, 3);
        return $this->read($actor, $id);
    }
}

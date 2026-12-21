<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Publish exactly one verified proof. A manuscript's previous edition stays readable until the final transaction. */
final readonly class IssuePublication
{
    public function __construct(private ConnectionInterface $db, private IssuePlans $plans, private IssueDesk $desk,
        private CatalogueGrants $grants, private ExportJobs $jobs, private Catalogues $books, private CoverSources $covers,
        private Editions $editions, private References $references) {}

    private function update(object $row, array $changes): void
    {
        $this->db->table(IssuePlans::TABLE)->where('id', $row->id)->update($changes + [
            'version' => $row->version + 1, 'error' => null, 'lease' => null, 'attempts' => 0, 'available_at' => null,
        ]);
    }

    private function requireProof(User $actor, int $id, bool $lock = false): void
    {
        $rights = $this->grants->access($actor, $id, $lock);
        if (!$rights['edit'] && !$rights['publish']) throw new ApiError('permission_denied', 403);
    }

    public function request(User $actor, int $id, int $manuscriptId, array $body): void
    {
        Input::fields($body, ['version','requestId'], ['version','requestId']);
        $key = Input::text($body['requestId'], 'requestId', 32);
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) Input::bad('requestId');
        $hash = hash('sha256', Input::json([$actor->id, $id, $manuscriptId, $body['version']]));
        $claim = $this->db->transaction(function () use ($actor, $id, $manuscriptId, $body, $key, $hash): ?object {
            $book = $this->plans->book($id, true);
            $this->requireProof($actor, $id, true);
            $row = $this->plans->issue($actor, $book, $manuscriptId, true);
            $prior = $this->db->table('ext_document_exports')->find($key, ['request_hash']);
            if ($prior) {
                if (!hash_equals($prior->request_hash, $hash)) throw new ApiError('export_request_conflict');
                return null;
            }
            IssueDesk::check($row, $body);
            if (!in_array($row->state, ['editing','failed','held','skipped'], true) || $row->lease || $row->automatic) {
                throw new ApiError('issue_locked');
            }
            if ($row->proof_id && $row->state === 'failed') {
                $this->retry($actor, $row);
                return null;
            }
            $row->lease = bin2hex(random_bytes(16));
            $row->publisher_id = $actor->id;
            $row->plan_generation = null;
            $this->db->table(IssuePlans::TABLE)->where('id', $row->id)->update(['lease' => $row->lease,
                'available_at' => gmdate('Y-m-d H:i:s', time() + 300), 'publisher_id' => $actor->id, 'plan_generation' => null]);
            return $row;
        }, 3);
        if (!$claim) return;
        try {
            $this->produce($actor, $claim, $key, $hash);
        } catch (\Throwable $e) {
            $this->db->table(IssuePlans::TABLE)->where(['id' => $claim->id, 'lease' => $claim->lease])->update([
                'lease' => null, 'available_at' => null, 'error' => $e instanceof ApiError ? $e->reason : 'publication_check_failed',
            ]);
            throw $e;
        }
    }

    /** Retry the original immutable manifest, without allocating an edition or a new number. */
    public function retry(User $actor, object $row): void
    {
        $this->requireProof($actor, $row->catalogue_id, true);
        if (!$this->db->table('ext_document_exports')->where(['id' => $row->proof_id, 'status' => 'failed'])
            ->update(['status' => 'queued', 'failure' => null, 'owner_id' => $actor->id])) throw new ApiError('edition_pending');
        $this->update($row, ['state' => 'rendering', 'attempts' => $row->attempts, 'publisher_id' => $actor->id]);
    }

    public function produce(User $actor, object $row, string $key, ?string $requestHash = null): void
    {
        $book = $this->plans->book($row->catalogue_id);
        $this->requireProof($actor, $book->id);
        if ($row->plan_generation !== null) $this->requirePlan($actor, $row);
        [$manifest, $cover] = $this->desk->freeze($actor, $book, $row);
        $this->stage($actor, $row, $manifest, $cover, $key, $requestHash);
    }

    private function requirePlan(User $actor, object $row): void
    {
        $this->grants->requirePublish($actor, $row->catalogue_id);
        if (!$this->db->table(PublicationPlans::TABLE)->where(['catalogue_id' => $row->catalogue_id,
            'state' => 'active', 'publisher_id' => $actor->id, 'generation' => $row->plan_generation])->exists()) {
            throw new ApiError('publication_plan_changed');
        }
    }

    /** A reuse check owns a plan lease, a regular proof owns a manuscript lease. All other rendering is common. */
    public function stage(User $actor, object $row, array $manifest, ?array $cover, string $key,
        ?string $requestHash = null, ?object $plan = null): string
    {
        $s = Input::decode($row->schedule);
        $id = $row->catalogue_id;
        if ($cover) {
            if (isset($cover['boardId'])) $cover['fallback'] ??= ($s['fallback'] ?? '') === 'text' ? 'text' : 'wait';
            $cover = $this->covers->capture($actor, $cover, $id, $row->cutoff_at,
                !$row->release_at || gmdate('Y-m-d H:i:s') >= $row->release_at);
            $manifest['cover'] = $this->covers->freeze($actor, $cover, $id);
        }
        $manifest['number'] = $row->last_number + 1;
        $hashes = PublicationContent::hashes($manifest);
        if ($plan && $row->current_id) {
            $field = $s['statistics'] ? 'stats_hash' : 'content_hash';
            $previous = $this->db->table('ext_wiki_editions')->where('id', $row->current_id)->value($field);
            if ($previous && hash_equals($previous, $hashes[$field])) return 'unchanged';
        }
        $prepared = Catalogues::describe($manifest) + ['note' => $row->note, 'hashes' => $hashes];
        $guest = (bool) $this->jobs->permitted(new Guest(), [ExportJobs::scope($manifest)]);
        $this->db->transaction(function () use ($actor, $id, $row, $key, $prepared, $requestHash, $guest, $s, $plan): void {
            $this->plans->book($id, true);
            $this->requireProof($actor, $id, true);
            if ($row->plan_generation !== null) $this->requirePlan($actor, $row);
            if ($plan) {
                $locked = $this->plans->plan($id, true);
                if (!$locked || $locked->lease !== $plan->lease || $locked->generation !== $plan->generation) {
                    throw new ApiError('publication_plan_changed');
                }
                $current = $this->plans->find($id, $row->id, true);
                if (!$current || $current->version !== $row->version || $current->proof_id || $current->lease) {
                    throw new ApiError('issue_conflict');
                }
            } else {
                $current = $this->desk->verifyClaim($row);
            }
            $this->jobs->authorizeManifest($actor, $prepared['manifest']);
            $draft = Input::decode($current->draft);
            $draft['warnings'] = array_slice($prepared['warnings'], 0, 30);
            $draft['reviewReason'] = $row->automatic ? PublicationContent::reviewReason($s, $prepared['basis'], $guest) : 'manual';
            $this->books->enqueue($actor, $row, $prepared, $key, $requestHash ?? $prepared['signature'], $plan);
            $this->update($current, [
                'proof_id' => $key, 'guest' => $guest, 'draft' => Input::json($draft), 'state' => 'rendering',
                'automatic' => $draft['reviewReason'] === null,
                'publisher_id' => $actor->id, 'plan_generation' => $row->plan_generation,
                'schedule' => $row->schedule, 'release_at' => $row->release_at,
                'approved_at' => null, 'approved_by' => null, 'approval' => null,
            ]);
        }, 3);
        return 'queued';
    }

    public static function rendered(ConnectionInterface $db, object $row, object $job, ?string $failure): void
    {
        if ($row->proof_id !== $job->id || $row->state !== 'rendering') return;
        $automatic = $row->automatic && $db->table(PublicationPlans::TABLE)->where(['catalogue_id' => $row->catalogue_id,
            'state' => 'active', 'generation' => $row->plan_generation, 'publisher_id' => $row->publisher_id])->exists();
        $retry = $failure && $row->attempts < 2 && in_array($failure,
            ['export_render_failed','export_storage_unavailable','export_file_missing'], true);
        $next = $failure ? ($retry ? gmdate('Y-m-d H:i:s', time() + 60 * ($row->attempts + 1)) : null)
            : ($automatic ? gmdate('Y-m-d H:i:s') : null);
        $db->table(IssuePlans::TABLE)->where('id', $row->id)->update([
            'error' => $failure, 'state' => $failure ? 'failed' : 'ready', 'version' => $row->version + 1,
            'attempts' => $failure ? $row->attempts + 1 : 0, 'available_at' => $next, 'lease' => null, 'automatic' => $automatic && (!$failure || $retry),
        ]);
        if (!$next) IssueNotice::editor($db, $row, $failure ? '刊物排版需要处理' : '校样已就绪，等待签发');
    }

    private function proof(User $actor, object $row): object
    {
        $proof = $this->db->table('ext_wiki_editions as e')->join('ext_document_exports as j', 'j.id', '=', 'e.id')
            ->where(['e.manuscript_id' => $row->id, 'e.id' => $row->proof_id, 'j.status' => 'ready'])
            ->whereNull('e.published_at')->whereNull('e.withdrawn_at')
            ->first(['e.id','e.number','e.revision_id','e.pdf_hash','e.manifest_hash','e.access_scope','j.title','j.worker_token']);
        if (!$proof || !$proof->pdf_hash || !$this->jobs->permitted($actor, [Input::decode($proof->access_scope)])) {
            throw new ApiError('edition_unavailable', 404);
        }
        return $proof;
    }

    private function accessibleProof(User $actor, int $id, int $mid, string $key): object
    {
        $this->requireProof($actor, $id);
        $row = $this->plans->find($id, $mid, false, true);
        if (!$row || $row->proof_id !== $key) throw new ApiError('edition_unavailable', 404);
        $proof = $this->proof($actor, $row);
        $proof->previousId = $row->current_id;
        return $proof;
    }

    public function sample(User $actor, int $id, int $mid, string $key, ?int $entry): array
    {
        $proof = $this->accessibleProof($actor, $id, $mid, $key);
        if ($entry !== null) return ['page' => $this->editions->page($actor, $key, $entry)];
        $edition = $this->db->table('ext_wiki_editions')->find($key, ['outline', 'design']);
        $outline = Input::decode($edition->outline);
        $design = Input::decode($edition->design);
        $items = [];
        foreach ($outline as $chapter) {
            foreach ($chapter['items'] as $item) $items[] = ['id' => $item['id'], 'title' => $item['title']];
        }
        $entry = (int) ($items[0]['id'] ?? 0);
        $changes = $this->books->changes($actor, $proof->previousId, $outline, $design['introduction']);
        return array_intersect_key($design, array_flip(['introduction', 'introPage', 'replyCount']))
            + compact('items', 'changes') + ['page' => $this->editions->page($actor, $key, $entry)];
    }

    public function open(User $actor, int $mid, string $key): array
    {
        $id = $this->db->table(IssuePlans::TABLE)->where('id', $mid)->value('catalogue_id');
        if (!$id) throw new ApiError('edition_unavailable', 404);
        $proof = $this->accessibleProof($actor, $id, $mid, $key);
        return $this->editions->openVerified($key, $proof->worker_token, $proof->pdf_hash, $proof->title.' · 校样');
    }

    public function act(User $actor, int $id, int $mid, string $action, array $body, ?string $lease = null): void
    {
        Input::fields($body, ['version','proofId','now','releaseAt'], ['version','proofId']);
        $action = Input::option($action, 'action', ['approve','cancel','skip']);
        $this->grants->requirePublish($actor, $id);
        $verified = $correction = null;
        if ($action === 'approve') {
            // Keep filesystem I/O outside locks. The transaction verifies identity and access again.
            $candidate = $this->plans->find($id, $mid, false, true);
            if (!$candidate || empty($body['proofId'])) throw new ApiError('issue_conflict');
            if ($candidate->current_id === $body['proofId']) return;
            if ($candidate->proof_id !== $body['proofId']) throw new ApiError('issue_conflict');
            $verified = $this->proof($actor, $candidate);
            $job = $this->db->table('ext_document_exports')->where('id', $verified->id)->first(['id','manifest']);
            if (!$job) throw new ApiError('edition_unavailable', 404);
            $this->jobs->verifyEdition($job);
            $manifest = Input::decode($job->manifest);
            $pages = count($manifest['pages']);
            if (!$pages || $this->db->table('ext_wiki_edition_pages')->where('edition_id', $verified->id)->count() !== $pages) {
                throw new ApiError('edition_manifest_invalid');
            }
            if ($candidate->plan_generation !== null && (Input::decode($candidate->schedule)['target'] ?? '') === 'reuse') {
                // A later hand correction must pin the newly published source, including refreshed bylines and images.
                unset($manifest['number'], $manifest['cover']);
                $correction = ['frozen' => Input::json($manifest), 'chapters' => $manifest['chapters'], 'assets' => array_keys($manifest['assets'])];
            }
            [, $file] = $this->editions->openVerified($verified->id, $verified->worker_token, $verified->pdf_hash, $verified->title);
            fclose($file);
        }
        $this->db->transaction(function () use ($actor, $id, $mid, $action, $body, $lease, $verified, $correction): void {
            $book = $this->plans->book($id, true);
            $this->grants->requirePublish($actor, $id, true);
            $row = $this->plans->issue($actor, $book, $mid, true);
            if ($lease && $row->lease !== $lease) throw new ApiError('issue_conflict');
            if ($action === 'approve' && $row->current_id && $row->current_id === $body['proofId']) return;
            if ($row->proof_id !== $body['proofId']) throw new ApiError('issue_conflict');
            $now = gmdate('Y-m-d H:i:s');
            $release = $row->release_at;
            if (isset($body['releaseAt'])) $release = str_replace(['T','Z'], [' ',''], Input::time($body['releaseAt'], 'releaseAt'));
            $immediate = Input::flag($body['now'] ?? (!$release), 'now');
            if (!$lease && $action === 'approve' && $row->state === 'scheduled' && $row->approved_by === $actor->id
                && !$immediate && $release === $row->release_at) return;
            IssueDesk::check($row, $body);
            if ($action !== 'approve') {
                if ($row->state === 'published') throw new ApiError('issue_locked');
                if ($action === 'skip' || $row->state === 'rendering') $this->desk->discard($book, $row);
                $state = $action === 'skip' ? 'skipped' : ($row->proof_id ? ($row->state === 'failed' ? 'failed' : 'ready') : 'editing');
                $this->update($row, ['automatic' => false, 'approved_by' => null, 'approved_at' => null, 'approval' => null,
                    'state' => $state, 'proof_id' => $row->proof_id]);
                return;
            }
            if (!in_array($row->state, ['ready','scheduled'], true) || !$row->proof_id) throw new ApiError('issue_conflict');
            if ($lease && $row->automatic) $this->requirePlan($actor, $row);
            $proof = $this->proof($actor, $row);
            if ($proof->worker_token !== $verified->worker_token || !hash_equals($proof->pdf_hash, $verified->pdf_hash)
                || !hash_equals($proof->manifest_hash, $verified->manifest_hash)
                || $proof->number !== $row->last_number + 1 || ($lease && $row->state === 'ready' && !$row->automatic)) {
                throw new ApiError('issue_conflict');
            }
            $guest = (bool) $this->jobs->permitted(new Guest(), [Input::decode($proof->access_scope)]);
            $s = Input::decode($row->schedule);
            if ($guest !== (bool) $row->guest || ($lease && $row->automatic && ($s['publicOnly'] ?? true) && !$guest)) {
                throw new ApiError('publication_review_required');
            }
            if (!$lease && !$immediate && (!$release || $now >= $release)) throw new ApiError('issue_overdue');
            if ($immediate) $release = $now;
            $signature = hash('sha256', Input::json([$mid, $proof->id, $proof->manifest_hash, $proof->pdf_hash, $release, $guest]));
            if ($row->state === 'scheduled' && (!$lease || !hash_equals($row->approval, $signature) || $row->approved_by !== $actor->id)) {
                throw new ApiError('issue_conflict');
            }
            $record = ['approved_by' => $actor->id, 'publisher_id' => $actor->id, 'approved_at' => $row->approved_at ?? $now,
                'approval' => $signature, 'release_at' => $release];
            if ($now < $release) {
                $this->update($row, $record + ['state' => 'scheduled', 'available_at' => $release, 'automatic' => (bool) $lease]);
                return;
            }
            $zone = new \DateTimeZone($s['zone'] ?? 'UTC');
            $localDate = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
            $changed = $this->db->table('ext_wiki_editions')->where(['id' => $proof->id, 'manuscript_id' => $mid,
                'number' => $proof->number])->whereNull('published_at')->whereNull('withdrawn_at')->update([
                    'published_at' => $now, 'approved_by' => $actor->id, 'approved_at' => $record['approved_at'], 'approval' => $signature,
                ]);
            if (!$changed) throw new ApiError('issue_conflict');
            $newerDraft = $row->head_id !== $proof->revision_id;
            if ($correction && !$newerDraft) {
                $this->references->replace('document.issue', (string) $row->id, Kind::Image, $correction['assets'], null);
                $draft = Input::decode($row->draft);
                unset($draft['frozenHash']);
                $draft['lockedAuto'] = IssueDesk::lockedAuto($draft['selection'], $correction['chapters']);
                $draft['refreshPostIds'] = [];
                $record += ['frozen' => $correction['frozen'], 'locked_at' => $now, 'draft' => Input::json($draft)];
            }
            $this->update($row, $record + ['state' => $newerDraft ? 'editing' : 'published', 'current_id' => $proof->id, 'proof_id' => null,
                'last_number' => $proof->number, 'issue_date' => $row->issue_date ?? $localDate, 'automatic' => false,
                'notify_after' => $proof->number === 1 ? 0 : $row->notify_after]);
            self::latest($this->db, $id);
            ChapterFiles::enqueue($this->db, $proof->id, $actor->id);
        }, 3);
    }

    private static function latest(ConnectionInterface $db, int $id): void
    {
        $key = $db->table(IssuePlans::TABLE)->where('catalogue_id', $id)->whereNotNull('current_id')
            ->orderByDesc('issue_date')->orderByDesc('id')->lockForUpdate()->value('current_id');
        $db->table('ext_wiki_catalogues')->where('id', $id)->update(['current_id' => $key]);
    }

    public static function restore(ConnectionInterface $db, object $edition): void
    {
        if (!$db->table('ext_wiki_editions')->where('id', $edition->id)->whereNull('withdrawn_at')
            ->whereNotNull('published_at')->lockForUpdate()->first(['id'])) throw new ApiError('edition_unavailable', 404);
        $db->table(IssuePlans::TABLE)->where('id', $edition->manuscript_id)->update([
            'current_id' => $edition->id, 'version' => $db->raw('version+1'),
            'state' => $db->raw("IF(state='scheduled','ready',state)"),
            'approval' => null, 'approved_at' => null, 'approved_by' => null, 'automatic' => false, 'lease' => null, 'available_at' => null,
        ]);
        self::latest($db, $edition->catalogue_id);
    }

    public function withdraw(User $actor, string $id): array
    {
        return $this->db->transaction(function () use ($actor, $id): array {
            $row = $this->db->table('ext_wiki_editions')->where('id', $id)->whereNotNull('published_at')->first()
                ?? throw new ApiError('edition_unavailable', 404);
            $this->plans->book($row->catalogue_id, true);
            $this->grants->requirePublish($actor, $row->catalogue_id, true);
            $this->db->table('ext_wiki_editions')->where('id', $id)->whereNull('withdrawn_at')->update(['withdrawn_at' => gmdate('Y-m-d H:i:s')]);
            $this->db->table(IssuePlans::TABLE)->where('current_id', $id)->update([
                'current_id' => null, 'version' => $this->db->raw('version+1'), 'notify_after' => null,
                'state' => $this->db->raw("IF(state='published','editing',state)"),
            ]);
            self::latest($this->db, $row->catalogue_id);
            return ['id' => $id];
        }, 3);
    }
}

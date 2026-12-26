<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Posts\Documents\Templates;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Wiki\Export\StableReferences;

final readonly class WikiProposals
{
    public function __construct(private ConnectionInterface $db, private RevisionHistory $history,
        private WikiRevisions $wiki, private WikiWrites $writes, private EntryFields $fields,
        private Rules $rules, private Types $types, private WikiImages $images, private Templates $templates, private WikiRevisionMedia $media,
        private WikiTags $tags, private \Local\Ext\Tasks\Rechecks $rechecks,
        private Paragraphs $paragraphs, private Bylines $bylines, private ProposalReview $review) {}

    private function revision(string $key, int $id): array
    {
        return $this->paragraphs->complete($this->history->get(WikiRevisions::KIND, $key, $id)['snapshot'], $id);
    }

    /** Only the author of an open proposal can edit or preview its candidate. */
    private function editable(User $actor, array $body): object
    {
        $row = $this->accessible($actor, Input::id($body['proposalId'], 'proposalId'));
        if ((int) $row->author_id !== (int) $actor->id || $row->status !== 'open') throw new ApiError('permission_denied', 403);
        if ((int) $row->candidate_id !== ($body['expectedCandidateId'] ?? null)) throw new ApiError('wiki_candidate_changed', 409);
        return $row;
    }

    /** Existing entries use their published schema. Only new entries need the candidate snapshot. */
    public function previewCandidate(User $actor, array $body): ?array
    {
        $row = $this->editable($actor, $body);
        if (($row->discussion_id === null ? null : (string) $row->discussion_id) !== ($body['entryId'] ?? null)) {
            Input::bad('proposalId');
        }
        return $row->discussion_id === null ? $this->revision($row->subject, (int) $row->candidate_id) : null;
    }

    public function preview(User $actor, array $body): array
    {
        Api::authorize($actor);
        $actor->assertCan('viewForum');
        $previous = [];
        $recovering = isset($body['fromRevision']);
        if (isset($body['fromRevision']) && (!isset($body['entryId']) || isset($body['proposalId']))) Input::bad('fromRevision');
        if (isset($body['proposalId'])) {
            $row = $this->editable($actor, $body);
            $previous = $this->revision($row->subject, (int) $row->candidate_id);
            if (array_key_exists('baseRevisionId', $body)) {
                $recovering = self::idOrNull($body['baseRevisionId'], 'baseRevisionId') !== ($row->base_id === null ? null : (int) $row->base_id);
            }
        } elseif (isset($body['entryId'])) {
            $entry = $this->entry($actor, Input::id($body['entryId'], 'entryId'));
            $actor->assertCan('edit', $entry->firstPost);
            $head = $entry->ext_wiki_head_commit_id;
            if (isset($body['baseRevisionId'])) $this->sameBase(self::idOrNull($body['baseRevisionId'], 'baseRevisionId'), (int) $head);
            if (isset($body['fromRevision'])) {
                $from = Input::integer($body['fromRevision'], 'fromRevision', 1, PHP_INT_MAX);
                $source = $this->wiki->published($entry, $actor, $from);
                $previous = $this->paragraphs->complete($source['snapshot'], $from);
            } elseif ($head) {
                $previous = $this->revision(WikiRevisions::subject($entry), (int) $head);
            } else {
                // A first preview must not create a revision or invent editable IDs.
                $previous = WikiRevisions::snapshot($entry);
                $previous['paragraphs'] = array_map(static fn ($block) => $block + [
                    'id' => null, 'authors' => [], 'anonymous' => false, 'source' => '', 'origins' => [],
                ], $this->paragraphs->blocks($previous['content'], $actor, ArticleDocument::matches($previous)));
            }
        }
        $content = Input::text($body['content'], 'content', 63000, true);
        $article = ArticleDocument::matches($previous);
        if (!$previous && isset($body['tagIds'])) {
            $tags = Rules::tagIds($body['tagIds'], limit: 30);
            if (!WikiRevisions::canRead($actor, ['tagIds' => $tags])) throw new ApiError('wiki_tags_unavailable', 403);
            $type = $this->rules->resolve($tags);
            $article = ($type['typeKey'] ?? null) === ArticleDocument::TYPE;
        }
        $auto = AutoByline::forDraft($body, $actor, $this->templates, $previous ? null : ($tags ?? []), $recovering, true);
        $rows = $this->paragraphs->prepare($content, $actor, $previous, self::submitted($body), true, $article, auto: $auto);
        return ['paragraphs' => $this->bylines->describe($rows, viewer: $actor), 'autoReason' => $auto->reason];
    }

    private static function submitted(array $body): ?array
    {
        return isset($body['paragraphs']) ? Input::list($body['paragraphs'], 'paragraphs', 4096) : null;
    }

    public function restore(User $actor, string $entryId, int $revisionId, ?int $expected): array
    {
        $old = $this->wiki->published($this->entry($actor, $entryId), $actor, $revisionId);
        return $this->open($actor, $entryId, $expected, $this->paragraphs->complete($old['snapshot'], $revisionId),
            $revisionId, reason: '恢复修订 #'.$revisionId, restoring: true);
    }

    public function open(User $actor, ?string $entryId, ?int $expected, array $snapshot, ?int $reuseFrom = null,
        ?array $submitted = null, string $reason = '', bool $restoring = false, string $summary = '', array $bylineOptions = [],
        ?string $expectedSelection = null): array
    {
        Api::authorize($actor);
        [$id, $autoReason] = $this->db->transaction(function () use ($actor, $entryId, $expected, $snapshot, $reuseFrom,
            $submitted, $reason, $restoring, $summary, $bylineOptions, $expectedSelection): array {
            $entry = $entryId === null ? null : $this->entry($actor, $entryId, true);
            if ($reuseFrom !== null) {
                if ($entry === null) {
                    throw new ApiError('wiki_revision_unavailable', 404);
                }
                $source = $this->wiki->published($entry, $actor, $reuseFrom);
            }
            [$shared, $definition] = $this->validate($actor, $entry, $snapshot, revision: $reuseFrom, expectedSelection: $expectedSelection);
            $type = $definition['typeKey'];
            $key = $entry === null ? 'new:'.bin2hex(random_bytes(16)) : WikiRevisions::subject($entry);
            $current = $entry?->ext_wiki_head_commit_id === null ? null : (int) $entry->ext_wiki_head_commit_id;
            $this->sameBase($expected, $current);
            $base = $entry === null ? null : ($current ?? $this->wiki->baseline($entry));
            $previous = $base ? $this->revision($key, $base) : [];
            $auto = null;
            if (!$restoring) {
                // The source authorizes historical IDs. The current head still controls review, consent and conflicts.
                $origin = $reuseFrom === null ? $previous : $this->paragraphs->complete($source['snapshot'], $reuseFrom);
                $snapshot += array_intersect_key($origin, array_flip(Bibliography::FIELDS));
                $auto = AutoByline::forDraft($bylineOptions, $actor, $this->templates, $entry ? null : $snapshot['tagIds'], $reuseFrom !== null);
                $snapshot['paragraphs'] = $this->paragraphs->prepare($snapshot['content'], $actor, $origin, $submitted,
                    article: $type === ArticleDocument::TYPE, cited: $cited, auto: $auto);
                if ($cited) $snapshot['citedKeys'] = $cited;
            }
            $snapshot = WikiRevisions::withType($snapshot, $type, $definition['typeVersion']);
            if (!$restoring && $reuseFrom !== null && $snapshot === $origin && $reason === '') $reason = '恢复修订 #'.$reuseFrom;
            $candidate = $this->wiki->commit($key, $base, $snapshot, (int) $actor->id);
            $this->bylines->invite($candidate, $actor, $snapshot['paragraphs'], $previous['paragraphs'] ?? [], $reason);
            $this->review->assertInvitations($candidate, $entry?->id, $snapshot);
            $now = gmdate('Y-m-d H:i:s');

            $id = (int) $this->db->table('ext_wiki_proposals')->insertGetId([
                'subject' => $key, 'discussion_id' => $entry?->id, 'author_id' => $actor->id, 'status' => 'open',
                'summary' => $summary !== '' ? $summary : ProposalReview::describeChanges($previous, $snapshot), 'document_type' => $type,
                'byline_reason' => $reason, 'base_id' => $base, 'candidate_id' => $candidate, 'title' => $snapshot['title'],
                'candidate_tag_ids' => Input::json($snapshot['tagIds']), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->media->hold((string) $id, $actor, $entry, $snapshot, $shared);
            $this->review->record($id, 'submitted', $candidate, $base, $actor, $reason ?: null);
            return [$id, $auto?->reason];
        }, 3);

        return $this->show($actor, (string) $id) + ($autoReason ? compact('autoReason') : []);
    }

    /** Review selections are local to the reviewer. Only the complete, pinned set is committed. */
    public function mergeTogether(User $actor, array $members): array
    {
        Api::authorize($actor);
        if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
        if (count($members) < 2 || count($members) > 12) Input::bad('members');
        $ids = $selection = [];
        foreach ($members as $item) {
            $item = Input::object($item, 'members');
            $keys = ['id', 'entryId', 'expectedCandidateId', 'baseRevisionId'];
            Input::fields($item, [...$keys, 'expectedReviewEventId'], $keys);
            $id = Input::id($item['id'], 'id');
            $entry = Input::id($item['entryId'], 'entryId');
            if (isset($ids[$id]) || isset($selection[$entry])) Input::bad('members');
            $ids[$id] = true;
            $selection[$entry] = [
                'id' => $id, 'entryId' => $entry,
                'expectedReviewEventId' => Input::integer($item['expectedReviewEventId'] ?? 0, 'expectedReviewEventId', 0, PHP_INT_MAX),
                'expectedCandidateId' => Input::integer($item['expectedCandidateId'], 'expectedCandidateId', 1, PHP_INT_MAX),
                'baseRevisionId' => Input::integer($item['baseRevisionId'], 'baseRevisionId', 1, PHP_INT_MAX),
            ];
        }
        ksort($selection, SORT_NUMERIC);
        return $this->db->transaction(function () use ($actor, $selection): array {
            $ready = [];
            foreach ($selection as $item) {
                $row = $this->row($actor, $item['id'], true);
                if ($row->status !== 'open' || (string) $row->discussion_id !== $item['entryId']
                    || (int) $row->review_event_id !== $item['expectedReviewEventId']
                    || (int) $row->candidate_id !== $item['expectedCandidateId'] || (int) $row->base_id !== $item['baseRevisionId']) {
                    throw new ApiError('wiki_joint_changed', 409, meta: ['proposalId' => $item['id']]);
                }
                $entry = $this->entry($actor, $item['entryId'], true);
                $ready[] = $this->prepareMerge($row, $entry);
            }
            // No core write until every existing article, author, base and byline has been checked.
            foreach ($ready as $prepared) $this->applyMerge($actor, ...$prepared);
            return array_values($selection);
        }, 3);
    }

    /** @return array{object, ?Discussion, User, array} */
    private function prepareMerge(object $row, ?Discussion $entry): array
    {
        $head = $entry?->ext_wiki_head_commit_id;
        $this->sameBase($row->base_id === null ? null : (int) $row->base_id, $head === null ? null : (int) $head);
        $this->bylines->assertConfirmed((int) $row->candidate_id);
        $author = User::query()->findOrFail($row->author_id);
        $candidate = $this->revision($row->subject, (int) $row->candidate_id);
        $this->validate($author, $entry, $candidate, (string) $row->id, candidate: $candidate);
        return [$row, $entry, $author, $candidate];
    }

    private function applyMerge(User $actor, object $row, ?Discussion $entry, User $author, array $candidate): void
    {
        $id = (string) $row->id;
        $expectedCandidate = (int) $row->candidate_id;
        $base = $row->base_id === null ? null : (int) $row->base_id;
        $now = gmdate('Y-m-d H:i:s');
        $previousBody = $entry?->firstPost?->content ?? '';
        $entry = $this->writes->publish($entry, $author, $actor, $candidate, $this->media->pending($id));
        $persisted = WikiRevisions::snapshot($entry);
        $fields = array_keys(array_filter($persisted, static fn ($v, $k) => $v !== $candidate[$k], ARRAY_FILTER_USE_BOTH));
        if ($fields !== []) {
            throw new ApiError('wiki_content_changed_during_publish', 409, meta: ['fields' => $fields]);
        }
        $this->bylines->verify($entry, $candidate['paragraphs']);
        $this->history->advance(WikiRevisions::KIND, $row->subject, $base, $expectedCandidate);
        $this->wiki->project($entry, $row->subject, $expectedCandidate);
        if ($base !== null) StableReferences::detachMissing($this->db, (int) $entry->id, $candidate);
        $this->media->capture($entry, $expectedCandidate);
        $this->media->release($id);
        $prose = static fn (string $source): string => trim(preg_replace(Metadata::BLOCK, '', $source, 1));
        if (WikiPost::isDiscussion($entry) && $prose($candidate['content']) !== $prose($previousBody)) {
            $this->db->table('ext_wiki_body_contributions')->insert([
                'commit_id' => $expectedCandidate, 'discussion_id' => $entry->id, 'user_id' => $author->id, 'occurred_at' => $now,
            ]);
            // This queues transactional task facts. Workers only see the group after commit.
            $this->rechecks->notify('wiki_body', (string) $entry->id, (string) $author->id, Input::iso($now), observe: true);
        }
        $this->db->table('ext_wiki_proposals')->where('id', $id)->update([
            'status' => 'merged', 'discussion_id' => $entry->id, 'reviewer_id' => $actor->id,
            'reviewed_at' => $now, 'updated_at' => $now,
        ]);
        $this->review->record((int) $id, 'merged', $expectedCandidate, $base, $actor);
    }

    public function change(User $actor, string $id, string $action, int $expectedCandidate, array $body): array
    {
        Api::authorize($actor);
        $receipt = $auto = null;
        $this->db->transaction(function () use ($actor, $id, $action, $expectedCandidate, $body, &$receipt, &$auto): void {
            $row = $this->row($actor, $id, true, $action === 'confirm-byline');
            $entry = $row->discussion_id === null ? null : $this->entry($actor, (string) $row->discussion_id, true);
            if (in_array($action, ['merge', 'request-changes', 'approve', 'assigned', 'released'], true) && !$actor->isAdmin()) {
                throw new ApiError('permission_denied', 403);
            }
            if ((int) $row->candidate_id !== $expectedCandidate) {
                throw new ApiError('wiki_candidate_changed', 409, meta: ['candidateId' => (int) $row->candidate_id]);
            }
            if (($action === 'merge' && $row->status === 'merged') || ($action === 'close' && $row->status === 'closed')) {
                return;
            }
            if ($row->status !== 'open') {
                throw new ApiError('wiki_proposal_closed', 409);
            }
            $table = $this->db->table('ext_wiki_proposals')->where('id', $id);
            $now = gmdate('Y-m-d H:i:s');
            $previousBase = $row->base_id === null ? null : (int) $row->base_id;
            if ($action === 'confirm-byline') {
                if ($this->bylines->confirm($expectedCandidate, $actor, Input::list($body['paragraphIds'], 'paragraphIds', 4096))) {
                    $this->review->record((int) $id, $action, $expectedCandidate, $previousBase, $actor);
                }
                if (!$actor->isAdmin() && (int) $row->author_id !== (int) $actor->id
                    && !$this->bylines->pending($expectedCandidate, (int) $actor->id)) {
                    $receipt = ProposalInbox::describe($row, $actor, [], false, false, null)
                        + ProposalReview::invitation(['title' => $row->title, 'content' => '', 'paragraphs' => []], []);
                }
                return;
            }
            if (in_array($action, ['assigned', 'released'], true)) {
                $this->review->assign($row, $actor, $action, $body);
                return;
            }
            if (in_array($action, ['request-changes', 'comment', 'approve', 'request-review'], true)) {
                $this->review->feedback($row, $actor, $action, $body,
                    isset($body['paragraphId']) ? $this->revision($row->subject, $expectedCandidate) : null);
                return;
            }
            if ($action === 'close') {
                $this->media->release($id);
                $table->update(['status' => 'closed', 'reviewer_id' => $actor->id, 'reviewed_at' => $now, 'updated_at' => $now]);
                $this->review->record((int) $id, 'closed', $expectedCandidate, $previousBase, $actor,
                    trim(Input::text($body['note'] ?? '', 'note', 2000, true)) ?: null);
                return;
            }
            if ($action === 'merge') {
                if ((int) $row->review_event_id !== Input::integer($body['expectedReviewEventId'] ?? 0, 'expectedReviewEventId', 0, PHP_INT_MAX)) {
                    throw new ApiError('wiki_review_changed', 409);
                }
                if (array_key_exists('baseRevisionId', $body)) {
                    $this->sameBase(self::idOrNull($body['baseRevisionId'], 'baseRevisionId'), $previousBase);
                }
                $this->applyMerge($actor, ...$this->prepareMerge($row, $entry));
                return;
            }
            $author = User::query()->findOrFail($row->author_id);
            $candidate = $this->revision($row->subject, $expectedCandidate);
            $head = $entry?->ext_wiki_head_commit_id === null ? null : (int) $entry->ext_wiki_head_commit_id;
            $base = $previousBase;
            if ($action === 'rebase') {
                if ($head === $base) {
                    return;
                }
                if ($head === null || $base === null) {
                    throw new ApiError('revision_conflict', 409);
                }
                $old = $this->revision($row->subject, $base);
                $current = $this->revision($row->subject, $head);
                if (!WikiRevisions::canRead($actor, $old) || !WikiRevisions::canRead($actor, $current)) throw new ApiError('permission_denied', 403);
                $next = ProposalContent::rebase($old, $candidate, $current, $head, $this->paragraphs);
                $base = $head;
            } else {
                if ((int) $row->author_id !== (int) $actor->id) {
                    throw new ApiError('permission_denied', 403);
                }
                if (array_key_exists('baseRevisionId', $body)) {
                    $proposed = self::idOrNull($body['baseRevisionId'], 'baseRevisionId');
                    $this->sameBase($proposed, $head);
                    $base = $proposed;
                }
                $next = ProposalContent::snapshot($body) + array_intersect_key($candidate, array_flip(Bibliography::FIELDS));
                $auto = AutoByline::forDraft($body, $actor, $this->templates, null, $base !== $previousBase);
                $next['paragraphs'] = $this->paragraphs->prepare($next['content'], $actor, $candidate, self::submitted($body),
                    article: ArticleDocument::matches($candidate), cited: $cited, auto: $auto);
                if ($cited) $next['citedKeys'] = $cited;
            }
            $upgrade = null;
            if (array_key_exists('expectedSelection', $body)) {
                if ($entry !== null || $action !== 'update') Input::bad('expectedSelection');
                $upgrade = Input::text($body['expectedSelection'], 'expectedSelection', 107);
            }
            [$shared, $definition] = $this->validate($author, $entry, $next, $id, candidate: $candidate, expectedSelection: $upgrade);
            $next = WikiRevisions::withType($next, $definition['typeKey'], $definition['typeVersion']);
            $summary = trim(Input::text($body['summary'] ?? $row->summary ?? '', 'summary', 160, true));
            if ($next === $candidate && $base === ($row->base_id === null ? null : (int) $row->base_id)) {
                if ($summary !== ($row->summary ?? '')) $table->update(['summary' => $summary ?: null]);
                return;
            }
            $reason = trim(Input::text($body['bylineReason'] ?? $row->byline_reason ?? '', 'bylineReason', 1000, true));
            $previous = $base ? $this->revision($row->subject, $base) : [];
            $prior = $previous['paragraphs'] ?? [];
            if ($summary === '' || ($summary === $row->summary && $base === $previousBase
                && $summary === ProposalReview::describeChanges($previous, $candidate))) {
                $summary = ProposalReview::describeChanges($previous, $next);
            }
            $candidateId = $this->wiki->commit($row->subject, $base, $next, (int) $actor->id);
            $this->bylines->invite($candidateId, $author, $next['paragraphs'], $prior, $reason);
            $this->review->assertInvitations($candidateId, $entry?->id, $next);
            $this->media->hold($id, $author, $entry, $next, $shared);
            $table->update(['summary' => $summary ?: null, 'byline_reason' => $reason, 'candidate_id' => $candidateId, 'base_id' => $base, 'title' => $next['title'],
                'candidate_tag_ids' => Input::json($next['tagIds']), 'updated_at' => $now]);
            $this->review->record((int) $id, $action === 'rebase' ? 'rebased' : 'updated', $candidateId, $base, $actor, $reason ?: null);
        }, 3);

        return $receipt ?? $this->show($actor, $id) + ($auto?->reason ? ['autoReason' => $auto->reason] : []);
    }

    public function show(User $actor, string $id): array
    {
        $row = $this->row($actor, $id, invited: true);
        if ($row->discussion_id !== null) {
            $this->entry($actor, (string) $row->discussion_id);
        }
        $head = $this->history->head(WikiRevisions::KIND, $row->subject);
        $private = $actor->isAdmin() || (int) $row->author_id === (int) $actor->id;
        $pending = $this->bylines->pending((int) $row->candidate_id, $private ? null : (int) $actor->id);
        $confirm = in_array((string) $actor->id, array_column($pending, 'userId'), true);
        $names = $private ? ProposalInbox::names([$row->author_id, $row->assigned_reviewer_id]) : [];
        $item = ProposalInbox::describe($row, $actor, $names, $confirm, (bool) $pending, $head);
        if (!$private) {
            return $item + ProposalReview::invitation($this->revision($row->subject, (int) $row->candidate_id), $pending);
        }
        $ids = array_unique(array_map('intval', array_filter([$row->candidate_id, $row->base_id, $head])));
        $commits = $this->history->getMany(WikiRevisions::KIND, $row->subject, $ids);
        $snapshots = [];
        foreach ($commits as $commit => $record) {
            if (!WikiRevisions::canRead($actor, $record['snapshot'])) continue;
            $snapshot = $this->paragraphs->complete($record['snapshot'], $commit);
            $snapshot['paragraphs'] = $this->bylines->describe($snapshot['paragraphs']);
            $snapshots[$commit] = $snapshot;
        }
        $reviewers = $item['canMerge'] ? ProposalInbox::reviewers()->orderBy('username')->get(['id','username'])
            ->map(static fn ($u) => ['id' => (string) $u->id, 'name' => $u->username])->all() : [];
        return $item + [
            'base' => $snapshots[$row->base_id] ?? null, 'candidate' => $snapshots[$row->candidate_id],
            'current' => $snapshots[$head] ?? null, 'currentRevisionId' => $head, 'bylineReason' => $row->byline_reason,
            'pendingBylines' => $pending, 'canViewActivity' => true, 'reviewers' => $reviewers,
            'lastReviewedCandidateId' => $this->review->lastReviewed((int) $row->id, $actor),
        ];
    }

    public function entryMeta(User $actor, string $id, ?Discussion $entry = null): array
    {
        $entry ??= $this->entry($actor, $id);
        return ['entryTitle' => $entry->title, 'headId' => $entry->ext_wiki_head_commit_id,
            'typeKey' => $entry->ext_document_type, 'typeVersion' => (int) $entry->ext_document_version,
            'canEdit' => !$actor->isGuest() && $actor->can('edit', $entry->firstPost)];
    }

    public function log(User $actor, string $id, ?string $before): array
    {
        $entry = $this->entry($actor, $id);
        $key = WikiRevisions::subject($entry);
        $query = $this->db->table('ext_revision_commits')
            ->join('ext_wiki_revision_headers as h', 'h.commit_id', '=', 'ext_revision_commits.id')
            ->where(['kind' => WikiRevisions::KIND, 'subject' => $key, 'published' => true]);
        WikiRevisionIndex::visible($query, $actor);
        $rows = $query->when($before !== null, static fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(21)->get(['ext_revision_commits.*', 'h.title']);
        $page = $rows->take(20);
        $names = ProposalInbox::names($page->pluck('author_id')->all());
        $linked = $actor->isGuest() ? [] : (new ProposalInbox($this->db))->visible($actor)
            ->where('discussion_id', $id)->where('status', 'merged')->whereIntegerInRaw('candidate_id', $page->pluck('id')->all())
            ->get(['candidate_id','id','summary'])->keyBy('candidate_id');
        return [$page->map(static fn ($row) => RevisionHistory::metadata($row) + [
            'title' => $row->title, 'authorName' => $names[$row->author_id] ?? null,
            'proposalId' => isset($linked[$row->id]) ? (string) $linked[$row->id]->id : null,
            'summary' => $linked[$row->id]->summary ?? null,
        ])->all(), $rows->count() > 20 ? (string) $page->last()->id : null, $this->entryMeta($actor, $id, $entry)];
    }

    public function version(User $actor, string $entryId, int $revisionId): array
    {
        $entry = $this->entry($actor, $entryId);
        $revision = $this->wiki->published($entry, $actor, $revisionId);
        $revision['typeKey'] = $entry->ext_document_type;
        $revision['typeVersion'] = (int) $entry->ext_document_version;
        $snapshot = $this->paragraphs->complete($revision['snapshot'], $revisionId);
        $snapshot['paragraphs'] = $this->bylines->describe($snapshot['paragraphs'], public: true);
        $revision['snapshot'] = $snapshot;
        return $revision;
    }

    public function activity(User $actor, string $id, ?string $before): array
    {
        $row = $this->accessible($actor, $id);
        $query = $this->db->table('ext_wiki_proposal_events')->where('proposal_id', $row->id);
        WikiRevisionIndex::visible($query, $actor, 'ext_wiki_proposal_events.candidate_id');
        $events = $query->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(21)->get()->all();
        $page = array_slice($events, 0, 20);
        $items = [];
        $names = ProposalInbox::names([...array_column($page, 'actor_id'), ...array_column($page, 'assignee_id')]);
        foreach ($page as $event) {
            $items[] = ['id' => (string) $event->id, 'action' => $event->action, 'candidateId' => (int) $event->candidate_id,
                'baseRevisionId' => $event->base_id === null ? null : (int) $event->base_id,
                'actorId' => $event->actor_id === null ? null : (string) $event->actor_id, 'note' => $event->note,
                'actorName' => $names[$event->actor_id] ?? null, 'assigneeName' => $names[$event->assignee_id] ?? null,
                'paragraphId' => $event->paragraph_id, 'replyTo' => $event->reply_to === null ? null : (string) $event->reply_to,
                'createdAt' => Input::iso($event->created_at)];
        }
        return [$items, count($events) > 20 ? (string) end($page)->id : null];
    }

    public function candidate(User $actor, string $id, int $candidateId): array
    {
        $row = $this->accessible($actor, $id);
        if (!$this->db->table('ext_wiki_proposal_events')->where(['proposal_id' => $row->id, 'candidate_id' => $candidateId])->exists()) {
            throw new ApiError('wiki_candidate_unavailable', 404);
        }
        $revision = $this->history->get(WikiRevisions::KIND, $row->subject, $candidateId);
        if (!WikiRevisions::canRead($actor, $revision['snapshot'])) {
            throw new ApiError('wiki_candidate_unavailable', 404);
        }
        $snapshot = $this->paragraphs->complete($revision['snapshot'], $candidateId);
        $snapshot['paragraphs'] = $this->bylines->describe($snapshot['paragraphs'], public: true);
        $revision['snapshot'] = $snapshot;
        return $revision;
    }

    public function revert(User $actor, string $entryId, int $id, ?int $expected): array
    {
        $entry = $this->entry($actor, $entryId);
        $head = $this->history->head(WikiRevisions::KIND, WikiRevisions::subject($entry));
        $this->sameBase($expected, $head);
        $old = $this->wiki->published($entry, $actor, $id);
        if ($old['parentId'] === null || $head === null) {
            throw new ApiError('wiki_initial_revision', 422);
        }
        $before = $this->wiki->published($entry, $actor, $old['parentId']);
        $current = $this->wiki->published($entry, $actor, $head);
        $result = ProposalContent::rebase($this->paragraphs->complete($old['snapshot'], $id),
            $this->paragraphs->complete($before['snapshot'], $old['parentId']),
            $this->paragraphs->complete($current['snapshot'], $head), $head, $this->paragraphs);
        return $this->open($actor, $entryId, $expected, $result, $old['parentId'], reason: '撤销修订 #'.$id, restoring: true);
    }

    private function accessible(User $actor, string $id): object
    {
        $row = $this->row($actor, $id);
        if ($row->discussion_id !== null) {
            $this->entry($actor, (string) $row->discussion_id);
        }
        return $row;
    }

    public function fieldChange(Discussion $entry, User $actor, array $patch, string $expected): ?array
    {
        return $this->db->transaction(function () use ($entry, $actor, $patch, $expected): ?array {
            $entry = $this->entry($actor, (string) $entry->id, true);
            if (!WikiPost::isDiscussion($entry)) throw new ApiError('wiki_entry_unavailable', 404);
            $before = $this->fields->snapshot($entry, $actor);
            if (!hash_equals($before['revision'], $expected)) {
                return null;
            }
            if (array_key_exists('related', $patch)) {
                $patch['relatedIds'] = array_map('strval', $patch['related']);
                unset($patch['related']);
            }
            $snapshot = WikiRevisions::snapshot($entry);
            $metadata = Metadata::read($snapshot['content']) ?? [];
            $updated = array_replace($metadata, $patch);
            if ($updated === $metadata) {
                return ['proposalId' => null, 'revision' => $expected];
            }
            $snapshot['content'] = Metadata::replaceDraft($snapshot['content'], $updated);
            $pr = $this->open($actor, (string) $entry->id, $this->history->head(WikiRevisions::KIND, WikiRevisions::subject($entry)),
                ProposalContent::snapshot($snapshot));

            return ['proposalId' => $pr['id'], 'revision' => $expected];
        }, 3);
    }

    public static function idOrNull(mixed $value, string $name): ?int
    {
        return $value === null ? null : Input::integer($value, $name, 1, PHP_INT_MAX);
    }

    private function row(User $actor, string $id, bool $lock = false, bool $invited = false): object
    {
        Api::authorize($actor);
        $actor->assertCan('viewForum');
        $row = (new ProposalInbox($this->db))->visible($actor)->where('id', $id)
            ->when(!$invited && !$actor->isAdmin(), fn ($q) => $q->where('author_id', $actor->id))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($row === null || !WikiRevisions::canRead($actor, ['tagIds' => Input::decode($row->candidate_tag_ids)])) {
            throw new ApiError('wiki_proposal_unavailable', 404);
        }
        ProposalInbox::normalizeAssignee($row);
        return $row;
    }

    private function entry(User $actor, string $id, bool $lock = false): Discussion
    {
        return WikiPost::collaborativeDiscussions($actor)->with('firstPost')->whereKey($id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    /** Tags select a new document. Existing discussions retain their exact registered definition. */
    private function definition(User $author, ?Discussion $entry, array $ids): array
    {
        $author->assertCan('viewForum');
        if ($entry !== null) {
            if (!WikiPost::collaborativeDiscussions($author)->whereKey($entry->id)->exists()) {
                throw new ApiError('wiki_entry_unavailable', 403);
            }
            $author->assertCan('edit', $entry->firstPost);
            $type = $this->types->type($entry->ext_document_type, (int) $entry->ext_document_version)
                ?? throw new ApiError('provider_unavailable', 422);
            $stored = WikiRevisions::tagIds($entry);
            if ($ids === $stored) {
                if (!WikiRevisions::canRead($author, ['tagIds' => $ids])) throw new ApiError('wiki_tags_unavailable', 403);
                return $type;
            }
        } else {
            $stored = [];
        }

        $inferred = $this->tags->proposalType($author, $ids, $stored, $entry?->ext_document_type);
        return $type ?? $inferred;
    }

    /** Only an explicit author update can advance a pending new proposal to a newer version of the same type. */
    private function validate(User $author, ?Discussion $entry, array $snapshot, ?string $proposal = null,
        ?int $revision = null, ?array $candidate = null, ?string $expectedSelection = null): array
    {
        $ids = $snapshot['tagIds'];
        $type = $this->definition($author, $entry, $ids);
        $key = $type['typeKey'];
        $version = $type['typeVersion'];
        $selection = Types::token($key, $version);
        if ($candidate !== null) {
            if (!isset($candidate['documentType'], $candidate['documentVersion'])) throw new ApiError('provider_unavailable', 422);
            $pinned = Types::token($candidate['documentType'], $candidate['documentVersion']);
            if ($candidate['documentType'] !== $key || $version < $candidate['documentVersion']
                || ($pinned !== $selection && ($entry !== null || $expectedSelection === null))) {
                throw new ApiError('document_type_changed', 409, meta: ['selection' => $selection, 'expectedSelection' => $pinned]);
            }
        }
        if ($entry === null && $candidate === null && $expectedSelection === null) Input::bad('expectedSelection', 'required_field');
        if ($expectedSelection !== null && $expectedSelection !== $selection) {
            throw new ApiError('document_type_changed', 409, meta: compact('selection', 'expectedSelection'));
        }

        $body = Metadata::body($snapshot['content'], $key === WikiDocument::TYPE);
        foreach (\Local\Ext\Posts\Documents\DocumentLinks::headings($body) as $heading) {
            if (preg_match('/^p-[0-9a-f]{16}$/iD', $heading['anchor'])) Input::bad('content', 'wiki_paragraph_anchor_reserved');
        }
        $template = $entry === null ? $this->templates->mediaFor($ids, $selection) : [];
        $shared = $this->media->reusable($entry, $proposal, $revision, $template);
        if ($key === ArticleDocument::TYPE) {
            if (!empty($snapshot['fieldCitations'])) Input::bad('fieldCitations');
            return [$shared, $type];
        }
        $fields = Metadata::read($snapshot['content']) ?? [];
        Input::fields($fields, Metadata::FIELDS);
        EntryFields::summary($fields);
        EntryFields::strings($fields, 'aliases');
        KeywordTags::read($fields);
        Metadata::related($fields);
        Metadata::extra($fields, $type['fieldSchema']);
        $image = Metadata::image($fields);
        if ($image !== null) {
            $this->images->preview($author, $entry, $image, $shared['image']);
        }
        return [$shared, $type];
    }

    private function sameBase(?int $expected, ?int $head): void
    {
        if ($expected !== $head) {
            throw new ApiError('revision_conflict', 409, meta: ['currentRevisionId' => $head]);
        }
    }
}

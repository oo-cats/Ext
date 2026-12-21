<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\ProposalInbox;

/** Private correspondence about an immutable passage. Public discussion stays on the source post. */
final readonly class Corrections
{
    public function __construct(private ConnectionInterface $db, private Editions $editions,
        private ExportJobs $jobs, private CatalogueGrants $grants) {}

    private function canReview(User $actor, object $edition, bool $lock = false): bool
    {
        $rights = $this->grants->access($actor, (int) $edition->catalogue_id, $lock);
        return $rights['admin'] || $rights['edit'] || $rights['publish'];
    }

    public function create(User $actor, object $edition, array $body): array
    {
        Input::fields($body, ['entry', 'anchor', 'message', 'selection'], ['entry', 'message']);
        $entry = Input::id($body['entry'], 'entry');
        $target = Input::text($body['anchor'] ?? 'doc-'.$entry, 'anchor', 128);
        $message = trim(Input::text($body['message'], 'message', 3000));
        $text = $this->db->table('ext_wiki_read_blocks')
            ->where(['edition_id' => $edition->id, 'entry_id' => $entry, 'target' => $target])->value('body');
        if ($text === null) Input::bad('anchor', 'correction_target_missing');
        $selection = trim(Input::text($body['selection'] ?? '', 'selection', 180, true));
        $context = $selection !== '' && str_contains($text, $selection) ? $selection : mb_substr($text, 0, 180);
        $id = $this->db->table('ext_wiki_corrections')->insertGetId([
            'edition_id' => $edition->id, 'entry_id' => $entry, 'target' => $target, 'context' => $context,
            'author_id' => $actor->id, 'message' => $message, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return ['id' => (string) $id, 'revision' => 1];
    }

    public function listing(User $actor, object $edition, int $after): array
    {
        $review = $this->canReview($actor, $edition);
        $rows = $this->db->table('ext_wiki_corrections')->where('edition_id', $edition->id)
            ->when(!$review, static fn ($q) => $q->where('author_id', $actor->id))
            ->when($after, static fn ($q) => $q->where('id', '<', $after))
            ->orderByDesc('id')->limit(21)->get();
        $ids = $rows->pluck('resolved_in')->filter()->unique()->all();
        $links = [];
        if ($ids) {
            $versions = Editions::released($this->db)->whereIn('e.id', $ids)->get();
            $allowed = $this->jobs->permitted($actor, $versions->mapWithKeys(static fn ($v) => [$v->id => Input::decode($v->access_scope)])->all());
            foreach ($versions as $v) {
                if (isset($allowed[$v->id])) $links[$v->id] = ['id' => $v->id, 'number' => (int) $v->number];
            }
        }
        $linked = $rows->pluck('proposal_id')->filter()->all();
        $visible = $linked ? (new ProposalInbox($this->db))->visible($actor)->whereIntegerInRaw('id', $linked)->pluck('id')->flip() : [];
        $items = [];
        $credits = ReaderIndex::replyCredits($this->db, $edition->id, $rows);
        foreach ($rows->take(20) as $row) {
            $items[] = ['id' => (string) $row->id, 'entry' => (string) $row->entry_id, 'anchor' => $row->target,
                'context' => $row->context, 'message' => $row->message, 'createdAt' => Input::iso($row->created_at),
                'replyCredit' => $credits[$row->target] ?? null,
                'reply' => $row->reply, 'status' => $row->status, 'revision' => (int) $row->revision,
                'proposalId' => isset($visible[$row->proposal_id]) ? (string) $row->proposal_id : null,
                'resolved' => $links[$row->resolved_in] ?? null];
        }
        return ['canReview' => $review, 'canLinkProposal' => $actor->isAdmin(), 'items' => $items,
            'next' => $rows->count() > 20 ? (string) $rows[19]->id : null];
    }

    /** A change to a different post on the same page does not resolve this report. */
    private static function sourceDigest(object $edition, object $report): ?string
    {
        foreach (Input::decode($edition->outline) as $chapter) {
            foreach ($chapter['items'] as $item) {
                if ((int) $item['id'] !== (int) $report->entry_id) continue;
                if (!preg_match('/^doc-\d+-reply-(\d+)(?:-|$)/D', $report->target, $match)) return $item['digest'];
                foreach ($item['replyDigests'] ?? [] as [$post, $digest]) {
                    if ((string) $post === $match[1]) return $digest;
                }
                // Withdrawing the reported reply is also a correction.
                return null;
            }
        }
        throw new ApiError('correction_version_invalid', 422);
    }

    public function review(User $actor, string $id, array $body): array
    {
        Input::fields($body, ['revision', 'status', 'number', 'reply', 'proposalId'], ['revision', 'status']);
        $revision = Input::integer($body['revision'], 'revision');
        $status = Input::option($body['status'], 'status', ['received', 'accepted', 'resolved', 'closed']);
        $reply = trim(Input::text($body['reply'] ?? '', 'reply', 500, true));
        $corrections = $this->db->table('ext_wiki_corrections')->where('id', $id);
        $row = $corrections->first() ?? throw new ApiError('correction_unavailable', 404);
        $edition = $this->editions->load($actor, $row->edition_id);
        if (!$this->canReview($actor, $edition)) throw new ApiError('correction_unavailable', 404);
        $update = ['revision' => $revision + 1, 'status' => $status, 'reply' => $reply, 'resolved_in' => null];
        if (array_key_exists('proposalId', $body)) {
            if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
            $proposal = $body['proposalId'] === null ? null : Input::id($body['proposalId'], 'proposalId');
            if ($proposal && str_starts_with($row->target, 'doc-'.$row->entry_id.'-reply-')) Input::bad('proposalId');
            if ($proposal && !(new ProposalInbox($this->db))->visible($actor)
                ->where(['id' => $proposal, 'discussion_id' => $row->entry_id])->exists()) Input::bad('proposalId');
            $update['proposal_id'] = $proposal;
        }
        if ($status === 'resolved') {
            $number = Input::integer($body['number'] ?? null, 'number', (int) $edition->number + 1);
            $fixed = Editions::released($this->db)->where(['e.manuscript_id' => $edition->manuscript_id, 'e.number' => $number])->value('e.id');
            if (!$fixed) Input::bad('number', 'correction_version_invalid');
            $next = $this->editions->load($actor, $fixed);
            if (self::sourceDigest($edition, $row) === self::sourceDigest($next, $row)) {
                Input::bad('number', 'correction_version_invalid');
            }
            $update['resolved_in'] = $fixed;
        }
        $this->db->transaction(function () use ($actor, $edition, $corrections, $revision, $update): void {
            // Serialize a delegated decision with grant revocation, keeping the lock out of the page comparison.
            if (!$this->canReview($actor, $edition, true)) throw new ApiError('correction_unavailable', 404);
            if (!(clone $corrections)->where('revision', $revision)->update($update)) throw new ApiError('correction_changed', 409);
        }, 3);
        return ['id' => $id, 'revision' => $revision + 1];
    }
}

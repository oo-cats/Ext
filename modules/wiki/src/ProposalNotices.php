<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;

/** Queue only references and event kinds. Draft text and contributor identities stay in the proposal. */
final readonly class ProposalNotices
{
    public const DIRECT = 'wikiProposal';
    public const QUEUE = 'wikiReview';

    public function __construct(private ConnectionInterface $db) {}

    /** Called after the state, activity and invitation writes, with the proposal locked. */
    public function changed(int $proposalId, int $eventId, string $action, User $actor, ?int $replyToActorId = null): void
    {
        $row = $this->db->table('ext_wiki_proposals')->where('id', $proposalId)
            ->first(['candidate_id', 'author_id', 'assigned_reviewer_id', 'status', 'review_state', 'last_activity_id']);
        if (!$row || (int) $row->last_activity_id !== $eventId) return;

        ProposalInbox::normalizeAssignee($row);
        $author = (int) $row->author_id;
        $assigned = (int) $row->assigned_reviewer_id;
        $candidate = (int) $row->candidate_id;
        $newDraft = in_array($action, ['submitted', 'updated', 'rebased'], true);
        $signers = [];
        if ($newDraft || $action === 'confirm-byline') {
            $signers = $this->db->table('ext_wiki_byline_invites')->where('candidate_id', $candidate)
                ->whereNull('confirmed_at')->distinct()->pluck('user_id')->all();
        }
        $lastSignature = $action === 'confirm-byline' && !$signers;
        $recipients = match ($action) {
            'merged', 'closed' => [$author, $assigned],
            'comment' => [$author, $replyToActorId, $author === (int) $actor->id ? $assigned : null],
            'request-changes', 'approve' => [$author],
            'assigned', 'request-review', 'updated' => [$assigned],
            'rebased' => [$author, $assigned],
            'confirm-byline' => $lastSignature ? [$assigned] : [],
            default => [],
        };
        $targets = array_fill_keys(array_filter($recipients), $action);
        if ($newDraft) {
            foreach ($signers as $user) $targets[$user] = 'byline';
        }
        unset($targets[$actor->id]);

        // Retire an outdated private invitation synchronously, including the native alert.
        $terminal = $row->status !== 'open';
        $transfer = in_array($action, ['assigned', 'released'], true);
        if ($terminal || $newDraft || $transfer || $action === 'confirm-byline') {
            $old = $this->db->table(MemberNotices::TABLE)->where('kind', self::DIRECT)
                ->where('notice_key', (string) $proposalId)->orderBy('user_id')->lockForUpdate()->get();
            foreach ($old as $notice) {
                if (isset($targets[$notice->user_id])) continue;
                $reason = Input::decode($notice->content)['action'];
                $resolved = $reason === 'byline' && $action === 'confirm-byline' && (int) $notice->user_id === (int) $actor->id
                    && !in_array($notice->user_id, $signers);
                $passed = $transfer && in_array($reason, ['assigned', 'request-review', 'updated', 'rebased', 'confirm-byline'], true);
                if ($terminal || $newDraft || $resolved || $passed) MemberNotices::withdraw($this->db, $notice);
            }
        }

        $users = $targets ? $this->db->table('users')->whereIntegerInRaw('id', array_keys($targets))
            ->orderBy('id')->pluck('id') : [];
        foreach ($users as $user) {
            $reason = $targets[$user];
            MemberNotices::record($this->db, $user, self::DIRECT, (string) $proposalId, [
                'action' => $reason, 'proposalId' => (string) $proposalId,
                'candidateId' => (string) $candidate, 'eventId' => (string) $eventId,
            ], replace: true);
        }

        // No global sequence across proposals. Re-evaluate the queue on delivery, including silent removals.
        if ($action === 'comment' || ($action === 'confirm-byline' && !$lastSignature)) return;
        $reviewers = ProposalInbox::reviewers()->orderBy('users.id')->pluck('users.id')->all();
        $request = !$terminal && $row->review_state !== 'request-changes' && !in_array($assigned, $reviewers)
            && ($newDraft || $lastSignature || $action === 'released' || $action === 'request-review');
        foreach ($reviewers as $user) {
            $alert = $request && (int) $user !== (int) $actor->id && !isset($targets[$user]);
            MemberNotices::record($this->db, $user, self::QUEUE, 'unassigned', [
                'action' => 'unassigned', 'eventId' => (string) $eventId,
            ], create: $alert, unread: $alert, replace: true);
        }
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** All mutations run inside the caller's transaction with the proposal row locked. */
final readonly class ProposalReview
{
    public function __construct(private ConnectionInterface $db) {}

    /** Compute a short fallback at write time so the list never needs the two document blobs. */
    public static function describeChanges(array $base, array $candidate): string
    {
        if (!$base) return ArticleDocument::matches($candidate) ? '新建共编文章' : '新建 Wiki 条目';
        $changes = [];
        if ($base['title'] !== $candidate['title']) $changes[] = '调整标题';
        if ($base['tagIds'] !== $candidate['tagIds']) $changes[] = '调整标签';
        $old = array_column($base['paragraphs'], null, 'id');
        $count = $credits = 0;
        foreach ($candidate['paragraphs'] as $p) {
            $before = $old[$p['id']] ?? null;
            if (!$before || $before['hash'] !== $p['hash']) ++$count;
            if ($before && ($before['authors'] !== $p['authors'] || $before['anonymous'] !== $p['anonymous']
                || $before['source'] !== $p['source'])) ++$credits;
            unset($old[$p['id']]);
        }
        $count += count($old);
        if ($count) $changes[] = '修改正文 '.$count.' 段';
        elseif ($base['content'] !== $candidate['content']) $changes[] = '调整资料或编排';
        foreach (Bibliography::FIELDS as $field) {
            if (($base[$field] ?? []) !== ($candidate[$field] ?? [])) {
                $changes[] = '调整书目或引用';
                break;
            }
        }
        if ($credits) $changes[] = '调整署名或来源 '.$credits.' 处';
        return implode('，', $changes) ?: '修订内容';
    }

    public function assign(object $row, User $actor, string $action, array $body): void
    {
        $expected = $body['expectedAssigneeId'] === null ? null : Input::id($body['expectedAssigneeId'], 'expectedAssigneeId');
        $current = $row->assigned_reviewer_id === null ? null : (string) $row->assigned_reviewer_id;
        if ($current !== $expected) throw new ApiError('wiki_assignee_changed', 409);
        $next = $action === 'assigned' ? Input::id($body['assigneeId'], 'assigneeId') : null;
        if ($current === $next) return;
        if ($next !== null) {
            $reviewer = ProposalInbox::reviewers()->find($next);
            if (!$reviewer || !(new ProposalInbox($this->db))->visible($reviewer)->where('id', $row->id)->exists()) {
                throw new ApiError('wiki_reviewer_unavailable', 422);
            }
        }
        $this->record($row->id, $action, $row->candidate_id, $row->base_id, $actor, assignee: $next);
    }

    public function feedback(object $row, User $actor, string $action, array $body, ?array $candidate): void
    {
        if ($action === 'request-review') {
            if ((int) $row->author_id !== (int) $actor->id) throw new ApiError('permission_denied', 403);
            if ($row->review_state === $action) return;
        }
        $note = isset($body['note']) ? trim(Input::text($body['note'], 'note', 2000, true)) : '';
        if (in_array($action, ['request-changes', 'comment'], true) && $note === '') Input::bad('note');
        $paragraph = $body['paragraphId'] ?? null;
        if ($paragraph !== null && !in_array($paragraph, array_column($candidate['paragraphs'], 'id'), true)) {
            Input::bad('paragraphId');
        }
        $reply = null;
        if (isset($body['replyTo'])) {
            $source = $this->db->table('ext_wiki_proposal_events')->where('proposal_id', $row->id)
                ->where('id', Input::id($body['replyTo'], 'replyTo'))->whereNotNull('note');
            WikiRevisionIndex::visible($source, $actor, 'ext_wiki_proposal_events.candidate_id');
            $reply = $source->first();
            if (!$reply) Input::bad('replyTo');
        }
        $this->record($row->id, $action, $row->candidate_id, $row->base_id, $actor, $note ?: null,
            $paragraph, $reply);
    }

    public function record(int $id, string $action, int $candidate, ?int $base, User $actor,
        ?string $note = null, ?string $paragraph = null, ?object $reply = null, ?string $assignee = null): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $event = (int) $this->db->table('ext_wiki_proposal_events')->insertGetId([
            'proposal_id' => $id, 'action' => $action, 'candidate_id' => $candidate, 'base_id' => $base,
            'actor_id' => $actor->id, 'note' => $note, 'paragraph_id' => $paragraph, 'reply_to' => $reply?->id,
            'assignee_id' => $assignee, 'created_at' => $now,
        ]);
        $changes = match ($action) {
            'assigned', 'released' => ['assigned_reviewer_id' => $assignee],
            'approve', 'request-changes', 'request-review' => ['review_state' => $action, 'review_event_id' => $event],
            'submitted', 'updated', 'rebased' => ['review_state' => 'pending', 'review_event_id' => 0, 'candidate_event_id' => $event],
            default => [],
        };
        $this->db->table('ext_wiki_proposals')->where('id', $id)
            ->update($changes + ['last_activity_id' => $event, 'updated_at' => $now]);
        (new ProposalNotices($this->db))->changed($id, $event, $action, $actor, $reply?->actor_id);
    }

    public function lastReviewed(int $id, User $actor): ?int
    {
        $events = $this->db->table('ext_wiki_proposal_events')->where('proposal_id', $id)->where('actor_id', $actor->id)
            ->whereIn('action', ['approve', 'request-changes', 'comment']);
        WikiRevisionIndex::visible($events, $actor, 'ext_wiki_proposal_events.candidate_id');
        return $events->orderByDesc('id')->value('candidate_id');
    }

    public function assertInvitations(int $candidateId, ?int $entryId, array $snapshot): void
    {
        $ids = $this->db->table('ext_wiki_byline_invites')->where('candidate_id', $candidateId)->distinct()->pluck('user_id');
        if ($ids->isEmpty()) return;
        $users = User::query()->with('groups')->whereIntegerInRaw('id', $ids->all())->get();
        if ($ids->count() !== $users->count()) Input::bad('authors', 'wiki_byline_user_unavailable');
        foreach ($users as $user) {
            if (!$user->can('viewForum') || !WikiRevisions::canRead($user, $snapshot)
                || ($entryId !== null && !WikiPost::collaborativeDiscussions($user)->whereKey($entryId)->exists())) {
                Input::bad('authors', 'wiki_byline_user_unavailable');
            }
        }
    }

    public static function invitation(array $snapshot, array $pending): array
    {
        $wanted = array_flip(array_column($pending, 'paragraphId'));
        $text = mb_convert_encoding($snapshot['content'], 'UTF-16LE', 'UTF-8');
        $parts = $used = [];
        foreach ($snapshot['paragraphs'] as $p) {
            if (!isset($wanted[$p['id']])) continue;
            foreach ($p['citedKeys'] ?? [] as $key) $used[$key] = true;
            $piece = substr($text, 2 * $p['start'], 2 * ($p['end'] - $p['start']));
            $parts[] = ['id' => $p['id'], 'text' => mb_convert_encoding($piece, 'UTF-8', 'UTF-16LE')];
        }
        return ['candidate' => ['title' => $snapshot['title'], 'content' => '', 'paragraphs' => []],
            'invitedSources' => array_values(array_filter($snapshot['bibliography'] ?? [], static fn ($item) => isset($used[$item['key']]))),
            'invitedParagraphs' => $parts, 'pendingBylines' => $pending, 'canViewActivity' => false];
    }
}

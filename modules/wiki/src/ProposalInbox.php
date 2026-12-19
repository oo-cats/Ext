<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Group\Group;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as Users;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** The same access predicate serves navigation, the inbox and bell notifications. */
final readonly class ProposalInbox
{
    public function __construct(private ConnectionInterface $db) {}

    public static function reviewers(): Users
    {
        return User::query()->whereHas('groups', fn ($q) => $q->where('groups.id', Group::ADMINISTRATOR_ID));
    }

    private function invitations(?User $actor = null): Builder
    {
        return $this->db->table('ext_wiki_byline_invites')->whereNull('confirmed_at')
            ->when($actor, fn ($q) => $q->where('user_id', $actor->id))->select('candidate_id');
    }

    public function visible(User $actor, string $box = 'visible'): Builder
    {
        $query = $this->db->table('ext_wiki_proposals');
        if ($actor->isGuest() || !$actor->can('viewForum')) return $query->whereRaw('0=1');
        WikiRevisionIndex::visible($query, $actor, 'ext_wiki_proposals.candidate_id');
        $query->where(fn ($q) => $q->whereNull('discussion_id')
            ->orWhereIn('discussion_id', WikiPost::collaborativeDiscussions($actor)->select('discussions.id')));
        if (!$actor->isAdmin()) {
            $query->where(fn ($q) => $q->where('author_id', $actor->id)
                ->orWhere(fn ($q) => $q->where('status', 'open')->whereIn('candidate_id', $this->invitations($actor))));
        }
        if ($box === 'visible') return $query;
        if ($box === 'mine') return $query->where('author_id', $actor->id);
        $query->where('status', 'open');
        if ($box === 'unassigned') {
            if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
            return $query->where('review_state', '!=', 'request-changes')->where(fn ($q) =>
                $q->whereNull('assigned_reviewer_id')->orWhereNotIn('assigned_reviewer_id', self::reviewers()->select('users.id')));
        }
        if ($box !== 'todo') Input::bad('box');
        return $query->where(function (Builder $q) use ($actor): void {
            $q->whereIn('candidate_id', $this->invitations($actor))
                ->orWhere(fn ($q) => $q->where('author_id', $actor->id)->where(fn ($q) =>
                    $q->where('review_state', 'request-changes')->orWhereExists(fn ($head) =>
                        $head->selectRaw('1')->from('discussions')->whereColumn('discussions.id', 'ext_wiki_proposals.discussion_id')
                            ->whereColumn('discussions.ext_wiki_head_commit_id', '!=', 'ext_wiki_proposals.base_id'))));
            if ($actor->isAdmin()) {
                $q->orWhere(fn ($q) => $q->where('assigned_reviewer_id', $actor->id)
                    ->where('review_state', '!=', 'request-changes')
                    ->where(fn ($q) => $q->where('review_state', '!=', 'approve')
                        ->orWhereNotIn('candidate_id', $this->invitations())));
            }
        });
    }

    /** Revocation takes effect even when an old row still points at a former administrator. */
    public static function normalizeAssignee(object $row): void
    {
        if ($row->assigned_reviewer_id !== null && !self::reviewers()->whereKey($row->assigned_reviewer_id)->exists()) {
            $row->assigned_reviewer_id = null;
        }
    }

    public function counts(User $actor, ?string $entryId): array
    {
        Api::authorize($actor);
        $actor->assertCan('viewForum');
        $counts = $this->db->query();
        foreach (['open' => 'visible', 'todo' => 'todo', 'unassigned' => 'unassigned'] as $name => $box) {
            if ($box === 'unassigned' && !$actor->isAdmin()) continue;
            $part = $this->visible($actor, $box);
            if ($box === 'visible') $part->where('status', 'open');
            if ($entryId !== null) $part->where('discussion_id', $entryId);
            $counts->selectSub($part->selectRaw('count(*)'), $name);
        }
        $row = $counts->first();
        return ['open' => (int) $row->open, 'todo' => (int) $row->todo,
            'unassigned' => (int) ($row->unassigned ?? 0), 'canReview' => $actor->isAdmin()];
    }

    public function page(User $actor, ?string $entryId, ?string $before, string $box, ?string $status): array
    {
        Api::authorize($actor);
        $actor->assertCan('viewForum');
        $query = $this->visible($actor, $box);
        if ($entryId !== null) $query->where('discussion_id', $entryId);
        if ($status !== null) {
            if (!in_array($status, ['open', 'closed', 'merged'], true)) Input::bad('status');
            $query->where('status', $status);
        }
        // Invited contributors must not be able to infer the timing of private conversations.
        $sort = $actor->isAdmin() ? 'last_activity_id'
            : 'case when author_id = '.(int) $actor->id.' then last_activity_id else candidate_event_id end';
        if ($before !== null) {
            if (!preg_match('/^(0|[1-9]\d{0,18})-([1-9]\d{0,18})$/D', $before, $match)) Input::bad('before');
            $query->whereRaw("($sort < ? or ($sort = ? and id < ?))", [$match[1], $match[1], $match[2]]);
        }
        $rows = $query->select('*')->selectRaw("$sort as sort_id")->orderByDesc('sort_id')->orderByDesc('id')->limit(21)->get();
        $page = $rows->take(20);
        $pending = $this->db->table('ext_wiki_byline_invites')->whereNull('confirmed_at')
            ->whereIntegerInRaw('candidate_id', $page->pluck('candidate_id')->all())
            ->get(['candidate_id', 'user_id'])->groupBy('candidate_id');
        $sources = $this->db->table('discussions')->whereIntegerInRaw('id', $page->pluck('discussion_id')->filter()->all())
            ->get(['id', 'title', 'ext_wiki_head_commit_id'])->keyBy('id');
        $names = self::names([...$page->pluck('author_id'), ...$page->pluck('assigned_reviewer_id')]);
        $assigned = $page->pluck('assigned_reviewer_id')->filter()->unique()->all();
        $active = $assigned ? self::reviewers()->whereIntegerInRaw('users.id', $assigned)->pluck('users.id')->flip() : [];
        $items = [];
        foreach ($page as $row) {
            if (!isset($active[$row->assigned_reviewer_id])) $row->assigned_reviewer_id = null;
            $source = $sources[$row->discussion_id] ?? null;
            $requests = $pending[$row->candidate_id] ?? collect();
            $items[] = self::describe($row, $actor, $names, $requests->contains('user_id', $actor->id),
                $requests->isNotEmpty(), $source?->ext_wiki_head_commit_id) + ['entryTitle' => $source?->title];
        }
        $last = $page->last();
        return [$items, $rows->count() > 20 ? $last->sort_id.'-'.$last->id : null];
    }

    public static function names(array $ids): array
    {
        return User::query()->whereIntegerInRaw('id', array_unique(array_filter($ids)))->get(['id','username'])
            ->pluck('username','id')->all();
    }

    public static function describe(object $row, User $actor, array $names, bool $confirm, bool $pending, ?int $head): array
    {
        $open = $row->status === 'open';
        $author = (int) $row->author_id === (int) $actor->id;
        $full = $author || $actor->isAdmin();
        $assigned = $full && $row->assigned_reviewer_id !== null ? (string) $row->assigned_reviewer_id : null;
        $me = $assigned === (string) $actor->id;
        $next = match (true) {
            !$open => $row->status === 'merged' ? '已合并' : '已关闭',
            $confirm => '待你确认署名',
            !$full => '已确认署名',
            $head !== null && $row->base_id !== null && $head !== (int) $row->base_id => '需同步公开版',
            $row->review_state === 'request-changes' => $author ? '待你回应' : '等待作者回应',
            $pending => '等待署名',
            $row->review_state === 'approve' => '待合并',
            $row->review_state === 'request-review' => $me ? '待你复核' : '待复核',
            $me => '待你审核',
            $actor->isAdmin() && !$assigned => '待认领',
            default => '待审核',
        };
        return [
            'id' => (string) $row->id, 'entryId' => $row->discussion_id === null ? null : (string) $row->discussion_id,
            'authorId' => $full ? (string) $row->author_id : null, 'authorName' => $full ? ($names[$row->author_id] ?? null) : null,
            'title' => $row->title, 'summary' => $full ? $row->summary : null, 'status' => $row->status,
            'documentType' => $row->document_type, 'nextAction' => $next,
            'candidateId' => (int) $row->candidate_id, 'baseRevisionId' => $full && $row->base_id !== null ? (int) $row->base_id : null,
            'canEdit' => $open && $author, 'canMerge' => $open && $actor->isAdmin(),
            'canConfirm' => $open && $confirm, 'createdAt' => Input::iso($row->created_at),
            'updatedAt' => Input::iso($full ? $row->updated_at : $row->created_at),
            'assigneeId' => $assigned, 'assigneeName' => $names[$assigned] ?? null,
            'reviewState' => $full ? $row->review_state : null, 'reviewEventId' => $full ? (int) $row->review_event_id : 0,
            'reviewerId' => $full && $row->reviewer_id !== null ? (string) $row->reviewer_id : null,
            'reviewedAt' => $full ? Input::iso($row->reviewed_at) : null,
        ];
    }
}

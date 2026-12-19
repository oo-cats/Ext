<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Local\Ext\Common\MemberNotice;
use Local\Ext\Common\MemberNotices;

/** The core bell and its unread counts both scope the polymorphic subject. */
final readonly class ProposalNoticeVisibility
{
    public function __construct(private ProposalInbox $inbox) {}

    public function __invoke(User $actor, Builder $query): void
    {
        $query->where('ext_member_notices.user_id', $actor->id)->where(function ($q) use ($actor): void {
            $q->whereNotIn('kind', [ProposalNotices::DIRECT, ProposalNotices::QUEUE, LibraryNotice::KIND]);
            if ($actor->isGuest() || !$actor->can('viewForum')) return;
            $follow = WikiPost::collaborativeDiscussions($actor)->selectRaw('1')
                ->join('ext_wiki_follows as followed', 'followed.discussion_id', '=', 'discussions.id')
                ->where('followed.user_id', $actor->id)
                ->whereColumn('followed.discussion_id', 'ext_member_notices.notice_key')
                ->whereColumn('followed.read_commit_id', '!=', 'discussions.ext_wiki_head_commit_id');
            $q->orWhere(fn ($n) => $n->where('kind', LibraryNotice::KIND)->whereExists($follow->toBase()));
            $direct = $this->inbox->visible($actor)->selectRaw('1')
                ->whereColumn('ext_wiki_proposals.id', 'ext_member_notices.notice_key');
            if (!$actor->isAdmin()) {
                // An invitation alone must never expose an old reviewer notification.
                $direct->where(fn ($p) => $p->where('author_id', $actor->id)
                    ->orWhere('ext_member_notices.content->action', 'byline'));
            }
            $q->orWhere(fn ($n) => $n->where('kind', ProposalNotices::DIRECT)->whereExists($direct));
            if ($actor->isAdmin()) {
                $queue = $this->inbox->visible($actor, 'unassigned')->where('author_id', '!=', $actor->id)->selectRaw('1');
                $q->orWhere(fn ($n) => $n->where('kind', ProposalNotices::QUEUE)->whereExists($queue));
            }
        });
    }

    /** Core caches positive counts for five minutes, even across visibility changes. */
    public static function checkedCount(int $cached, Context $context, bool $new): int
    {
        if (!$cached) return 0;
        $user = $context->getActor();
        $db = $user->getConnection();
        $expired = $db->table(MemberNotices::TABLE)->where('user_id', $user->id)
            ->whereIn('kind', [ProposalNotices::DIRECT, ProposalNotices::QUEUE, LibraryNotice::KIND])
            ->whereNotNull('notification_id')->whereNotIn('id', MemberNotice::query()->whereVisibleTo($user)->select('id'))
            ->orderBy('id')->get(['id', 'revision']);
        if ($expired->isNotEmpty()) {
            $db->transaction(static function () use ($db, $expired): void {
                $rows = $db->table(MemberNotices::TABLE)->whereIntegerInRaw('id', $expired->pluck('id')->all())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($expired as $old) {
                    $row = $rows[$old->id] ?? null;
                    if ($row && $row->revision === $old->revision) MemberNotices::withdraw($db, $row);
                }
            }, 3);
            // A concurrent replacement should remain live, but the old cached count is stale.
            $cache = resolve('cache.store');
            $cache->forget("user.{$user->id}.unread_notification_count");
            $cache->forget("user.{$user->id}.new_notification_count");
            return $new ? $user->getNewNotificationCount() : $user->getUnreadNotificationCount();
        }
        return $cached;
    }

    /** Single notification GET/PATCH endpoints only check the recipient in core. */
    public static function guard(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;
        return $endpoint->action(static function (Context $context) use ($native) {
            $notice = $context->model;
            if (in_array($notice->type, [ProposalNotice::getType(), ProposalQueueNotice::getType(), LibraryNotice::getType()], true)
                && !MemberNotice::query()->whereKey($notice->subject_id)->whereVisibleTo($context->getActor())->exists()) {
                throw new ModelNotFoundException();
            }
            return $native->process($context);
        });
    }
}

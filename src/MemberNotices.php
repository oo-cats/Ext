<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Carbon\Carbon;
use Flarum\Notification\Event\Sent;
use Flarum\Notification\Notification;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Bounties\AwardNotification;
use Local\Ext\Wiki\ProposalNotice;
use Local\Ext\Wiki\ProposalQueueNotice;
use Local\Ext\Wiki\ProposalNotices;
use Psr\Log\LoggerInterface;

final readonly class MemberNotices
{
    public const TABLE = 'ext_member_notices';

    private const BLUEPRINTS = [
        'task' => TaskNotice::class,
        'achievement' => AchievementNotice::class,
        'wallet' => WalletNotice::class,
        'report' => ReportNotice::class,
        'bountyDue' => \Local\Ext\Bounties\DeadlineNotice::class,
        'wikiIssue' => \Local\Ext\Wiki\Export\IssueNotice::class,
        'wikiUpdate' => \Local\Ext\Wiki\LibraryNotice::class,
        'bounty' => AwardNotification::class,
        ProposalNotices::DIRECT => ProposalNotice::class,
        ProposalNotices::QUEUE => ProposalQueueNotice::class,
    ];

    public function __construct(
        private ConnectionInterface $db,
        private Cache $cache,
        private LoggerInterface $log,
        private Dispatcher $events,
    ) {}

    /** Write in the business transaction. A refresh leaves the recipient's read state intact unless explicitly bumped. */
    public static function record(
        ConnectionInterface $db,
        int|string $userId,
        string $kind,
        string $key,
        array $content,
        bool $create = true,
        bool $unread = true,
        ?string $remindAt = null,
        bool $cancelPending = false,
        bool $replace = false,
    ): void {
        if ($db->transactionLevel() === 0 || !isset(self::BLUEPRINTS[$kind])) {
            throw new \LogicException('Member notices require a supported kind and a business transaction.');
        }

        $table = $db->table(self::TABLE);
        $identity = ['user_id' => $userId, 'kind' => $kind, 'notice_key' => $key];
        $now = gmdate('Y-m-d H:i:s');
        $changes = ['content' => Input::json($content), 'remind_at' => $remindAt];
        if ($create) {
            $inserted = $table->insertOrIgnore($identity + $changes + ['unread' => $unread, 'next_run_at' => $unread ? $now : null]);
            if ($inserted || !$replace) return;
        }

        $row = $table->where($identity)->lockForUpdate()->first();
        if ($row === null || ($content == Input::decode($row->content) && $remindAt === $row->remind_at && !$cancelPending)) {
            return;
        }
        $shouldAlert = !$cancelPending && ($unread || (bool) $row->unread);
        $table->update($changes + [
            'unread' => $shouldAlert,
            'next_run_at' => $shouldAlert || $row->notification_id !== null ? $now : null,
            'attempts' => 0,
            'revision' => $row->revision + 1,
        ]);
    }

    /** Remove a locked queue row and its native alert in the same transaction. */
    public static function withdraw(ConnectionInterface $db, object $notice): void
    {
        if (!$db->transactionLevel()) throw new \LogicException('Notice withdrawal requires a transaction.');
        if ($notice->notification_id !== null) {
            $db->table('notifications')->where('id', $notice->notification_id)
                ->where('user_id', $notice->user_id)->where('subject_id', $notice->id)
                ->where('type', self::BLUEPRINTS[$notice->kind]::getType())->delete();
            $db->afterCommit(static function () use ($notice): void {
                $cache = resolve('cache.store');
                $cache->forget("user.{$notice->user_id}.unread_notification_count");
                $cache->forget("user.{$notice->user_id}.new_notification_count");
            });
        }
        $db->table(self::TABLE)->where('id', $notice->id)->delete();
    }

    public function work(int $limit): int
    {
        $processed = 0;
        for ($index = 0; $index < $limit; ++$index) {
            $notice = null;
            try {
                $worked = $this->db->transaction(function () use (&$notice): bool {
                    $notice = $this->db->table(self::TABLE)->where('next_run_at', '<=', gmdate('Y-m-d H:i:s'))
                        ->orderBy('next_run_at')->orderBy('id')->lock('for update skip locked')->first();
                    if ($notice === null) {
                        return false;
                    }

                    $id = $this->deliver($notice);
                    $this->db->table(self::TABLE)->where('id', $notice->id)->update([
                        'notification_id' => $id, 'next_run_at' => null, 'unread' => false, 'attempts' => 0,
                    ]);

                    return true;
                }, 3);
                if (!$worked) {
                    break;
                }
                ++$processed;
            } catch (\Throwable $error) {
                if ($notice === null) {
                    throw $error;
                }
                $this->retry($notice, $error);
            }
        }

        return $processed;
    }

    private function deliver(object $notice): ?int
    {
        $blueprintClass = self::BLUEPRINTS[$notice->kind];
        $type = $blueprintClass::getType();
        $recipient = User::query()->find($notice->user_id);
        if ($notice->kind === 'bountyDue' && (!$recipient || !\Local\Ext\Bounties\Bounties::deadlineVisible($recipient, $notice->notice_key))) {
            self::withdraw($this->db, $notice);
            return null;
        }
        if ($notice->kind === 'wikiIssue' && (!$recipient || !\Local\Ext\Wiki\Export\IssueNotice::allowed($recipient,Input::decode($notice->content)))) {
            self::withdraw($this->db,$notice);
            return null;
        }
        $review = in_array($notice->kind, [ProposalNotices::DIRECT, ProposalNotices::QUEUE, 'wikiUpdate'], true);
        if ($review && (!$recipient?->shouldAlert($type)
            || !MemberNotice::query()->whereKey($notice->id)->whereVisibleTo($recipient)->exists())) {
            self::withdraw($this->db, $notice);
            return null;
        }
        $shouldAlert = $notice->unread && $recipient?->shouldAlert($type);
        $notifications = $this->db->table('notifications')->where('user_id', $notice->user_id);

        if ($notice->notification_id !== null) {
            $notifications->where('id', $notice->notification_id)->where('is_deleted', false);
            if ($review) {
                $current = $notifications->where('type', $type)->where('subject_id', $notice->id)
                    ->lockForUpdate()->first(['read_at']);
                if (!$current) return null;
                $shouldAlert = $shouldAlert && $current->read_at !== null;
            }
            $changes = ['data' => $notice->content];
            if ($shouldAlert) {
                $changes += ['read_at' => null, 'created_at' => Carbon::now()->toDateTimeString()];
            }
            $updated = $notifications->update($changes);
            if ($shouldAlert && $updated) {
                $this->refreshCountsAfterCommit($recipient->id);
                if ($review) {
                    $subject = (new MemberNotice())->forceFill(['id' => $notice->id]);
                    $blueprint = new $blueprintClass($subject, Input::decode($notice->content));
                    $this->db->afterCommit(fn () => $this->events->dispatch(new Sent($blueprint, [$recipient])));
                }
            }

            return (int) $notice->notification_id;
        }

        if (!$shouldAlert) {
            return null;
        }
        $content = Input::decode($notice->content);
        $subject = (new MemberNotice())->forceFill(['id' => $notice->id]);
        $blueprint = $notice->kind === 'bounty'
            ? AwardNotification::fromQueuedNotice($recipient, $content)
            : new $blueprintClass($subject, $content);
        if ($blueprint === null) {
            if (!$recipient->shouldAlert(WalletNotice::getType())) {
                return null;
            }
            $blueprint = new WalletNotice($subject, array_intersect_key($content, array_flip(['title', 'detail', 'route', 'routeParams'])));
        }
        Notification::notify([$recipient], $blueprint);
        $this->refreshCountsAfterCommit($recipient->id);
        $this->db->afterCommit(fn () => $this->events->dispatch(new Sent($blueprint, [$recipient])));

        return $this->nativeId($notifications->where('type', $blueprint::getType()), (int) $blueprint->getSubject()->getAttribute('id'));
    }

    private function nativeId(Builder $notifications, int $subjectId): int
    {
        $id = $notifications->where('subject_id', $subjectId)->orderByDesc('id')->value('id');
        if ($id === null) {
            throw new \RuntimeException('Native notification was not persisted.');
        }

        return (int) $id;
    }

    private function refreshCountsAfterCommit(int $user): void
    {
        // A concurrent reader can refill a cache entry between a native insert and commit.
        $this->db->afterCommit(function () use ($user): void {
            $this->cache->forget("user.$user.unread_notification_count");
            $this->cache->forget("user.$user.new_notification_count");
        });
    }

    private function retry(object $notice, \Throwable $error): void
    {
        $retry = RetryBackoff::afterFailure((int) $notice->attempts, true, time());
        $this->db->table(self::TABLE)->where('id', $notice->id)->where('revision', $notice->revision)
            ->where('attempts', $notice->attempts)->whereNotNull('next_run_at')
            ->update(['attempts' => $retry['attempts'], 'next_run_at' => $retry['nextRunAt']]);
        $this->log->warning('Could not deliver Ext notice', ['noticeId' => $notice->id, 'error' => $error::class]);
    }
}

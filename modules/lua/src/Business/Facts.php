<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use DateTimeImmutable;
use DateTimeZone;
use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Local\Ext\Lua\Context;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Workflow;
use Local\Ext\Wiki\WikiPost;

final readonly class Facts
{
    public function __construct(private ConnectionInterface $db) {}

    public function visibleTopic(User $actor, ?string $id): ?Discussion
    {
        if ($id === null || self::id($id) === null) {
            return null;
        }

        return Discussion::query()->whereVisibleTo($actor)
            ->whereIn('first_post_id', WikiPost::publishedPosts($actor)->select('posts.id'))
            ->find((int) $id);
    }

    public function acknowledgement(Context $context, string $topicId): array
    {
        $subject = $this->subject($context);
        if ($subject === null || $this->visibleTopic($subject, $topicId) === null) {
            return ['state' => 'unknown', 'reason' => 'subject_or_topic_unavailable'];
        }
        $confirmed = $this->db->table('ext_lua_acknowledgements')->where([
            'discussion_id' => $topicId,
            'user_id' => $subject->id,
        ])->where('accepted_at', '<=', self::sqlTime($context->asOf))->exists();

        return ['state' => $confirmed ? 'met' : 'unmet', 'reason' => $confirmed ? 'acknowledged' : 'not_acknowledged'];
    }

    public function saveAcknowledgement(Workflow $workflow, User $actor, string $topicId, bool $accepted): void
    {
        $this->db->transaction(function () use ($workflow, $actor, $topicId, $accepted): void {
            if ($this->visibleTopic($actor, $topicId) === null) {
                throw (new ModelNotFoundException())->setModel(Discussion::class);
            }
            $key = ['discussion_id' => $topicId, 'user_id' => $actor->id];
            $records = $this->db->table('ext_lua_acknowledgements');
            $changed = $accepted
                ? $records->insertOrIgnore([...$key, 'accepted_at' => gmdate('Y-m-d H:i:s')])
                : $records->where($key)->delete();
            if ($changed > 0) {
                $workflow->emit('posts.acknowledgement.updated', $actor, (string) $actor->id, 'topic:'.$topicId, [
                    'topic_id' => $topicId,
                    'accepted' => $accepted,
                ]);
            }
        });
    }

    public function contribution(Context $context, string $scope, int $minimum): array
    {
        $subject = $this->subject($context);
        if ($subject === null) {
            return ['state' => 'unknown', 'reason' => 'subject_unavailable'];
        }
        $wiki = WikiPost::browsableDiscussions($subject);
        if ($scope !== 'all') {
            if (self::id($scope) === null || !(clone $wiki)->whereKey($scope)->exists()) {
                return ['state' => 'unknown', 'reason' => 'wiki_scope_unavailable'];
            }
            $wiki->whereKey($scope);
        }
        $bounds = self::window($context);
        $count = $this->db->table('ext_lua_wiki_contributions')->where('user_id', $subject->id)
            ->whereIn('discussion_id', $wiki->select('discussions.id'))
            ->when($bounds['from'], static fn ($query, $from) => $query->where('occurred_at', '>=', $from))
            ->when($bounds['until'], static fn ($query, $until) => $query->where('occurred_at', '<', $until))
            ->where('occurred_at', '<=', $bounds['as_of'])->count();

        return self::countVerdict($count, $minimum);
    }

    public function subject(Context $context): ?User
    {
        $id = $context->subjectId;
        if ($id === null || self::id($id) === null) {
            return null;
        }
        if ($id === (string) $context->actor->id) {
            return $context->actor;
        }
        // Current business identity is fixed by the host. Only a management actor may look up another user.
        if (!$context->actor->isAdmin()) {
            return null;
        }

        return User::query()->whereVisibleTo($context->actor)->find((int) $id);
    }

    public static function id(string $input): ?int
    {
        return preg_match('/\A[1-9][0-9]{0,9}\z/', $input) && (int) $input <= 4294967295 ? (int) $input : null;
    }

    public static function sqlTime(string $value): string
    {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if ($time === false || $time->format('Y-m-d\TH:i:s\Z') !== $value || (int) $time->format('Y') < 1000) {
            throw new Failure('invalid_utc_time');
        }

        return $time->format('Y-m-d H:i:s');
    }

    public static function window(Context $context): array
    {
        $period = $context->data['period'] ?? [];
        $window = [
            'from' => isset($period['from']) ? self::sqlTime($period['from']) : null,
            'until' => isset($period['until']) ? self::sqlTime($period['until']) : null,
            'as_of' => self::sqlTime($context->asOf),
        ];
        if ($window['from'] !== null && $window['until'] !== null && $window['from'] >= $window['until']) {
            throw new Failure('invalid_activity_period');
        }

        return $window;
    }

    public static function countVerdict(int $count, int $minimum): array
    {
        return ['state' => $count >= $minimum ? 'met' : 'unmet', 'count' => $count, 'minimum' => $minimum];
    }
}

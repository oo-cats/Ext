<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\Discussion\Discussion;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Local\Ext\Lua\Context;
use Local\Ext\Lua\Failure;
use Local\Ext\Wiki\WikiPost;
use PDO;
use PDOException;

final class MysqlRules
{
    private array $procedures = [];

    public function __construct(private readonly ConnectionInterface $db, private readonly Facts $facts) {}

    /** Registered by trusted PHP providers after installing the fixed, read-only routine. */
    public function registerProcedure(string $key, string $procedure, callable $arguments, bool $confirmable = false): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,70}@[1-9][0-9]{0,5}\z/', $key)
            || !preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $procedure)
            || $key === 'native.replies@1' || isset($this->procedures[$key])) {
            throw new InvalidArgumentException('invalid_or_duplicate_sql_rule');
        }

        $this->procedures[$key] = ['name' => $procedure, 'arguments' => $arguments, 'confirmable' => $confirmable];
    }

    public function check(Context $context, string $key, array $arguments): array
    {
        $subject = $this->facts->subject($context);
        if ($subject === null) {
            return ['state' => 'unknown', 'reason' => 'subject_unavailable'];
        }
        $bounds = Facts::window($context);
        if ($key === 'native.replies@1') {
            return $this->countReplies($subject, $bounds, $arguments);
        }
        $procedure = $this->procedures[$key] ?? null;
        if ($procedure === null || ($context->phase === 'decision' && !$context->simulation && !$procedure['confirmable'])) {
            return ['state' => 'unknown', 'reason' => 'sql_rule_unavailable'];
        }
        if ($this->db->getDriverName() !== 'mysql') {
            return ['state' => 'unknown', 'reason' => 'sql_routine_requires_mysql'];
        }

        return $this->callProcedure($subject, $bounds, $procedure['name'], ($procedure['arguments'])($arguments));
    }

    private function countReplies(User $subject, array $bounds, array $arguments): array
    {
        $minimum = $arguments['minimum'] ?? null;
        if (!is_int($minimum) || $minimum < 1 || $minimum > 10000 || array_diff(array_keys($arguments), ['minimum', 'discussion_id']) !== []) {
            throw new Failure('invalid_reply_rule_arguments');
        }

        $guest = new Guest();
        $visibleTopics = Discussion::query()->whereVisibleTo($guest);
        if (isset($arguments['discussion_id'])) {
            $topic = $arguments['discussion_id'];
            if (!is_string($topic) || Facts::id($topic) === null || $this->facts->visibleTopic($guest, $topic) === null) {
                return ['state' => 'unknown', 'reason' => 'reply_topic_unavailable'];
            }
            $visibleTopics->whereKey($topic);
        }

        $count = WikiPost::publishedPosts($guest)->where('posts.user_id', $subject->id)->where('posts.number', '>', 1)
            ->whereNull('posts.ext_parent_post_id')
            ->whereIn('posts.discussion_id', $visibleTopics->select('discussions.id'))
            ->when($bounds['from'], static fn ($query, $from) => $query->where('posts.created_at', '>=', $from))
            ->when($bounds['until'], static fn ($query, $until) => $query->where('posts.created_at', '<', $until))
            ->where('posts.created_at', '<=', $bounds['as_of'])->count();

        return Facts::countVerdict($count, $minimum);
    }

    private function callProcedure(User $subject, array $bounds, string $procedure, array $arguments): array
    {
        $pdo = $this->db->getPdo();
        try {
            $pdo->exec('SET @ext_lua_verdict = NULL, @ext_lua_detail = NULL');
            $statement = $pdo->prepare('CALL `'.$procedure.'`(?,?,?,?,?,@ext_lua_verdict,@ext_lua_detail)');
            try {
                $statement->execute([(string) $subject->id, $bounds['from'], $bounds['until'], $bounds['as_of'], json_encode((object) $arguments, JSON_THROW_ON_ERROR)]);
            } finally {
                $statement->closeCursor();
            }
            $statement = $pdo->query('SELECT @ext_lua_verdict AS verdict');
            try {
                $row = $statement->fetch(PDO::FETCH_ASSOC);
            } finally {
                $statement->closeCursor();
            }
        } catch (PDOException $exception) {
            // Lock conflicts must reach the owning transaction so that it can roll back or retry.
            $error = $exception->errorInfo[1] ?? null;
            if (in_array($error, [1205, 1213], true) || $this->db->transactionLevel() > 0) {
                throw $exception;
            }

            return ['state' => 'unknown', 'reason' => 'sql_rule_failed'];
        }

        return match ($row['verdict'] ?? null) {
            1, '1' => ['state' => 'met'],
            0, '0' => ['state' => 'unmet'],
            default => ['state' => 'unknown', 'reason' => 'sql_verdict_unknown'],
        };
    }
}

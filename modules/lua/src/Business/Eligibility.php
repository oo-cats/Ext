<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Context;
use Local\Ext\Lua\Failure;

final readonly class Eligibility
{
    public function __construct(private ConnectionInterface $db, private Facts $facts) {}

    public function status(Context $context, string $key): array
    {
        $subject = $this->facts->subject($context);
        if ($subject === null) {
            return ['state' => 'unknown', 'reason' => 'subject_unavailable'];
        }

        return $this->forSubject((string) $subject->id, $key, $context->asOf);
    }

    /** For a native policy or a service that has already resolved and authorized the subject. */
    public function forSubject(string $userId, string $key, string $asOf): array
    {
        if (Facts::id($userId) === null || !self::validKey($key)) {
            throw new Failure('invalid_eligibility_target');
        }
        $now = Facts::sqlTime($asOf);
        $grant = $this->db->table('ext_lua_eligibility')->where(['user_id' => $userId, 'eligibility_key' => $key])
            ->where('granted_at', '<=', $now)
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByRaw('expires_at IS NULL DESC')->orderByDesc('expires_at')->first(['expires_at']);

        if ($grant === null) {
            return ['state' => 'unmet', 'reason' => 'no_current_eligibility'];
        }

        return ['state' => 'met', 'expires_at' => self::presentTime($grant->expires_at)];
    }

    public function plan(Context $context, array $items): array
    {
        $context->actor->assertAdmin();
        if (!array_is_list($items) || $items === [] || count($items) > 50) {
            throw new Failure('invalid_eligibility_batch_size');
        }
        $normalized = [];
        $subjects = [];
        foreach ($items as $item) {
            $id = $item['user_id'] ?? '';
            $key = $item['key'] ?? '';
            $change = $item['action'] ?? '';
            if (!is_string($id) || !is_string($key) || Facts::id($id) === null || !self::validKey($key)
                || !in_array($change, ['grant', 'revoke'], true)) {
                throw new Failure('invalid_eligibility_item');
            }
            $this->checkScope($context, $id);
            $expiresAt = isset($item['expires_at']) ? Facts::sqlTime($item['expires_at']) : null;
            if ($expiresAt !== null && ($change !== 'grant' || $expiresAt <= Facts::sqlTime($context->asOf))) {
                throw new Failure('invalid_eligibility_expiry');
            }
            $actionKey = $id.':'.$key;
            if (isset($normalized[$actionKey])) {
                throw new Failure('duplicate_eligibility_target');
            }
            $normalized[$actionKey] = [
                'user_id' => $id,
                'key' => $key,
                'action' => $change,
                'expires_at' => self::presentTime($expiresAt),
            ];
            $subjects[$id] = (int) $id;
        }
        if (User::query()->whereVisibleTo($context->actor)->whereIntegerInRaw('id', array_values($subjects))->count() !== count($subjects)) {
            throw new Failure('eligibility_user_not_found', 404);
        }

        $previous = $this->db->table('ext_lua_eligibility')->where('source', $context->source)
            ->where(static function ($query) use ($normalized): void {
                foreach ($normalized as $item) {
                    $query->orWhere(['user_id' => $item['user_id'], 'eligibility_key' => $item['key']]);
                }
            })->get()->keyBy(static fn ($row) => $row->user_id.':'.$row->eligibility_key);

        $result = [];
        foreach ($normalized as $key => $item) {
            $stored = $previous->get($key);
            $result[] = ['key' => $key, 'data' => [
                ...$item,
                'revision' => (int) ($stored->revision ?? 0),
                'previously_granted' => $stored?->granted_at !== null,
                'previous_expiry' => self::presentTime($stored?->expires_at),
            ]];
        }

        return $result;
    }

    public function apply(Context $context, array $item): array
    {
        $context->actor->assertAdmin();
        $this->checkScope($context, $item['user_id']);
        if ($this->db->table('users')->where('id', $item['user_id'])->lockForUpdate()->first(['id']) === null) {
            return ['state' => 'stale', 'reason' => 'eligibility_user_not_found'];
        }
        $key = ['user_id' => $item['user_id'], 'eligibility_key' => $item['key'], 'source' => $context->source];
        $records = $this->db->table('ext_lua_eligibility');
        $row = (clone $records)->where($key)->lockForUpdate()->first();
        $revision = (int) ($row->revision ?? 0);
        if ($revision !== $item['revision']) {
            return ['state' => 'stale', 'reason' => 'eligibility_source_changed', 'revision' => $revision];
        }
        $now = gmdate('Y-m-d H:i:s');
        $grant = $item['action'] === 'grant';
        $expiresAt = $item['expires_at'] === null ? null : Facts::sqlTime($item['expires_at']);
        if ($expiresAt !== null && $expiresAt <= $now) {
            return ['state' => 'stale', 'reason' => 'eligibility_expired'];
        }
        if (($grant && $row?->granted_at !== null && $row?->expires_at === $expiresAt) || (!$grant && $row?->granted_at === null)) {
            return ['state' => 'unchanged', 'revision' => $revision];
        }
        $values = [
            'revision' => $revision + 1,
            'granted_at' => $grant ? $now : null,
            'expires_at' => $expiresAt,
        ];
        if ($row === null) {
            $records->insert([...$key, ...$values]);
        } else {
            $records->where($key)->update($values);
        }

        return ['state' => 'applied', 'revision' => $revision + 1];
    }

    private function checkScope(Context $context, string $userId): void
    {
        if ($context->phase === 'event' && $userId !== $context->subjectId) {
            throw new Failure('eligibility_event_target_mismatch', 403);
        }
    }

    private static function validKey(string $key): bool
    {
        return (bool) preg_match('/\A[a-z][a-z0-9._-]{0,79}\z/', $key);
    }

    private static function presentTime(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 10).'T'.substr($time, 11, 8).'Z';
    }
}

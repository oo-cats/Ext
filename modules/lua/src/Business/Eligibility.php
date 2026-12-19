<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\V2\Invocation;

final readonly class Eligibility
{
    public function __construct(private ConnectionInterface $db) {}

    /** Preview and execution use the same checks. Only execution locks the subject and its current grant. */
    public function change(Invocation $context, string $action, array $args, bool $preview = false, ?int $approvedRevision = null): array
    {
        $context->actor->assertAdmin();
        $id = $args['user_id'];
        $key = Library::key($args['key']);
        if (Facts::id($id) === null || !$context->permitsUser($id)) {
            throw new Failure('scope_denied', 403);
        }
        $context->restrict('eligibility_keys', $key);
        $grant = $action === 'grant';
        $expires = isset($args['expires_at']) ? Facts::sqlTime($args['expires_at']) : null;
        if ($expires !== null && (!$grant || $expires <= $context->run->as_of)) {
            throw new Failure('invalid_eligibility_expiry');
        }
        $expected = $args['expected_revision'] ?? null;
        if ($expected !== null && !preg_match('/\A(0|[1-9][0-9]{0,9})\z/', $expected)) {
            throw new Failure('invalid_revision');
        }

        $subject = User::query()->whereVisibleTo($context->actor)->whereKey($id);
        $identity = ['user_id' => $id, 'eligibility_key' => $key, 'source' => $context->run->source];
        $records = $this->db->table('ext_lua_eligibility')->where($identity);
        if (!$preview) {
            if ($this->db->transactionLevel() === 0) {
                throw new \LogicException('Eligibility changes must run in the command transaction.');
            }
            $subject->lockForUpdate();
            $records->lockForUpdate();
        }
        if (!$subject->first(['id'])) {
            throw new Failure('eligibility_user_not_found', 404);
        }
        $row = $records->first(['revision', 'granted_at', 'expires_at']);
        $revision = (int) ($row->revision ?? 0);
        if ($approvedRevision !== null && $approvedRevision !== $revision) {
            throw new Failure('plan_conflict', 409);
        }
        if ($expected !== null && (int) $expected !== $revision) {
            return ['state' => 'conflict', 'reason' => 'eligibility_source_changed', 'revision' => $revision];
        }
        if ($expires !== null && $expires <= Library::time()) {
            return ['state' => 'conflict', 'reason' => 'eligibility_expired', 'revision' => $revision];
        }
        $unchanged = $grant === ($row?->granted_at !== null) && (!$grant || $row?->expires_at === $expires);

        if (!$preview && !$unchanged) {
            $values = ['revision' => $revision + 1, 'granted_at' => $grant ? Library::time() : null, 'expires_at' => $expires];
            if ($row === null) {
                $this->db->table('ext_lua_eligibility')->insert($identity + $values);
            } else {
                $records->update($values);
            }
        }

        return ['state' => $unchanged ? 'unchanged' : 'applied', 'revision' => $revision];
    }
}

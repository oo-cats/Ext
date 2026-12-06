<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Lua\Failure;
use Local\Ext\Tasks\TaskFacts;

final readonly class ReviewEvidence
{
    public function __construct(private ConnectionInterface $db, private Tokens $tokens, private TaskFacts $facts) {}

    public function reference(Invocation $context, string $subject, string $achievement, array $fact): string
    {
        return $this->tokens->pack('lua.review:'.$context->run->id, [
            'subject' => $subject, 'achievement' => $achievement, 'digest' => Json::digest($fact),
        ]);
    }

    public function validate(Invocation $context, string $subject, array $refs, bool $apply = false): void
    {
        if ($context->mode !== 'review' || ($context->grant['review_evidence'] ?? 'snapshot') !== 'current') {
            return;
        }
        $context->restrict('facts', 'achievements.status');
        if ($refs === []) {
            throw new Failure('proof_required');
        }
        if ($apply && !$this->db->table('users')->where('id', $subject)->lockForUpdate()->first(['id'])) {
            throw new Failure('plan_conflict', 409);
        }
        foreach ($refs as $reference) {
            try {
                $proof = $this->tokens->unpack('lua.review:'.$context->run->id, $reference, 'proof_refs', 'invalid_proof');
            } catch (ApiError) {
                throw new Failure('invalid_proof');
            }
            if (($proof['subject'] ?? null) !== $subject) {
                throw new Failure('invalid_proof');
            }
            if ($apply) {
                $fact = $this->facts->read('achievements.status', $context->actor, [$subject],
                    ['achievement_id' => $proof['achievement']], ['from' => null, 'until' => null], Input::iso($context->run->as_of), true)[$subject];
                if (!hash_equals($proof['digest'], Json::digest($fact))) {
                    throw new Failure('plan_conflict', 409);
                }
            }
        }
    }
}

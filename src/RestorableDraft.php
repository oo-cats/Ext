<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;

interface RestorableDraft
{
    /** Return the optimistic concurrency values required to replace this draft. */
    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array;

    /** Restore editable content using the normal domain writer. The caller already holds the subject lock. */
    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int;
}

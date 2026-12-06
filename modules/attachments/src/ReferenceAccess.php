<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;

interface ReferenceAccess
{
    /** Decide whether any of the scoped references authorizes reading this attachment. */
    public function allows(User $actor, Builder $references): bool;
}

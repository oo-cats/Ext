<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Closure;
use Flarum\Api\Context;
use Flarum\Discussion\Discussion;

interface TransactionalDocument extends Document
{
    /** Run inside the native creation transaction. The callback publishes and checks the resolved type. */
    public function create(Context $context, array $fields, Closure $publish): Discussion;
}

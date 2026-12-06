<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Discussion\Discussion;
use Flarum\User\User;

interface Document
{
    /** Set module-specific attributes before the discussion is saved. */
    public function prepare(Discussion $discussion, array $type): void;

    /** Save document data within the transaction containing the native discussion and first post. */
    public function save(Discussion $discussion, User $actor, array $fields, array $type, array $templateMedia = []): void;
}

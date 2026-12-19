<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;

/** Expand an authorized revision pointer without exposing internal execution state. */
interface RevisionPreview
{
    public function previewRevision(User $actor, string $subject, array $snapshot): array;
}

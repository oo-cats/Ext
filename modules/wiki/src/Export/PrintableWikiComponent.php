<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;

/**
 * Each request includes requestKey, entry and params using the same shape as WikiComponent::readMany.
 * Key results by requestKey. Return public source discussion IDs (additional to entry) and ordered blocks.
 * Supported blocks: ['text' => string], ['rows' => list<list<string>>],
 * ['image' => attachmentId, 'alt' => string], ['discussion' => id, 'label' => string].
 * Every additional discussion whose data contributes must appear in sources, for permission checks on download.
 */
interface PrintableWikiComponent
{
    public function printMany(User $viewer, array $requests): array;
}

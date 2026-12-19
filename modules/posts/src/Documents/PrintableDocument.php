<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\User\User;

/** Optional conversion of document-specific controls to printable formatter XML. */
interface PrintableDocument
{
    /**
     * Input and output map discussion IDs to parsed first-post XML. Only use data readable
     * through that discussion; omit inaccessible discussions. Called once per type at confirmation.
     */
    public function printSources(User $viewer, array $sources): array;
}

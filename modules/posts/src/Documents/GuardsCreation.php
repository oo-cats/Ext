<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

/** Check the publishing context before Flarum writes the discussion. */
interface GuardsCreation
{
    public function assertCreating(): void;
}

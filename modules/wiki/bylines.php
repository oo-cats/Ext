<?php

declare(strict_types=1);

use Flarum\Extend;
use Local\Ext\Wiki\ProposalApi;

return (new Extend\Routes('api'))
    ->post('/ext/wiki/bylines/{bylines:preview}', 'ext.wiki.bylines.preview', ProposalApi::class)
    ->post('/ext/wiki/proposals/{proposalId:[0-9]+}/{bylines:confirm-byline}', 'ext.wiki.bylines.confirm', ProposalApi::class);

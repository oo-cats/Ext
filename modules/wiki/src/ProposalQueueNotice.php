<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\MemberNoticeBlueprint;

final readonly class ProposalQueueNotice extends MemberNoticeBlueprint
{
    public static function getType(): string
    {
        return 'extWikiReview';
    }
}

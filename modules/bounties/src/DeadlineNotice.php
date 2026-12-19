<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Local\Ext\Common\MemberNoticeBlueprint;

final readonly class DeadlineNotice extends MemberNoticeBlueprint
{
    public static function getType(): string
    {
        return 'extBountyDue';
    }
}

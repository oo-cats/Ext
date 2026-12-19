<?php

declare(strict_types=1);

namespace Local\Ext\Common;

final readonly class ReportNotice extends MemberNoticeBlueprint
{
    public static function getType(): string
    {
        return 'extReportNotice';
    }
}

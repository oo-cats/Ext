<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\MemberNoticeBlueprint;

final readonly class LibraryNotice extends MemberNoticeBlueprint
{
    public const KIND = 'wikiUpdate';

    public static function getType(): string
    {
        return 'extWikiUpdate';
    }
}

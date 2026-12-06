<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Database\AbstractModel;

final class MemberNotice extends AbstractModel
{
    protected $table = MemberNotices::TABLE;
}

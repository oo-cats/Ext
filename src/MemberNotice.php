<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Database\AbstractModel;

final class MemberNotice extends AbstractModel
{
    use \Flarum\Database\ScopeVisibilityTrait;

    protected $table = MemberNotices::TABLE;
}

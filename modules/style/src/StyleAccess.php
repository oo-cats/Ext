<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\ReferenceAccess;

final readonly class StyleAccess implements ReferenceAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function allows(User $actor, Builder $references): bool
    {
        return $actor->can('viewForum') && $this->db->table('ext_style_versions')->where('enabled', true)
            ->whereIn('id', $references->select('subject_id'))->exists();
    }
}

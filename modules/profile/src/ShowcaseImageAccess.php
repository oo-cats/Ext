<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\ReferenceAccess;

final readonly class ShowcaseImageAccess implements ReferenceAccess
{
    public function __construct(private Profiles $profiles) {}

    public function allows(User $actor, Builder $references): bool
    {
        return $actor->can('viewForum') && $this->profiles->allowsShowcaseImage($actor, $references);
    }
}

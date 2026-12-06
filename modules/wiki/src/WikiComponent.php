<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;

interface WikiComponent
{
    public function definition(): array;

    public function readMany(User $viewer, array $requests): array;
}

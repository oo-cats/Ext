<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;

interface DraftProductType extends ProductType
{
    public function validateDraftConfig(User $actor, array $input): array;

    public function validateDraftReference(User $actor, string $id): void;

    public function validateVersionSelection(string $id): void;
}

<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\User\User;
use Local\Ext\Lua\Failure;

final readonly class Invocation
{
    public function __construct(
        public User $actor,
        public object $run,
        public array $grant,
        public array $data,
        public string $mode,
    ) {}

    public function restrict(string $name, string $value): void
    {
        $allowed = $this->grant[$name] ?? [];
        if (!is_array($allowed) || !in_array($value, $allowed, true)) {
            throw new Failure('scope_denied', 403);
        }
    }

    public function people(): ?array
    {
        $bound = $this->grant['user_ids'] ?? null;
        $selection = $this->data['user_ids'] ?? null;

        return $bound === null ? $selection : ($selection === null ? $bound : array_values(array_intersect($bound, $selection)));
    }

    public function permitsUser(string $id): bool
    {
        $ids = $this->people();

        return $ids === null || in_array($id, $ids, true);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\User\User;

final readonly class Context
{
    public function __construct(
        public User $actor,
        public string $phase,
        public string $hook,
        public ?string $subjectId,
        public string $source,
        public string $scope,
        public array $params,
        public array $data,
        public string $asOf,
        public bool $simulation = false,
    ) {}

    public function payload(): array
    {
        return [
            'hook' => $this->hook,
            'phase' => $this->phase,
            'subject_id' => $this->subjectId,
            'scope' => $this->scope,
            'params' => (object) $this->params,
            'data' => (object) $this->data,
            'as_of' => $this->asOf,
        ];
    }
}

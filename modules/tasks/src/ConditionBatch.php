<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;

final readonly class ConditionBatch
{
    public function __construct(public User $actor, public array $subjectIds, public string $definitionId,
        public string $mode, public array $params, public string $periodKey, public array $window,
        public string $asOf, public bool $formal, public array $anchors = [], public bool $optIn = false,
        public ?array $policy = null, public array $canvasWindows = [], public string $timeZone = 'UTC', public array $acceptedFrom = []) {}

    public function withParams(array $params, ?array $subjects = null): self
    {
        return new self($this->actor, $subjects ?? $this->subjectIds, $this->definitionId, $this->mode, $params, $this->periodKey,
            $this->window, $this->asOf, $this->formal, $this->anchors, $this->optIn, $this->policy, $this->canvasWindows,
            $this->timeZone, $this->acceptedFrom);
    }
}

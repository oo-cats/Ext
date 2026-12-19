<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;

final readonly class ConditionBatch
{
    public string $asOf;

    public function __construct(public User $actor, public array $subjectIds, public string $definitionId,
        public string $mode, public array $params, public string $periodKey, public array $window,
        string $asOf, public bool $formal, public array $anchors = [], public bool $optIn = false,
        public ?array $policy = null, public string $timeZone = 'UTC', public array $acceptedFrom = [])
    {
        // Business facts use UTC timestamps with one-second precision and an exclusive end.
        $end = $window['until'] ?? null;
        $this->asOf = $end !== null && $asOf >= $end
            ? gmdate('Y-m-d\TH:i:s\Z', (new \DateTimeImmutable($end))->getTimestamp() - 1) : $asOf;
    }

    public function withParams(array $params, ?array $subjects = null): self
    {
        return new self($this->actor, $subjects ?? $this->subjectIds, $this->definitionId, $this->mode, $params, $this->periodKey,
            $this->window, $this->asOf, $this->formal, $this->anchors, $this->optIn, $this->policy,
            $this->timeZone, $this->acceptedFrom);
    }
}

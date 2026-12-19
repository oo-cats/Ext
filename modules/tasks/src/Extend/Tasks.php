<?php

declare(strict_types=1);

namespace Local\Ext\Tasks\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Tasks\Registry;
use Local\Ext\Tasks\DomainCondition;
use Local\Ext\Tasks\TaskCondition;
use Local\Ext\Tasks\TaskReward;

final class Tasks implements ExtenderInterface
{
    private bool $builtins = false;
    private array $conditions = [];
    private array $rewards = [];

    public function builtins(): self
    {
        $this->builtins = true;

        return $this;
    }

    public function condition(string $class): self
    {
        $this->conditions[] = $class;

        return $this;
    }

    public function reward(string $class): self
    {
        $this->rewards[] = $class;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $builtins = $this->builtins;
        $conditions = $this->conditions;
        $rewards = $this->rewards;
        Registry::configure($container, static function (Registry $registry, Container $container) use ($builtins, $conditions, $rewards): void {
            foreach ($builtins ? DomainCondition::LABELS : [] as $key => $label) {
                $condition = new DomainCondition($key, $container);
                $registry->add('conditions', $condition->definition(), $condition);
            }
            foreach (['conditions' => $conditions, 'rewards' => $rewards] as $kind => $classes) {
                foreach ($classes as $class) {
                    $provider = $container->make($class);
                    if (!is_a($provider, $kind === 'conditions' ? TaskCondition::class : TaskReward::class)) {
                        throw new \LogicException('Invalid task provider: '.$class);
                    }
                    $registry->add($kind, $provider->definition(), $provider);
                }
            }
        });
    }
}

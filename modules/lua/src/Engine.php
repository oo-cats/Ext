<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

final readonly class Engine
{
    public function __construct(private Runner $runner, private Registry $registry) {}

    public function compile(string $source): void
    {
        $this->runner->execute([
            'source' => $source,
            'context' => (object) [],
            'apis' => [],
            'instructions' => 100000,
            'memory_bytes' => 8 * 1024 * 1024,
            'compile_only' => true,
        ], static fn () => throw new Failure('api_stage_denied'), 2);
    }

    public function run(string $source, array $apis, Context $context): array
    {
        $hook = $this->registry->hookDefinition($context->hook);
        $allowed = array_fill_keys($this->registry->allowed($apis, $context), true);
        $actions = [];
        $trace = [];
        $calls = 0;
        $decision = $context->phase === 'decision';
        $result = $this->runner->execute([
            'source' => $source,
            'context' => $context->payload(),
            'apis' => array_keys($allowed),
            'instructions' => $decision ? 100000 : 1000000,
            'memory_bytes' => 8 * 1024 * 1024,
        ], function (string $name, array $args) use ($context, $allowed, $decision, &$actions, &$trace, &$calls): mixed {
            if (++$calls > ($decision ? 12 : 120)) {
                throw new Failure('api_call_limit');
            }
            $started = hrtime(true);
            try {
                if (!isset($allowed[$name])) {
                    throw new Failure('api_stage_denied', 403);
                }
                [$mode, $value] = $this->registry->call($name, $args, $context);
                if ($mode === 'action') {
                    $value = ['planned' => $this->stage($name, $value, $actions)];
                }
                $trace[] = ['name' => $name, 'ms' => intdiv(hrtime(true) - $started, 1000000)];

                return $value;
            } catch (Failure $failure) {
                $trace[] = ['name' => $name, 'error' => $failure->reason, 'ms' => intdiv(hrtime(true) - $started, 1000000)];
                throw $failure;
            }
        }, $decision ? 0.75 : 4);
        if ($calls > ($decision ? 12 : 120)) {
            throw new Failure('api_call_limit');
        }
        if (isset($hook['result'])) {
            Schema::check($result, $hook['result']);
        }

        return ['result' => $result, 'actions' => array_values($actions), 'trace' => $trace];
    }

    private function stage(string $name, mixed $value, array &$actions): int
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
            throw new Failure('invalid_action_plan');
        }
        $next = [];
        $version = $this->registry->versions([$name])[$name];
        foreach ($value as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || $item['key'] === '' || strlen($item['key']) > 240
                || !is_array($item['data'] ?? null) || strlen(Runner::encode($item['data'])) > 4096) {
                throw new Failure('invalid_action_plan');
            }
            $key = hash('sha256', $name."\n".$item['key']);
            $action = ['key' => $key, 'api' => $name, 'api_version' => $version, 'data' => $item['data']];
            $existing = $next[$key] ?? $actions[$key] ?? null;
            if ($existing !== null && $existing !== $action) {
                throw new Failure('conflicting_action');
            }
            $next[$key] = $action;
        }
        if (count($next + $actions) > 500) {
            throw new Failure('action_plan_limit');
        }
        $actions = $next + $actions;

        return count($next);
    }
}

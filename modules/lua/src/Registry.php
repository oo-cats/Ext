<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

final class Registry
{
    private array $apis = [];
    private array $hooks = [];
    private array $workflowApis = [];
    private array $workflowHooks = [];
    private array $workflowFacts = [];
    public const PHASES = ['preview', 'decision', 'event'];

    public function __construct()
    {
        foreach (['all' => 'unmet', 'any' => 'met'] as $operator => $shortCircuit) {
            $this->api('rule.'.$operator, [
                'title' => '合并判定 · '.$operator,
                'description' => '接收一个或多个三态判定，返回合并结果。',
                'phases' => self::PHASES,
                'variadic' => ['type' => 'object', 'properties' => ['state' => [
                    'enum' => ['met', 'unmet', 'unknown'],
                ]], 'required' => ['state']],
                'confirmable' => true,
            ], static function (array $args) use ($shortCircuit): array {
                $result = ['state' => $shortCircuit === 'unmet' ? 'met' : 'unmet'];
                foreach ($args as $verdict) {
                    if ($verdict['state'] === $shortCircuit) {
                        return $verdict;
                    }
                    if ($verdict['state'] === 'unknown') {
                        $result = $verdict;
                    }
                }

                return $result;
            });
        }
    }

    public function api(string $name, array $definition, callable $handler, ?callable $apply = null): void
    {
        self::name($name);
        $phases = $definition['phases'] ?? [];
        $version = $definition['version'] ?? 1;
        if (isset($this->apis[$name]) || $phases === [] || array_diff($phases, self::PHASES)
            || !is_int($version) || $version < 1 || ($apply !== null && in_array('decision', $phases, true))) {
            throw new \LogicException('Invalid Lua API registration: '.$name);
        }
        foreach (array_keys($this->apis) as $registered) {
            if (str_starts_with($registered, $name.'.') || str_starts_with($name, $registered.'.')) {
                throw new \LogicException('Conflicting Lua API namespace: '.$name);
            }
        }
        foreach ($definition['args'] ?? [] as $schema) {
            Schema::definition($schema);
        }
        foreach (['variadic', 'result'] as $member) {
            if (isset($definition[$member])) {
                Schema::definition($definition[$member]);
            }
        }
        $definition['name'] = $name;
        $definition['mode'] = $apply === null ? 'read' : 'action';
        $definition['confirmable'] = $definition['confirmable'] ?? false;
        $definition['version'] = $version;
        $this->apis[$name] = [$definition, $handler, $apply];
    }

    public function hook(string $name, array $definition): void
    {
        self::name($name);
        if (isset($this->hooks[$name]) || !in_array($definition['phase'] ?? null, self::PHASES, true)) {
            throw new \LogicException('Invalid Lua hook registration: '.$name);
        }
        if (isset($definition['result'])) {
            Schema::definition($definition['result']);
        }
        $this->hooks[$name] = ['name' => $name, ...$definition];
    }

    private static function name(string $name): void
    {
        if (strlen($name) > 100 || str_starts_with($name, 'null.')
            || !preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $name)) {
            throw new \LogicException('Invalid Lua registry name: '.$name);
        }
    }

    public function catalog(): array
    {
        return ['apis' => array_values(array_column($this->apis, 0)), 'hooks' => array_values($this->hooks)];
    }

    public function hookDefinition(string $hook): array
    {
        return $this->hooks[$hook] ?? throw new Failure('unknown_hook', 404);
    }

    public function workflowApi(
        string $name, int $version, array $definition, callable $handler, ?callable $predict = null, ?callable $recheck = null,
    ): void
    {
        self::name($name);
        $kind = $definition['kind'] ?? 'read';
        if ($version < 1 || isset($this->workflowApis[$name][$version])
            || !in_array($kind, ['read', 'command', 'report'], true) || ($predict !== null && $kind !== 'command')) {
            throw new \LogicException('Invalid Lua workflow API: '.$name);
        }
        foreach (array_keys($this->workflowApis) as $existing) {
            if (str_starts_with($existing, $name.'.') || str_starts_with($name, $existing.'.')) {
                throw new \LogicException('Conflicting Lua workflow API namespace: '.$name);
            }
        }
        Schema::definition($definition['input']);
        Schema::definition($definition['output']);
        $modes = $kind === 'command' ? ($predict === null ? ['live'] : ['review', 'live']) : ['inspect', 'review', 'live'];
        if ($kind === 'read' && ($definition['online'] ?? false)) {
            $modes[] = 'decision';
        }
        $this->workflowApis[$name][$version] = [[
            ...$definition, 'name' => $name, 'version' => $version, 'kind' => $kind, 'modes' => $modes,
        ], $handler, $predict, $recheck];
    }

    public function workflowHook(string $name, int $version, array $input, string $kind, ?array $output = null): void
    {
        self::name($name);
        if ($version < 1 || isset($this->workflowHooks[$name][$version]) || !in_array($kind, ['action', 'event', 'decision'], true)
            || ($kind === 'decision' && $output === null)) {
            throw new \LogicException('Invalid Lua workflow hook: '.$name);
        }
        Schema::definition($input);
        if ($output !== null) {
            Schema::definition($output);
        }
        $this->workflowHooks[$name][$version] = ['name' => $name, 'version' => $version, 'input' => $input, 'output' => $output, 'kind' => $kind];
    }

    public function workflowMethod(string $name, int $version): array
    {
        return $this->workflowApis[$name][$version] ?? throw new Failure('api_version_unavailable', 409);
    }

    public function workflowHookDefinition(string $name, int $version): array
    {
        return $this->workflowHooks[$name][$version] ?? throw new Failure('hook_version_unavailable', 409);
    }

    public function workflowFact(string $name, int $version, array $input, callable $read): void
    {
        self::name($name);
        Schema::definition($input);
        if ($version < 1 || isset($this->workflowFacts[$name][$version])) {
            throw new \LogicException('Invalid Lua fact registration: '.$name);
        }
        $this->workflowFacts[$name][$version] = [$input, $read];
    }

    public function workflowFactDefinition(string $name, int $version): array
    {
        return $this->workflowFacts[$name][$version] ?? throw new Failure('fact_version_unavailable', 409);
    }

    public function workflowCatalog(): array
    {
        $apis = [];
        $hooks = [];
        $facts = [];
        foreach ($this->workflowApis as $versions) {
            array_push($apis, ...array_values(array_column($versions, 0)));
        }
        foreach ($this->workflowHooks as $versions) {
            array_push($hooks, ...array_values($versions));
        }

        foreach ($this->workflowFacts as $name => $versions) {
            foreach ($versions as $version => [$input]) {
                $facts[] = ['name' => $name, 'version' => $version, 'input' => $input];
            }
        }

        return ['apis' => $apis, 'hooks' => $hooks, 'facts' => $facts];
    }

    public function versions(array $names): array
    {
        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = ($this->apis[$name] ?? throw new Failure('unknown_api'))[0]['version'];
        }

        return $versions;
    }

    public function allowed(array $names, Context $context): array
    {
        return array_values(array_filter($names, function (string $name) use ($context): bool {
            $definition = ($this->apis[$name] ?? throw new Failure('unknown_api'))[0];

            return in_array($context->phase, $definition['phases'], true)
                && ($context->phase !== 'decision' || $context->simulation || $definition['confirmable']);
        }));
    }

    public function call(string $name, array $args, Context $context): array
    {
        [$definition, $handler] = $this->apis[$name] ?? throw new Failure('unknown_api');
        $expected = $definition['args'] ?? [];
        $required = count(array_filter($expected, static fn (array $schema): bool => !($schema['optional'] ?? false)));
        if (!array_is_list($args) || count($args) < $required || count($args) > (isset($definition['variadic']) ? 32 : count($expected))) {
            throw new Failure('invalid_api_arguments');
        }
        foreach ($args as $position => $argument) {
            Schema::check($argument, $expected[$position] ?? $definition['variadic']);
        }
        $value = $handler($args, $context);
        if (isset($definition['result']) && $definition['mode'] === 'read') {
            Schema::check($value, $definition['result']);
        }

        return [$definition['mode'], $value];
    }

    public function apply(string $name, int $version, array $data, Context $context, string $key): array
    {
        if (($this->apis[$name][0]['version'] ?? null) !== $version) {
            throw new Failure('api_version_changed', 409);
        }
        if ($this->allowed([$name], $context) === []) {
            throw new Failure('api_stage_denied', 403);
        }
        $apply = $this->apis[$name][2] ?? throw new Failure('action_unavailable');

        return $apply($data, $context, $key);
    }
}

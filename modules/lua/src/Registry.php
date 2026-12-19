<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

final class Registry
{
    private array $workflowApis = [];
    private array $workflowHooks = [];
    private array $workflowFacts = [];

    private static function name(string $name): void
    {
        if (strlen($name) > 100 || str_starts_with($name, 'null.')
            || !preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $name)) {
            throw new \LogicException('Invalid Lua registry name: '.$name);
        }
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
}

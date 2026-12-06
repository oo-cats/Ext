<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Closure;
use Illuminate\Contracts\Container\Container;

abstract class Registry
{
    private array $types = [];

    public static function configure(Container $container, Closure $register): void
    {
        if (!$container->bound(static::class)) {
            $container->singleton(static::class);
        }
        $container->extend(static::class, static function (self $registry, Container $container) use ($register): self {
            $register($registry, $container);

            return $registry;
        });
    }

    public function add(string $kind, array $definition, ?object $provider = null): void
    {
        $key = Input::typeKey($definition['typeKey'] ?? null);
        $version = Input::integer($definition['typeVersion'] ?? null, 'typeVersion');
        if (isset($this->types[$kind][$key][$version])) {
            throw new \LogicException("Duplicate provider $kind:$key:$version");
        }
        $this->types[$kind][$key][$version] = ['definition' => $definition, 'provider' => $provider];
    }

    public function find(string $kind, string $key, ?int $version = null): ?array
    {
        $versions = $this->types[$kind][$key] ?? [];
        if ($versions === []) {
            return null;
        }

        return $versions[$version ?? max(array_keys($versions))] ?? null;
    }

    public function require(string $kind, string $key, int $version): array
    {
        return $this->find($kind, $key, $version) ?? throw new ApiError('provider_unavailable');
    }

    public function definitions(string $kind, bool $current = false): array
    {
        $result = [];
        foreach ($this->types[$kind] ?? [] as $key => $versions) {
            if ($current) {
                $versions = [max(array_keys($versions)) => $this->find($kind, $key)];
            }
            foreach ($versions as $entry) {
                $result[] = [...$entry['definition'], 'available' => true, 'reasonCode' => null];
            }
        }

        return $result;
    }
}

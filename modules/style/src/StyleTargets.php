<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Posts\PostThemeTarget;
use Local\Ext\Profile\ShowcaseTemplates;
use Local\Ext\Profile\Templates;

final readonly class StyleTargets
{
    public function __construct(private ShowcaseTemplates $templates) {}

    public function all(bool $allVersions = false): array
    {
        $builtins = array_map(self::builtin(...), [Templates::FRAME, ...array_column(Templates::TYPES, 'key'), PostThemeTarget::KEY]);
        $published = $allVersions ? $this->templates->activeVersions() : $this->templates->active();

        return [...$builtins, ...array_values(array_map(self::showcase(...), $published))];
    }

    public function find(string $key, ?int $version = null, bool $lock = false): ?array
    {
        $target = self::builtin($key) ?? self::showcase($this->templates->findActive($key, $version, lock: $lock));

        return $version === null || self::compatible($target, ['targetVersion' => $version]) ? $target : null;
    }

    public function versions(string $key): array
    {
        $builtin = self::builtin($key);
        return $builtin !== null ? [$builtin] : $this->templates->activeVersions(key: $key);
    }

    public static function builtin(string $key): ?array
    {
        if ($key === PostThemeTarget::KEY) {
            return PostThemeTarget::definition();
        }

        $showcase = Templates::target($key);

        return self::showcase($showcase);
    }

    public static function forStyle(array $style): ?array
    {
        $target = self::builtin($style['targetKey']) ?? self::showcase($style['showcaseTemplate'] ?? null);

        return self::compatible($target, $style) ? $target : null;
    }

    public function withRenderers(array $versions, bool $lock = false): array
    {
        $custom = array_filter($versions, static fn (array $style) => isset($style['templateOptions']));
        $templates = $custom === [] ? [] : $this->templates->forVersions($custom, $lock);
        foreach ($custom as $id => $style) {
            $target = $templates[$style['targetKey'].'@'.$style['targetVersion']] ?? null;
            if ($target !== null) {
                $versions[$id]['showcaseTemplate'] = $target;
                $versions[$id]['targetType'] = $target['type'];
                $versions[$id]['templateOptions'] = (object) ShowcaseTemplates::options($target, (array) $style['templateOptions']);
            }
        }

        return $versions;
    }

    private static function showcase(?array $definition): ?array
    {
        return $definition === null ? null : $definition + ['renderer' => 'showcase'];
    }

    public static function compatible(?array $target, array $style): bool
    {
        return $target !== null && in_array($style['targetVersion'], $target['supportedVersions'] ?? [$target['version']], true);
    }
}

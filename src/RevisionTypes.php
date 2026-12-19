<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Closure;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;

/** A module registers the scope of its published history and its optional draft editor together. */
final class RevisionTypes extends Registry
{
    private array $kinds = [];

    public function __construct(private readonly ConnectionInterface $db, private readonly Container $container) {}

    public function register(string $kind, string $label, ?Closure $scope = null, ?string $editor = null,
        string $unavailable = 'revision_restore_unavailable', ?Closure $describe = null): void
    {
        Input::typeKey($kind);
        if (strlen($kind) > 48 || isset($this->kinds[$kind]) || ($editor !== null && !is_subclass_of($editor, RestorableDraft::class))) {
            throw new LogicException("Invalid or duplicate revision type: $kind");
        }
        $this->kinds[$kind] = compact('label', 'scope', 'editor', 'unavailable', 'describe');
    }

    public function labels(): array
    {
        return array_map(static fn ($type) => $type['label'], $this->kinds);
    }

    public function published(User $actor, ?string $only = null): Builder
    {
        $rows = $this->db->table('ext_revision_commits')->where('published', true);
        return $rows->where(function (Builder $kinds) use ($actor, $only): void {
            $kinds->whereRaw('1 = 0');
            foreach ($this->kinds as $kind => $type) {
                if (($only !== null && $only !== $kind) || ($type['scope'] === null && !$actor->isAdmin())) {
                    continue;
                }
                $kinds->orWhere(function (Builder $q) use ($actor, $kind, $type): void {
                    $q->where('kind', $kind);
                    if ($type['scope'] !== null) {
                        ($type['scope'])($q, $actor, $this->db);
                    }
                });
            }
        });
    }

    /** Enrich the already scoped page in one batch per registered module. */
    public function describe(User $actor, \Illuminate\Support\Collection $page): void
    {
        foreach ($page->groupBy('kind') as $kind => $group) {
            $describe = $this->kinds[$kind]['describe'] ?? null;
            if ($describe) $describe($actor, $group, $this->db);
        }
    }

    public function preview(User $actor, array $commit): ?array
    {
        $class = $this->kinds[$commit['kind']]['editor'] ?? null;
        if ($class === null || !is_subclass_of($class, RevisionPreview::class)) {
            return null;
        }

        return $this->container->make($class)->previewRevision($actor, $commit['subject'], $commit['snapshot']);
    }

    public function editor(string $kind): RestorableDraft
    {
        $type = $this->kinds[$kind] ?? [];
        return isset($type['editor']) ? $this->container->make($type['editor'])
            : throw new ApiError($type['unavailable'] ?? 'revision_restore_unavailable', 409);
    }
}

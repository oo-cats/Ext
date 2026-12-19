<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Permissions apply only to a catalogue. Article visibility, authorship and review stay with the source. */
final readonly class CatalogueGrants
{
    public const TABLE = 'ext_wiki_catalogue_grants';

    public function __construct(private ConnectionInterface $db) {}

    private function memberships(User $actor): Builder
    {
        return $this->db->table(self::TABLE)->where('user_id', (int) $actor->id);
    }

    public function hasAny(User $actor): bool
    {
        return $actor->isAdmin() || (!$actor->isGuest() && $this->memberships($actor)->exists());
    }

    public function restrict(Builder $query, User $actor, string $column = 'id'): void
    {
        if (!$actor->isAdmin()) $query->whereIn($column, $this->memberships($actor)->select('catalogue_id'));
    }

    /** @return array{admin:bool,edit:bool,publish:bool,chapters:list<string>} */
    public function access(User $actor, int $id, bool $lock = false): array
    {
        $admin = $actor->isAdmin();
        $row = $admin || $actor->isGuest() ? null : $this->memberships($actor)
            ->where('catalogue_id', $id)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        return self::rights($admin,$row);
    }

    public static function rights(bool $admin, ?object $row): array
    {
        return [
            'admin' => $admin,
            'edit' => $admin || (bool) ($row->can_edit ?? false),
            'publish' => $admin || (bool) ($row->can_publish ?? false),
            'chapters' => Input::decode($row->chapters ?? null),
        ];
    }

    public function requireDraft(User $actor, int $id): array
    {
        $access = $this->access($actor, $id);
        if (!$access['edit'] && !$access['publish'] && !$access['chapters']) throw new ApiError('permission_denied', 403);
        return $access;
    }

    public function requirePublish(User $actor, int $id, bool $lock = false): void
    {
        if (!$this->access($actor, $id, $lock)['publish']) throw new ApiError('permission_denied', 403);
    }

    // A chapter editor can edit that chapter's own title, numbering and entries.
    // The catalogue settings, chapter hierarchy and order always require full edit rights.
    private static function structure(array $selection): array
    {
        unset($selection['signature']);
        $selection['chapters'] = array_map(static fn ($c) => [$c['id'], $c['parentId']], $selection['chapters']);
        ksort($selection);
        return $selection;
    }

    /** Only rebase independent chapters. Conflicts leave the original candidate untouched. */
    public static function mergeChapters(array $base, array $submitted, array $current): array
    {
        if (!isset($base['numbering'], $submitted['numbering'], $current['numbering'])
            || self::structure($base) !== self::structure($submitted)
            || self::structure($base) !== self::structure($current)) {
            throw new ApiError('catalogue_conflict', 409);
        }
        $seen = [];
        foreach ($base['chapters'] as $i => $chapter) {
            $candidate = $submitted['chapters'][$i];
            $latest = $current['chapters'][$i];
            if ($candidate !== $chapter) {
                if ($latest !== $chapter && $latest !== $candidate) {
                    throw new ApiError('catalogue_conflict', 409, meta: ['chapter' => $chapter['id']]);
                }
                $current['chapters'][$i] = $candidate;
            }
            foreach ($current['chapters'][$i]['entries'] as $entry) {
                if (isset($seen[$entry['id']])) throw new ApiError('catalogue_conflict', 409);
                $seen[$entry['id']] = true;
            }
        }
        return $current;
    }

    /** Call after validation, in the save transaction with the catalogue row locked. */
    public function checkChanges(User $actor, int $id, array $before, array $after): void
    {
        $rights = $this->access($actor, $id, true);
        if (!$rights['edit']) {
            if (!$rights['chapters'] || !isset($before['numbering'], $after['numbering'])
                || self::structure($before) !== self::structure($after)) throw new ApiError('permission_denied', 403);
            $allowed = array_fill_keys($rights['chapters'], true);
            foreach ($before['chapters'] as $i => $chapter) {
                if (!isset($allowed[$chapter['id']]) && $chapter !== $after['chapters'][$i]) {
                    throw new ApiError('permission_denied', 403);
                }
            }
            return;
        }

        // Dropping a chapter permanently drops its grants, even if the same ID is later restored.
        $removed = array_diff(array_column($before['chapters'], 'id'), array_column($after['chapters'], 'id'));
        if (!$removed) return;
        $grants = $this->db->table(self::TABLE)->where('catalogue_id', $id)->where('can_edit', false);
        foreach ((clone $grants)->lockForUpdate()->get() as $row) {
            $prior = Input::decode($row->chapters);
            $remaining = array_values(array_diff($prior, $removed));
            if ($prior === $remaining) continue;
            $member = (clone $grants)->where('user_id', $row->user_id);
            if (!$remaining && !$row->can_publish) $member->delete();
            else $member->update(['chapters' => Input::json($remaining), 'version' => bin2hex(random_bytes(16))]);
        }
    }
}

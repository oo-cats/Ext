<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Input;

final readonly class Collection
{
    public const STATUSES = ['planned', 'watching', 'completed', 'paused', 'dropped'];
    public const FAVORITES = 'favorite';
    public const SHOWCASE_SCOPES = [self::FAVORITES, ...self::STATUSES];

    public function __construct(private ConnectionInterface $db, private WikiTags $tags) {}

    public function read(User $actor, string $entryId): array
    {
        WikiPost::browsableDiscussions($actor)->whereKey($entryId)->firstOrFail(['discussions.id']);

        return self::view($this->record($actor, $entryId)->first(['status', 'favorite']), $this->kind($actor, $entryId));
    }

    public function patch(User $actor, string $entryId, array $changes): array
    {
        return $this->db->transaction(function () use ($actor, $entryId, $changes): array {
            WikiPost::browsableDiscussions($actor)->whereKey($entryId)->sharedLock()->firstOrFail(['discussions.id']);
            $kind = $this->kind($actor, $entryId);
            if ($kind === null && isset($changes['status'])) {
                Input::bad('status', 'collection_status_unavailable');
            }

            // Only change supplied columns so simultaneous status and favorite writes can both succeed.
            $key = ['user_id' => $actor->id, 'discussion_id' => $entryId];
            $this->db->table('ext_wiki_collections')->upsert([$key + $changes], array_keys($key), array_keys($changes));
            $record = $this->record($actor, $entryId);
            $state = (clone $record)->lockForUpdate()->first(['status', 'favorite']);
            if ($state->status === null && !$state->favorite) {
                $record->delete();
            }

            return self::view($state, $kind);
        }, 3);
    }

    /** @param array<string, int> $limits Maximum visible entries per configured scope. */
    public function showcaseIds(User $viewer, int $owner, array $limits): array
    {
        if ($limits === []) {
            return [];
        }
        $entries = WikiPost::browsableDiscussions($viewer)->select('discussions.id');
        $works = null;
        $records = $this->db->table('ext_wiki_collections')->where('user_id', $owner);
        $matches = [];
        foreach ($limits as $scope => $limit) {
            $collection = clone $records;
            if ($scope === self::FAVORITES) {
                $collection->where('favorite', true);
                $visible = $entries;
            } else {
                $collection->where('status', $scope);
                if ($works === null) {
                    $works = clone $entries;
                    $this->tags->excludeBySlug($works, $viewer, WikiTags::CHARACTER_SLUG);
                }
                $visible = $works;
            }
            $matches[$scope] = $collection->whereIn('discussion_id', $visible->toBase())
                ->orderByDesc('discussion_id')->limit($limit)->pluck('discussion_id')->map('strval')->all();
        }

        return $matches;
    }

    private function record(User $actor, string $entryId): Builder
    {
        return $this->db->table('ext_wiki_collections')->where(['user_id' => $actor->id, 'discussion_id' => $entryId]);
    }

    private function kind(User $actor, string $entryId): ?string
    {
        $category = $this->tags->forEntries($actor, [$entryId])[$entryId] ?? null;

        return match ($category['slug'] ?? null) {
            'wiki-game' => 'play',
            WikiTags::CHARACTER_SLUG => null,
            default => 'watch',
        };
    }

    private static function view(?object $state, ?string $kind): array
    {
        return ['kind' => $kind, 'status' => $kind === null ? null : ($state->status ?? null),
            'favorite' => (bool) ($state->favorite ?? false)];
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Input;

final readonly class Collection
{
    public const TRACKING = ['watch', 'play'];
    public const STATUSES = ['planned', 'watching', 'completed', 'paused', 'dropped'];
    public const FAVORITES = 'favorite';
    public const SHOWCASE_SCOPES = [self::FAVORITES, ...self::STATUSES];

    public function __construct(private ConnectionInterface $db) {}

    /** The first rendered collection controls the entry. Run only on publication and index creation. */
    public static function modeIn(string $xml): ?string
    {
        if (!str_contains($xml, '<EXTWIKICOMPONENT')) {
            return null;
        }
        $doc = new \DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype) {
            return null;
        }
        foreach ((new \DOMXPath($doc))->query(Markup::COMPONENTS) as $marker) {
            if ($marker->value === 'collection') {
                return self::FAVORITES;
            }
            if (str_starts_with($marker->value, 'collection|mode=')) {
                $mode = substr($marker->value, strlen('collection|mode='));
                if (in_array($mode, self::TRACKING, true)) {
                    return $mode;
                }
            }
        }

        return null;
    }

    public function read(User $actor, string $entryId): array
    {
        $entry = WikiPost::browsableDiscussions($actor)->whereKey($entryId)->firstOrFail([
            'discussions.ext_wiki_collection_mode', 'discussions.ext_wiki_fields->extra->episodes as episodes',
        ]);

        return self::view($this->record($actor, $entryId)->first(['status', 'favorite', 'tracking', 'episode']), $entry->ext_wiki_collection_mode, (int) $entry->episodes);
    }

    public function patch(User $actor, string $entryId, array $changes): array
    {
        return $this->db->transaction(function () use ($actor, $entryId, $changes): array {
            $entry = WikiPost::browsableDiscussions($actor)->whereKey($entryId)->sharedLock()->firstOrFail([
                'discussions.ext_wiki_collection_mode', 'discussions.ext_wiki_fields->extra->episodes as episodes',
            ]);
            $mode = $entry->ext_wiki_collection_mode;
            if ($mode === null && ($changes['favorite'] ?? false)) {
                Input::bad('favorite', 'collection_unavailable');
            }
            if (isset($changes['status']) && !in_array($mode, self::TRACKING, true)) {
                Input::bad('status', 'collection_status_unavailable');
            }

            if (isset($changes['episode']) && ($mode !== 'watch' || $changes['episode'] > (int) $entry->episodes)) {
                Input::bad('episode');
            }
            if (array_key_exists('status', $changes)) {
                $changes['tracking'] = $changes['status'] === null ? null : $mode;
            }
            // Only change supplied columns so simultaneous status and favorite writes can both succeed.
            $key = ['user_id' => $actor->id, 'discussion_id' => $entryId];
            $this->db->table('ext_wiki_collections')->upsert([$key + $changes], array_keys($key), array_keys($changes));
            $record = $this->record($actor, $entryId);
            $state = (clone $record)->lockForUpdate()->first(['status', 'favorite', 'tracking', 'episode']);
            if (!self::hasRecord($state)) {
                $record->delete();
            }

            return self::view($state, $mode, (int) $entry->episodes);
        }, 3);
    }

    /** @param array<string, int> $limits Maximum visible entries per configured scope. */
    public function showcaseIds(User $viewer, int $owner, array $limits): array
    {
        if ($limits === []) {
            return [];
        }
        $entries = WikiPost::browsableDiscussions($viewer)->select('discussions.id')->whereNotNull('discussions.ext_wiki_collection_mode');
        $works = (clone $entries)->whereColumn('discussions.ext_wiki_collection_mode', 'ext_wiki_collections.tracking');
        $records = $this->db->table('ext_wiki_collections')->where('user_id', $owner);
        $matches = [];
        foreach ($limits as $scope => $limit) {
            $collection = clone $records;
            if ($scope === self::FAVORITES) {
                $collection->where('favorite', true);
                $visible = $entries;
            } else {
                $collection->where('status', $scope);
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

    // A mode change can hide progress without deleting the underlying personal record.
    private static function hasRecord(?object $state): bool
    {
        return isset($state->status) || !empty($state->favorite) || isset($state->episode);
    }

    public static function view(?object $state, ?string $mode, int $episodes): array
    {
        $kind = $mode === self::FAVORITES ? null : $mode;
        return ['enabled' => $mode !== null, 'kind' => $kind,
            'status' => $kind !== null && $kind === ($state->tracking ?? null) ? $state->status : null,
            'favorite' => (bool) ($state->favorite ?? false), 'hasRecord' => self::hasRecord($state)]
            + ($mode === 'watch' && $episodes > 0 ? ['episodes' => $episodes, 'episode' => isset($state->episode) ? (int) $state->episode : null] : [])
            + (isset($state->status) && ($state->tracking !== $kind || $kind === null) ? ['hasPreviousStatus' => true] : []);
    }
}

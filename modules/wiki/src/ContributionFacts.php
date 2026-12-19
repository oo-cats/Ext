<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;

final readonly class ContributionFacts
{
    public function __construct(private ConnectionInterface $db) {}

    public function lock(string $entry): void
    {
        if (!$this->db->table('discussions')->where('id', $entry)->sharedLock()->first(['id'])) {
            throw new ApiError('criteria_unknown');
        }
    }

    public function anchor(string $entry, string $subject, bool $body = false): string
    {
        return (string) ($this->db->table($body ? 'ext_wiki_body_contributions' : 'ext_lua_wiki_contributions')->where([
            'discussion_id' => $entry, 'user_id' => $subject,
        ])->orderByDesc('id')->sharedLock()->first(['id'])->id ?? 0);
    }

    /** @param array{fields?: string, body?: string} $after Contribution IDs captured at enrollment. */
    public function counts(User $actor, string $entry, string $subject, array $window, string $asOf, array $after, bool $formal): array
    {
        $member = $subject === (string) $actor->id ? $actor : User::query()->whereVisibleTo($actor)->find($subject);
        if ($member === null || !WikiPost::browsableDiscussions($actor)->whereKey($entry)->exists()
            || ($member !== $actor && !WikiPost::browsableDiscussions($member)->whereKey($entry)->exists())) {
            throw new ApiError('criteria_unknown');
        }

        $result = [];
        foreach ($after as $kind => $anchor) {
            $result[$kind] = $this->count($entry, $subject, $window, $asOf, $anchor, $formal, $kind === 'body');
        }

        return $result;
    }

    private function count(string $entry, string $subject, array $window, string $asOf, string $after, bool $formal, bool $body): array
    {
        $query = $this->db->table($body ? 'ext_wiki_body_contributions' : 'ext_lua_wiki_contributions')->where('discussion_id', $entry)->where('user_id', $subject)
            ->where('id', '>', $after)->where('occurred_at', '<=', self::sqlTime($asOf))
            ->when($window['from'], fn ($q, $value) => $q->where('occurred_at', '>=', self::sqlTime($value)))
            ->when($window['until'], fn ($q, $value) => $q->where('occurred_at', '<', self::sqlTime($value)))
            ->selectRaw('COUNT(*) AS amount, MAX(id) AS last_id');
        $row = ($formal ? $query->sharedLock() : $query)->first();

        return ['count' => (int) $row->amount, 'lastId' => (string) ($row->last_id ?? 0)];
    }

    private static function sqlTime(string $value): string
    {
        return str_replace(['T', 'Z'], [' ', ''], $value);
    }
}

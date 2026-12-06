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

    public function anchor(string $entry, string $subject): string
    {
        return (string) ($this->db->table('ext_lua_wiki_contributions')->where([
            'discussion_id' => $entry, 'user_id' => $subject,
        ])->orderByDesc('id')->sharedLock()->first(['id'])->id ?? 0);
    }

    public function first(User $actor, string $entry, string $subject, array $window, string $asOf, string $after, bool $formal): ?string
    {
        $member = $subject === (string) $actor->id ? $actor : User::query()->whereVisibleTo($actor)->find($subject);
        if ($member === null || !WikiPost::browsableDiscussions($actor)->whereKey($entry)->exists()
            || !WikiPost::browsableDiscussions($member)->whereKey($entry)->exists()) {
            throw new ApiError('criteria_unknown');
        }
        $query = $this->db->table('ext_lua_wiki_contributions')->where('discussion_id', $entry)->where('user_id', $subject)
            ->where('id', '>', $after)->where('occurred_at', '<=', self::sqlTime($asOf))
            ->when($window['from'], fn ($q, $value) => $q->where('occurred_at', '>=', self::sqlTime($value)))
            ->when($window['until'], fn ($q, $value) => $q->where('occurred_at', '<', self::sqlTime($value)))
            ->orderBy('id');
        $row = ($formal ? $query->sharedLock() : $query)->first(['id']);

        return $row === null ? null : (string) $row->id;
    }

    private static function sqlTime(string $value): string
    {
        return str_replace(['T', 'Z'], [' ', ''], $value);
    }
}

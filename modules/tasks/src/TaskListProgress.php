<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Flarum\Extension\ExtensionManager;
use Flarum\User\User;

/** Read-only list hints. Only the task detail and settlement services evaluate arbitrary conditions. */
final readonly class TaskListProgress
{
    public function __construct(private PostScope $scope, private ExtensionManager $extensions) {}

    public function populate(User $viewer, array &$items, array $previews, string $now): void
    {
        $sources = [];
        $dates = [];
        foreach ($previews as $id => [$condition, $window]) {
            $task = $items[$id];
            $status = $task['viewer'];
            if ($status['completion'] || $status['claim'] || $condition['typeVersion'] !== 1
                || ($task['participation'] === 'opt_in' && !$status['participation'])) {
                continue;
            }
            $type = $condition['typeKey'];
            $params = $condition['params'];
            if ($type === RegistrationDays::TYPE) {
                $zone = $task['timeZone'];
                $days = $dates[$zone] ??= RegistrationDays::days($viewer->getRawOriginal('joined_at'), new DateTimeImmutable($now), new DateTimeZone($zone));
                if ($days !== null) $items[$id]['viewer']['progress'] = self::value($days, $params['minimum'], '天');
                continue;
            }
            if (!in_array($type, [PostCount::TYPE, ReceivedLikeCount::TYPE], true) || $params['scope'] !== 'forum'
                || isset($params['minimumBodyCharacters']) || isset($params['minimumRaters']) || isset($params['minimumAverageScore'])
                || $params['metric'] === 'likers') {
                continue;
            }
            $batch = new ConditionBatch($viewer, [(string) $viewer->id], (string) $id, 'claim', $params,
                $status['periodKey'], $window, $now, false, timeZone: $task['timeZone']);
            [$from, $until] = ActivityCount::window($batch);
            if ($status['participation']) {
                $from = max($from ?? '', Progress::acceptanceStart($status['participation']['acceptedAt']));
            }
            $from = $from === null ? null : self::sqlTime($from);
            $until = $until === null ? null : self::sqlTime($until);
            $metric = $params['metric'];
            $nested = $params['includeNested'] ?? false;
            $key = implode('|', [$metric, $nested, $from, $until]);
            $sources[$type][$key]['range'] = [$metric, $nested, $from, $until];
            $sources[$type][$key]['targets'][$id] = $params['minimum'];
        }
        foreach ($sources as $type => $groups) {
            $this->count($items, (int) $viewer->id, $type, array_values($groups), self::sqlTime($now));
        }
    }

    private static function value(int $current, int $target, string $unit): array
    {
        return ['current' => (string) $current, 'target' => (string) $target, 'unit' => $unit];
    }

    private static function sqlTime(string $utc): string
    {
        return str_replace('T', ' ', substr($utc, 0, 19));
    }

    // One query per source, one aggregate per distinct metric/window on this page.
    private function count(array &$items, int $user, string $type, array $groups, string $now): void
    {
        $likes = $type === ReceivedLikeCount::TYPE;
        if ($likes && !$this->extensions->isEnabled('flarum-likes')) return;
        $query = $this->scope->query(['scope' => 'forum'])->where('posts.user_id', $user)->select([]);
        if ($likes) {
            $query->join('post_likes', 'post_likes.post_id', '=', 'posts.id')->whereColumn('post_likes.user_id', '<>', 'posts.user_id');
        }
        $grammar = $query->getGrammar();
        $timestamp = $likes ? 'post_likes.created_at' : 'posts.created_at';
        $time = $grammar->wrap($timestamp);
        $first = $grammar->wrap('posts.id').' = '.$grammar->wrap('discussions.first_post_id');
        $reply = $grammar->wrap('posts.number').' > 1';
        $earliest = $now;
        $query->where($timestamp, '<=', $now);
        foreach ($groups as $index => ['range' => [$metric, $nested, $from, $until]]) {
            $parts = [match ($metric) {
                'likes' => '1', 'first' => $first, 'replies' => $reply, 'all' => "($first OR $reply)",
            }];
            $values = [];
            if (!$likes && !$nested) $parts[] = $grammar->wrap('posts.ext_parent_post_id').' IS NULL';
            if ($from !== null) {
                $parts[] = "$time >= ?";
                $values[] = $from;
            }
            if ($until !== null) {
                $parts[] = "$time < ?";
                $values[] = $until;
            }
            $earliest = min($earliest, $from ?? '');
            $query->selectRaw('COUNT(CASE WHEN '.implode(' AND ', $parts)." THEN 1 END) AS n$index", $values);
        }
        if ($earliest !== '') $query->where($timestamp, '>=', $earliest);
        $row = $query->first();
        $units = ['likes' => '次点赞', 'first' => '首帖', 'replies' => '回复', 'all' => '帖子'];
        foreach ($groups as $index => $group) {
            foreach ($group['targets'] as $id => $target) {
                $items[$id]['viewer']['progress'] = self::value((int) $row->{'n'.$index}, $target, $units[$group['range'][0]]);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Discussion\Discussion;
use Flarum\User\Guest;
use Local\Ext\Wiki\WikiPost;

final class ReplyCount implements TaskCondition
{
    public function definition(): array
    {
        return ['typeKey' => 'posts.reply_count', 'typeVersion' => 1, 'label' => '自己发布的公开回复数（含嵌套）',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ['type' => 'integer', 'title' => '最低回复数', 'minimum' => 1, 'maximum' => 10000],
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $minimum = $batch->params['minimum'];
        $guest = new Guest();
        $posts = WikiPost::publishedPosts($guest)->whereIn('posts.user_id', $batch->subjectIds)
            ->where('posts.number', '>', 1)
            ->whereIn('posts.discussion_id', Discussion::query()->whereVisibleTo($guest)->select('discussions.id'))
            ->when($batch->window['from'], fn ($q, $from) => $q->where('posts.created_at', '>=', self::sqlTime($from)))
            ->when($batch->window['until'], fn ($q, $until) => $q->where('posts.created_at', '<', self::sqlTime($until)))
            ->where('posts.created_at', '<=', self::sqlTime($batch->asOf));

        if ($batch->formal && count($batch->subjectIds) === 1) {
            $count = $posts->select('posts.id')->orderBy('posts.id')->limit($minimum)->sharedLock()->get()->count();
            $counts = [$batch->subjectIds[0] => $count];
        } else {
            $counts = $posts->toBase()->select('posts.user_id')->selectRaw('COUNT(*) AS amount')->groupBy('posts.user_id')->pluck('amount', 'user_id')->all();
        }
        $result = [];
        foreach ($batch->subjectIds as $id) {
            $count = (int) ($counts[$id] ?? 0);
            $result[$id] = ['state' => $count >= $minimum ? 'met' : 'unmet',
                'progress' => ['current' => (string) $count, 'target' => (string) $minimum, 'unit' => '回复']];
        }

        return $result;
    }

    private static function sqlTime(string $time): string
    {
        return str_replace('T', ' ', substr($time, 0, -1));
    }
}

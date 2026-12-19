<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Extension\ExtensionManager;

final readonly class ReceivedLikeCount implements TaskCondition
{
    public const TYPE = 'posts.received_like_count';

    public function __construct(private PostScope $scope, private ExtensionManager $extensions) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '帖子收到的点赞数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'metric' => ['enum' => ['likes', 'likers'], 'default' => 'likes'],
                'minimum' => ActivityCount::minimum('最低收到点赞数'), ...PostScope::fields(), ...ActivityCount::timeFields(),
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public static function normalize(array $params): array
    {
        return ['metric' => $params['metric'], 'minimum' => $params['minimum'], ...PostScope::normalize($params), ...ActivityCount::normalizeTime($params)];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        if (!$this->extensions->isEnabled('flarum-likes')) {
            return ActivityCount::unavailable($batch, 'post_likes_unavailable');
        }
        $posts = $this->scope->query($batch->params);
        if ($posts === null) {
            return ActivityCount::unavailable($batch, 'post_scope_unavailable');
        }
        $likes = $posts->join('post_likes', 'post_likes.post_id', '=', 'posts.id')->whereColumn('post_likes.user_id', '<>', 'posts.user_id');
        if ($batch->params['metric'] === 'likers') {
            return ActivityCount::evaluate($batch, '人', static function ($subjects, $window) use ($likes, $batch) {
                $query = ActivityCount::during(clone $likes, 'post_likes.created_at', $window);
                $voter = $query->getGrammar()->wrap('post_likes.user_id');
                return $query->whereIn('posts.user_id', $subjects)->when($batch->formal, fn ($q) => $q->sharedLock())
                    ->select('posts.user_id')->selectRaw("COUNT(DISTINCT $voter) AS amount")
                    ->groupBy('posts.user_id')->pluck('amount', 'user_id')->all();
            });
        }
        $limit = $batch->formal ? $batch->params['minimum'] : null;

        return ActivityCount::evaluate($batch, '次点赞', static fn ($subjects, $window) => ActivityCount::rows(
            ActivityCount::during(clone $likes, 'post_likes.created_at', $window), $subjects, 'posts.user_id', 'post_likes.post_id', $limit));
    }
}

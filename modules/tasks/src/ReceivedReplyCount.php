<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Extension\ExtensionManager;
use Flarum\Post\CommentPost;
use Illuminate\Database\Query\Builder;

final readonly class ReceivedReplyCount implements TaskCondition
{
    public const TYPE = 'posts.received_reply_count';

    public function __construct(private PostScope $scope, private ExtensionManager $extensions) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '收到的回复数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'replyTo' => ['enum' => ['discussion', 'post'], 'default' => 'discussion'],
                'minimum' => ActivityCount::minimum('最低收到回复数'),
                'includeNested' => ['type' => 'boolean', 'default' => false],
                ...PostScope::fields(), ...ActivityCount::timeFields(),
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public static function normalize(array $params): array
    {
        return ['replyTo' => $params['replyTo'], 'minimum' => $params['minimum'],
            'includeNested' => $params['replyTo'] === 'discussion' && $params['includeNested'],
            ...PostScope::normalize($params), ...ActivityCount::normalizeTime($params)];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $params = $batch->params;
        $posts = $this->scope->query($params);
        if ($posts === null) {
            return ActivityCount::unavailable($batch, 'post_scope_unavailable');
        }
        // Project the target columns under distinct names so Flarum's post visibility scopes remain unambiguous.
        $targets = $posts->getConnection()->table('posts')->where('type', CommentPost::$type)->where('is_private', false)
            ->whereNull('hidden_at')->select('id as target_post_id', 'user_id as recipient_id', 'discussion_id as topic_id');
        $posts->where('posts.number', '>', 1)->whereColumn('posts.user_id', '<>', 'target.recipient_id');
        $limit = $batch->formal ? $params['minimum'] : null;
        if ($params['replyTo'] === 'discussion') {
            $posts->joinSub($targets, 'target', 'target.target_post_id', '=', 'discussions.first_post_id');
            if (!$params['includeNested']) {
                $posts->whereNull('posts.ext_parent_post_id');
            }
            return ActivityCount::evaluate($batch, '回复', static fn ($subjects, $window) => ActivityCount::rows(
                ActivityCount::during(clone $posts, 'posts.created_at', $window), $subjects, 'target.recipient_id', 'posts.id', $limit));
        }

        $posts->whereColumn('target.topic_id', 'posts.discussion_id');
        $direct = [(clone $posts)->joinSub($targets, 'target', 'target.target_post_id', '=', 'posts.ext_parent_post_id')];
        if ($this->extensions->isEnabled('flarum-mentions')) {
            $direct[] = $posts->join('post_mentions_post', 'post_mentions_post.post_id', '=', 'posts.id')
                ->joinSub($targets, 'target', 'target.target_post_id', '=', 'post_mentions_post.mentions_post_id');
        }

        return ActivityCount::evaluate($batch, '回复', static function (array $subjects, array $window) use ($direct, $limit): array {
            $queries = array_map(static fn (Builder $query) => ActivityCount::during(clone $query, 'posts.created_at', $window), $direct);

            return $limit === null ? self::grouped($queries, $subjects) : self::locked($queries, $subjects, $limit);
        });
    }

    private static function grouped(array $queries, array $subjects): array
    {
        $sources = array_map(static fn (Builder $query) => $query->whereIn('target.recipient_id', $subjects)
            ->select('target.recipient_id', 'posts.id as reply_id')->distinct(), $queries);
        $combined = array_shift($sources);
        foreach ($sources as $source) {
            $combined->union($source);
        }

        // Count each reply once for a recipient, even when the reply also quotes another post by them.
        return $combined->getConnection()->query()->fromSub($combined, 'received_replies')
            ->select('recipient_id')->selectRaw('COUNT(*) AS amount')->groupBy('recipient_id')->pluck('amount', 'recipient_id')->all();
    }

    private static function locked(array $queries, array $subjects, int $limit): array
    {
        $results = [];
        foreach ($subjects as $subject) {
            $matched = [];
            foreach ($queries as $query) {
                $new = (clone $query)->where('target.recipient_id', $subject)->whereNotIn('posts.id', $matched)
                    ->distinct()->limit($limit - count($matched))->sharedLock()->pluck('posts.id')->all();
                $matched = [...$matched, ...$new];
                if (count($matched) >= $limit) {
                    break;
                }
            }
            $results[$subject] = count($matched);
        }

        return $results;
    }
}

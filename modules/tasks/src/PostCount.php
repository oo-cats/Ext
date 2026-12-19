<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DOMDocument;
use DOMXPath;
use Illuminate\Database\Query\Builder;
use Local\Ext\Posts\PostActivity;
use Local\Ext\Posts\PostRatings;
use Local\Ext\Wiki\WikiDocument;

final readonly class PostCount implements TaskCondition
{
    public const TYPE = 'posts.activity_count';

    public function __construct(private PostScope $scope) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '自己发布的帖子数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'metric' => ['enum' => ['first', 'all', 'replies'], 'default' => 'all'],
                'minimum' => ActivityCount::minimum('最低帖子篇数'),
                'includeNested' => ['type' => 'boolean', 'default' => false],
                ...PostScope::fields(),
                ...ActivityCount::timeFields(),
                'minimumBodyCharacters' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000000],
                'minimumRaters' => ActivityCount::minimum('每篇至少有多少人评分'),
                'minimumAverageScore' => ['type' => 'string', 'maxLength' => 6],
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public static function normalize(array $params): array
    {
        $normalized = ['metric' => $params['metric'], 'minimum' => $params['minimum'],
            'includeNested' => $params['metric'] !== 'first' && $params['includeNested'],
            ...PostScope::normalize($params), ...ActivityCount::normalizeTime($params)];
        foreach (['minimumBodyCharacters', 'minimumRaters'] as $field) {
            if (isset($params[$field])) {
                $normalized[$field] = $params[$field];
            }
        }
        if (isset($params['minimumAverageScore'])) {
            $normalized['minimumAverageScore'] = PostActivity::score(PostRatings::hundredths($params['minimumAverageScore'], 'condition/minimumAverageScore'));
        }

        return $normalized;
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $params = $batch->params;
        $posts = $this->scope->query($params);
        if ($posts === null) {
            return ActivityCount::unavailable($batch, 'post_scope_unavailable');
        }
        match ($params['metric']) {
            'first' => $posts->whereColumn('posts.id', 'discussions.first_post_id'),
            'replies' => $posts->where('posts.number', '>', 1),
            'all' => $posts->where(fn ($query) => $query->where('posts.number', '>', 1)
                ->orWhereColumn('posts.id', 'discussions.first_post_id')),
        };
        if (!$params['includeNested']) {
            $posts->whereNull('posts.ext_parent_post_id');
        }
        if (isset($params['minimumRaters']) || isset($params['minimumAverageScore'])) {
            $posts->join('ext_post_activity', 'ext_post_activity.post_id', '=', 'posts.id')
                ->where('ext_post_activity.rating_count', '>=', $params['minimumRaters'] ?? 1)
                ->where(fn ($query) => $query->where('posts.number', '>', 1)->orWhereNull('discussions.ext_document_type')
                    ->orWhere('discussions.ext_document_type', '<>', WikiDocument::TYPE));
            if (isset($params['minimumAverageScore'])) {
                $minimumScore = PostRatings::hundredths($params['minimumAverageScore']);
                $grammar = $posts->getGrammar();
                $posts->whereRaw($grammar->wrap('ext_post_activity.rating_sum').' >= '.$grammar->wrap('ext_post_activity.rating_count').' * ?', [$minimumScore]);
            }
        }

        $unit = ['first' => '首帖', 'all' => '帖子', 'replies' => '回复'][$params['metric']];
        $limit = $batch->formal ? $params['minimum'] : null;

        return ActivityCount::evaluate($batch, $unit, static function (array $subjects, array $window) use ($posts, $params, $limit): array {
            $query = ActivityCount::during(clone $posts, 'posts.created_at', $window);
            if (isset($params['minimumBodyCharacters'])) {
                return self::textCounts($query, $subjects, $params['minimumBodyCharacters'], $limit);
            }

            return ActivityCount::rows($query, $subjects, 'posts.user_id', 'posts.id', $limit);
        });
    }

    private static function textCounts(Builder $query, array $subjects, int $minimumCharacters, ?int $limit): array
    {
        $query->whereIn('posts.user_id', $subjects)->whereRaw('CHAR_LENGTH('.$query->getGrammar()->wrap('posts.content').') >= ?', [$minimumCharacters])
            ->select('posts.id', 'posts.user_id', 'posts.content');
        if ($limit !== null) {
            $query->sharedLock();
        }
        $counts = [];
        $reachedLimit = 0;
        // The database narrows the candidates before the formatter's XML is read in small pages.
        foreach ($query->lazyById(100, 'posts.id', 'id') as $post) {
            $count = $counts[$post->user_id] ?? 0;
            if (($limit !== null && $count >= $limit) || !self::bodyMatches($post->content, $minimumCharacters)) {
                continue;
            }
            $counts[$post->user_id] = ++$count;
            if ($count === $limit && ++$reachedLimit === count($subjects)) {
                break;
            }
        }

        return $counts;
    }

    private static function bodyMatches(string $content, int $minimum): bool
    {
        $text = $content;
        if (str_starts_with($content, '<')) {
            $document = new DOMDocument();
            if (!$document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return false;
            }
            $text = '';
            // s, e and i are formatter syntax markers. QUOTE is quoted material.
            foreach ((new DOMXPath($document))->query('//text()[not(ancestor::s or ancestor::e or ancestor::i or ancestor::QUOTE)]') as $node) {
                $text .= $node->nodeValue;
            }
        }

        return mb_strlen(preg_replace('/[\s\p{Z}]+/u', '', $text) ?? '', 'UTF-8') >= $minimum;
    }
}

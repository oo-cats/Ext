<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Local\Ext\Wiki\Export\PrintableWikiComponent;

final readonly class RatingComponent implements WikiComponent, PrintableWikiComponent
{
    public function __construct(private EntryRatings $ratings) {}

    public function definition(): array
    {
        return ['typeKey' => 'ratings', 'typeVersion' => 1, 'label' => 'ratings', 'rendererKey' => 'wiki.ratings',
            'paramsSchema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false]];
    }

    public function readMany(User $viewer, array $requests): array
    {
        $stats = $this->ratings->summaries(array_map(static fn ($r) => (int) $r['entry']->id, $requests));
        $out = [];
        foreach ($requests as $r) $out[$r['requestKey']] = ['data' => $stats[$r['entry']->id], 'cursor' => null];
        return $out;
    }

    public function printMany(User $viewer, array $requests): array
    {
        $result = [];
        foreach ($this->readMany($viewer, $requests) as $key => ['data' => $rating]) {
            if (!$rating['count']) {
                $result[$key] = ['blocks' => [['text' => '暂无评分']]];
                continue;
            }
            $rows = [['分数', '分布', '票数']];
            $peak = max($rating['distribution']);
            foreach (array_reverse($rating['distribution'], true) as $index => $count) {
                $rows[] = [($index + 1).' 分', str_repeat('■', (int) round($count / $peak * 16)), $count.' 票'];
            }
            $result[$key] = ['blocks' => [['text' => $rating['average'].' / 10　'.$rating['count'].' 人评分'], ['rows' => $rows]]];
        }
        return $result;
    }
}

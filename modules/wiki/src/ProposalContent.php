<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\TextMerge;
use Local\Ext\Posts\Documents\Rules;

final class ProposalContent
{
    public static function snapshot(array $body): array
    {
        $content = Input::text($body['content'], 'content', 63000);
        return ['title' => trim(Input::text($body['title'], 'title', 200)), 'content' => $content,
            'tagIds' => Rules::tagIds($body['tagIds'], limit: 30)] + Bibliography::read($body);
    }

    public static function rebase(array $base, array $mine, array $head, int $headId, ?Paragraphs $paragraphs = null): array
    {
        $conflicts = [];
        $choose = static function (string $name, mixed $base, mixed $mine, mixed $head) use (&$conflicts) {
            if ($mine === $base) {
                return $head;
            }
            if ($head !== $base && $head !== $mine) {
                $conflicts[] = $name;
            }
            return $mine;
        };
        $title = $choose('title', $base['title'], $mine['title'], $head['title']);
        $tagIds = $choose('tagIds', $base['tagIds'], $mine['tagIds'], $head['tagIds']);
        $references = Bibliography::merge($base, $mine, $head, $choose, $conflicts);
        $article = ArticleDocument::matches($mine);
        $mergedRows = null;
        if ($paragraphs && isset($base['paragraphs'], $mine['paragraphs'], $head['paragraphs'])) {
            [$base['content'], $mine['content'], $head['content'], $mergedRows] =
                ParagraphMerge::mask($base, $mine, $head, $headId);
        }
        if ($mine['content'] === $base['content'] || $head['content'] === $base['content'] || $mine['content'] === $head['content']) {
            $content = $choose('content', $base['content'], $mine['content'], $head['content']);
        } elseif ($article) {
            // A horizontal rule is ordinary Markdown in a collaborative article.
            $content = TextMerge::merge($base['content'], $mine['content'], $head['content']);
            if ($content === null) $conflicts[] = 'content';
        } else {
            $sources = [$base['content'], $mine['content'], $head['content']];
            $headers = array_map(static fn ($s) => preg_match(Metadata::BLOCK, $s, $m) ? $m[0] : '', $sources);
            $bodies = array_map(static fn ($s, $h) => substr($s, strlen($h)), $sources, $headers);
            $body = TextMerge::merge(...$bodies);
            if ($body === null) {
                $conflicts[] = 'content';
                $body = $bodies[1];
            }
            $values = array_map(static fn ($s) => Metadata::read($s) ?? [], $sources);
            $merged = [];
            foreach (array_keys($values[0] + $values[1] + $values[2]) as $key) {
                [$present, $value] = $choose('fields.'.$key, ...array_map(
                    static fn ($v) => [array_key_exists($key, $v), $v[$key] ?? null], $values));
                if ($present) {
                    $merged[$key] = $value;
                }
            }
            $header = TextMerge::merge(...$headers);
            if ($header !== null) {
                $content = $header.$body;
            } elseif ($values[1] === $values[0] || $values[2] === $values[0]
                || preg_match('/(?:^|[ \t])#/m', implode("\n", $headers))) {
                // Re-serializing would discard comments or an explicit formatting edit.
                $conflicts[] = 'content.format';
                $content = $mine['content'];
            } else {
                $content = Metadata::replaceDraft($body, $merged);
            }
        }
        if ($conflicts) {
            throw new ApiError('wiki_rebase_conflict', 409, meta: ['fields' => $conflicts, 'currentRevisionId' => $headId]);
        }

        $extra = [];
        if ($mergedRows !== null) {
            [$content, $rows] = ParagraphMerge::restore($content, $mergedRows, $paragraphs, $headId, $article, $cited);
            $extra['paragraphs'] = $rows;
            if ($cited) $extra['citedKeys'] = $cited;
        }
        // A deletion is safe if the merged text and fields no longer use the key.
        $removed = array_diff(array_column($base['bibliography'] ?? [], 'key'), array_column($references['bibliography'] ?? [], 'key'));
        if ($removed) {
            $used = [...($extra['citedKeys'] ?? []), ...array_column($references['fieldCitations'] ?? [], 'key')];
            $dangling = array_values(array_intersect($removed, $used));
            if ($dangling) {
                throw new ApiError('wiki_rebase_conflict', 409, meta: [
                    'fields' => array_map(static fn ($key) => 'bibliography.'.$key, $dangling), 'currentRevisionId' => $headId,
                ]);
            }
        }
        return self::snapshot(compact('title', 'content', 'tagIds') + $references) + $extra;
    }
}

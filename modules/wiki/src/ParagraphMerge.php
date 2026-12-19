<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\TextMerge;

/** Merge positions separately from the text and credit of each stable block. */
final class ParagraphMerge
{
    private static function conflict(int $head, string $field): never
    {
        throw new ApiError('wiki_rebase_conflict', 409, meta: ['fields' => ['content', $field], 'currentRevisionId' => $head]);
    }

    private static function split(array $snapshot): array
    {
        $source = mb_convert_encoding($snapshot['content'], 'UTF-16LE', 'UTF-8');
        $read = static fn ($start, $length = null) => mb_convert_encoding(
            substr($source, 2 * $start, $length === null ? null : 2 * $length), 'UTF-8', 'UTF-16LE');
        $offset = 0;
        $blocks = [];
        $masked = '';
        foreach ($snapshot['paragraphs'] as $row) {
            $id = $row['id'];
            $blocks[$id] = ['text' => $read($row['start'], $row['end'] - $row['start']),
                'credit' => array_intersect_key($row, array_flip(['authors', 'anonymous', 'source', 'origins']))];
            $masked .= $read($offset, $row['start'] - $offset)."\x1e".$id."\x1f";
            $offset = $row['end'];
        }
        return [$masked.$read($offset), $blocks];
    }

    public static function mask(array $base, array $mine, array $head, int $headId): array
    {
        [$a, $old] = self::split($base);
        [$b, $ours] = self::split($mine);
        [$c, $theirs] = self::split($head);
        $merged = [];
        foreach (array_keys($old + $ours + $theirs) as $id) {
            $o = $old[$id] ?? null;
            $m = $ours[$id] ?? null;
            $h = $theirs[$id] ?? null;
            if ($m === $o || $h === $o || $m === $h) {
                $row = $m === $o ? $h : $m;
                if ($row !== null) $merged[$id] = $row;
                continue;
            }
            if (!$m || !$h || !$o) self::conflict($headId, 'paragraphs.'.$id);
            $text = TextMerge::merge($o['text'], $m['text'], $h['text']);
            if ($text === null) self::conflict($headId, 'paragraphs.'.$id.'.text');
            $credit = [];
            foreach ($o['credit'] as $field => $value) {
                $x = $m['credit'][$field];
                $y = $h['credit'][$field];
                if ($x !== $value && $y !== $value && $x !== $y) self::conflict($headId, 'paragraphs.'.$id.'.'.$field);
                $credit[$field] = $x === $value ? $y : $x;
            }
            if ($credit['anonymous'] && $credit['authors']) self::conflict($headId, 'paragraphs.'.$id.'.authors');
            $merged[$id] = compact('text', 'credit');
        }
        return [$a, $b, $c, $merged];
    }

    public static function restore(string $masked, array $rows, Paragraphs $parser, int $headId, bool $article = false, ?array &$cited = null): array
    {
        $order = [];
        $content = preg_replace_callback('/\x1e(p-[0-9a-f]{16})\x1f/', static function ($m) use ($rows, &$order, $headId) {
            $id = $m[1];
            if (!isset($rows[$id]) || isset($order[$id])) self::conflict($headId, 'paragraphs.order');
            $order[$id] = true;
            return $rows[$id]['text'];
        }, $masked);
        $blocks = $parser->blocks($content, article: $article, cited: $cited);
        if (count($order) !== count($rows) || count($rows) !== count($blocks)) self::conflict($headId, 'paragraphs.order');
        foreach (array_keys($order) as $i => $id) {
            if ($blocks[$i]['hash'] !== hash('sha256', $rows[$id]['text'])) self::conflict($headId, 'paragraphs.'.$id);
            $blocks[$i] += compact('id') + $rows[$id]['credit'];
        }
        return [$content, $blocks];
    }
}

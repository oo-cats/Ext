<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;

/** Search and attribution use the published, sanitized HTML, never the mutable forum body. */
final class ReaderIndex
{
    /** One frozen credit block per selected reply, shared by search and private corrections. */
    public static function replyCredits(ConnectionInterface $db, string $edition, iterable $rows): array
    {
        $targets = $entries = [];
        foreach ($rows as $row) {
            if (!preg_match('/^doc-(\d+)-reply-\d+/', $row->target, $match)) continue;
            $targets[$row->target] = $match[0];
            $entries[(int) $match[1]] = true;
        }
        if (!$targets) return [];
        $credits = $db->table('ext_wiki_read_blocks')->where('edition_id', $edition)
            ->whereIntegerInRaw('entry_id', array_keys($entries))->whereIn('target', array_unique($targets))->pluck('body', 'target');
        return array_map(static fn ($target) => $credits[$target] ?? null, $targets);
    }

    public static function store(ConnectionInterface $db, array $pages, array $outline): void
    {
        $byId = array_column($pages, null, 'discussion_id');
        $blocks = $links = [];
        foreach ($outline as $chapter) {
            foreach ($chapter['items'] as $item) {
                $page = $byId[$item['id']] ?? throw new ApiError('edition_unavailable', 409);
                $base = ['edition_id' => $page['edition_id'], 'entry_id' => $item['id']];
                $prefix = 'doc-'.$item['id'];
                $blocks[] = $base + ['target' => $prefix, 'body' => $item['title']];
                $doc = new DOMDocument();
                $doc->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$page['html'].'</body></html>',
                    LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new DOMXPath($doc);
                // Use the renderer's source-local targets. Editorial copy takes no paragraph numbers.
                foreach ($xpath->query('//body/*') as $node) {
                    $parts = [];
                    self::collect($node, '', $parts);
                    unset($parts['']);
                    foreach ($parts as $target => $text) {
                        $blocks[] = $base + ['target' => $target, 'body' => self::plain($text)];
                        if (count($blocks) >= 100) self::flush($db, 'ext_wiki_read_blocks', $blocks);
                    }
                }
                foreach ($xpath->query('//body//a[@id]') as $link) {
                    if (!preg_match('/^'.$prefix.'-r-(\d+)$/D', $link->getAttribute('id'), $position)
                        || !preg_match('/^#(doc-(\d+)(?:-[\w-]+)?)$/D', $link->getAttribute('href'), $match)
                        || !isset($byId[$match[2]]) || $xpath->query('ancestor::*[@class="ExtEdition-generated"]', $link)->length) continue;
                    $links[] = $base + ['ordinal' => (int) $position[1], 'target_entry' => $match[2], 'target' => $match[1],
                        'context' => self::context($link)];
                    if (count($links) >= 100) self::flush($db, 'ext_wiki_read_links', $links);
                }
            }
        }
        self::flush($db, 'ext_wiki_read_blocks', $blocks);
        self::flush($db, 'ext_wiki_read_links', $links);
    }

    /** Assign every text run to its nearest target. A signed paragraph inside a block is indexed only once. */
    private static function collect(DOMElement $node, string $target, array &$parts): void
    {
        if ($node->tagName !== 'a') $target = $node->getAttribute('id') ?: $target;
        $parts[$target] ??= '';
        if ($node->tagName === 'img') $parts[$target] .= ' '.$node->getAttribute('alt').' ';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) $parts[$target] .= $child->nodeValue;
            elseif ($child instanceof DOMElement) self::collect($child, $target, $parts);
        }
        if (in_array($node->tagName, ['br','p','li','td','th','div'], true)) $parts[$target] .= ' ';
    }

    private static function context(DOMElement $link): string
    {
        // Bound work per occurrence even in a long list of links under one parent.
        $before = $link->previousSibling instanceof DOMText ? mb_substr($link->previousSibling->nodeValue, -40) : '';
        $after = $link->nextSibling instanceof DOMText ? mb_substr($link->nextSibling->nodeValue, 0, 40) : '';
        return mb_substr(self::plain($before.$link->textContent.$after), 0, 160);
    }

    private static function plain(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    private static function flush(ConnectionInterface $db, string $table, array &$rows): void
    {
        if ($rows) $db->table($table)->insert($rows);
        $rows = [];
    }
}

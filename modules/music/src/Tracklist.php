<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use DOMDocument;
use DOMElement;
use DOMText;
use Flarum\Foundation\ValidationException;

final class Tracklist
{
    public static function ids(string $xml, int $minimum = 2, int $limit = Playlist::TRACK_LIMIT): array
    {
        $document = self::document($xml);
        $markers = self::markers($document);
        if (count($markers) !== 1) {
            self::invalid('请在正文单独一行写一次 {{music.tracklist}}。');
        }
        $marker = $markers[0];
        if ($marker->hasAttribute('options') && !$marker->hasAttribute('queue') && !$marker->hasAttribute('play')) {
            self::invalid('曲目列表的播放参数无效。可用编辑器补全 queue 和 play。');
        }
        $list = self::nextList($marker);
        if ($list === null) {
            self::invalid('请在 {{music.tracklist}} 下方用「1. 」开始有序列表。');
        }

        $ids = [];
        foreach ($list->childNodes as $item) {
            if (self::whitespace($item)) {
                continue;
            }
            $number = count($ids) + 1;
            if ($number > $limit) {
                self::invalid("歌单最多收录 {$limit} 首曲目。");
            }
            $reference = $item instanceof DOMElement && $item->tagName === 'LI' ? self::reference($item) : null;
            if ($reference === null) {
                self::invalid("曲目列表第 {$number} 项必须只包含一个单曲引用。可用编辑器的「添加曲目」插入。");
            }
            $id = $reference->getAttribute('target');
            if (isset($ids[$id])) {
                self::invalid("曲目列表第 {$number} 项重复了。");
            }
            $ids[$id] = true;
        }
        if (count($ids) < $minimum) {
            self::invalid('歌单至少需要两首曲目。');
        }

        return array_keys($ids);
    }

    // List members use the discussion index for playback. Only references outside it are standalone.
    public static function withoutList(string $xml): string
    {
        if (!str_contains($xml, '<EXTMUSICTRACKLIST')) {
            return $xml;
        }
        $document = self::document($xml);
        $markers = self::markers($document);
        $list = count($markers) === 1 ? self::nextList($markers[0]) : null;
        if ($list === null) {
            return $xml;
        }
        $list->parentNode->removeChild($list);

        return $document->saveXML($document->documentElement);
    }

    /** Replace only the playlist declaration; keep all prose, inline references and examples. */
    public static function forPrint(string $xml, array $labels): string
    {
        $document = self::document($xml);
        $markers = self::markers($document);
        $list = count($markers) === 1 ? self::nextList($markers[0]) : null;
        if ($list === null) {
            return $xml;
        }

        $printed = $list->cloneNode(false);
        foreach ($labels as $label) {
            $item = $document->createElement('LI');
            $item->appendChild($document->createTextNode($label));
            $printed->appendChild($item);
        }
        $list->parentNode->replaceChild($printed, $list);
        $markers[0]->parentNode->removeChild($markers[0]);

        return $document->saveXML($document->documentElement);
    }

    private static function document(string $xml): DOMDocument
    {
        // Input is s9e XML from the native Post formatter. Plain text posts can start with <t>.
        $document = new DOMDocument();
        $document->loadXML($xml, LIBXML_NONET);

        return $document;
    }

    private static function markers(DOMDocument $document): array
    {
        $markers = [];
        foreach ($document->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement && $node->tagName === 'EXTMUSICTRACKLIST') {
                $markers[] = $node;
            }
        }

        return $markers;
    }

    private static function nextList(DOMElement $marker): ?DOMElement
    {
        $node = $marker->nextSibling;
        while (self::whitespace($node)) {
            $node = $node->nextSibling;
        }

        return $node instanceof DOMElement && $node->tagName === 'LIST' && $node->getAttribute('type') === 'decimal'
            ? $node : null;
    }

    private static function reference(DOMElement $item): ?DOMElement
    {
        $reference = null;
        foreach ($item->childNodes as $node) {
            if (self::whitespace($node) || ($node instanceof DOMElement && $node->tagName === 's')) {
                continue;
            }
            if ($node instanceof DOMElement && $node->tagName === 'p') {
                $node = self::reference($node);
            }
            if ($reference !== null || !($node instanceof DOMElement) || $node->tagName !== 'EXTMUSIC'
                || $node->getAttribute('kind') !== 'track' || trim($node->getAttribute('label')) === ''
                || $node->hasAttribute('options')) {
                return null;
            }
            $reference = $node;
        }

        return $reference;
    }

    private static function whitespace(?\DOMNode $node): bool
    {
        return $node instanceof DOMText && trim($node->data) === '';
    }

    private static function invalid(string $message): never
    {
        throw new ValidationException(['content' => $message]);
    }
}

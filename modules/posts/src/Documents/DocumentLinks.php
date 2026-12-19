<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use DOMDocument;
use DOMXPath;
use Local\Ext\Common\Input;

final class DocumentLinks
{
    public const ANCHOR = '[a-zA-Z][a-zA-Z0-9_-]{0,79}';

    /** Parse the Markdown body only. The document type owns its front matter. */
    public static function headings(string $source): array
    {
        $items = $seen = [];
        $fence = null;
        $block = null;
        $opening = str_contains($source, ':::') ? '~'.DocumentBlocks::opening().'~Du' : null;
        foreach (preg_split('~\r\n?|\n~', $source) as $line) {
            if ($fence !== null) {
                if (preg_match('~^ {0,3}'.preg_quote($fence, '~').preg_quote($fence[0], '~').'*[ \\t]*$~D', $line)) {
                    $fence = null;
                }
                continue;
            }
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $marker)) {
                $fence = $marker[1];
                continue;
            }
            if ($opening && preg_match($opening, $line, $m)) {
                $block = $m;
                continue;
            }
            if ($block && preg_match('~^ {0,3}:::[ \t]*$~D', $line)) {
                $anchor = $block['anchor'] ?? '';
                if ($anchor !== '') {
                    if (isset($seen[$anchor])) Input::bad('content', 'duplicate_heading_anchor');
                    $seen[$anchor] = true;
                    $items[] = ['level' => 0, 'block' => $block['kind'], 'anchor' => $anchor,
                        'title' => trim($block['title'] ?? '') ?: DocumentBlocks::labels()[$block['kind']]];
                }
                $block = null;
                continue;
            }
            if (!preg_match('~^ {0,3}(#{1,6})[ \\t]+(.+?)[ \\t]+\\{#('.self::ANCHOR.')\\}[ \\t]*#*[ \\t]*$~D', $line, $m)) {
                continue;
            }
            if (isset($seen[$m[3]])) {
                Input::bad('content', 'duplicate_heading_anchor');
            }
            $seen[$m[3]] = true;
            $items[] = ['level' => strlen($m[1]), 'title' => trim($m[2]), 'anchor' => $m[3]];
        }

        return $items;
    }

    /** Extract only parsed citations. Code samples, external URLs and links to replies are not document edges. */
    public static function references(string $xml, string $forumUrl = ''): array
    {
        $empty = ['targets' => [], 'codes' => []];
        if (!str_contains($xml, '<EXTWIKI') && !str_contains($xml, '<URL')) return $empty;
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype !== null) return $empty;
        $targets = $codes = [];
        $path = '(//EXTWIKILINK[not(string(@variant))] | /r/EXTWIKICARD | //URL | //EXTWIKIREF)[not(ancestor::CODE or ancestor::CODEBLOCK)]';
        foreach ((new DOMXPath($doc))->query($path) as $link) {
            if ($link->tagName === 'EXTWIKIREF') {
                $code = $link->getAttribute('code');
                if (preg_match('/^[A-Z2-9]{6}$/D', $code)) $codes[$code] = $code;
                continue;
            }
            if ($link->tagName === 'URL') {
                $target = self::url($link->getAttribute('url') ?: $link->textContent, $forumUrl);
                if ($target === null) {
                    continue;
                }
                [$id, $anchor] = $target;
            } else {
                $id = (int) $link->getAttribute('entry');
                $anchor = $link->getAttribute('anchor');
            }
            if ($id > 0 && $id <= 4294967295 && ($anchor === '' || preg_match('~^'.self::ANCHOR.'$~D', $anchor))) {
                $targets[$id.'#'.$anchor] = ['id' => $id, 'anchor' => $anchor];
            }
        }

        return ['targets' => array_values($targets), 'codes' => array_values($codes)];
    }

    public static function url(string $url, string $forumUrl): ?array
    {
        $parts = parse_url(trim($url));
        $site = parse_url($forumUrl);
        if (!$parts || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])) {
            return null;
        }
        if (isset($parts['host']) || isset($parts['scheme'])) {
            if (empty($site['host']) || strtolower($parts['host'] ?? '') !== strtolower($site['host'])
                || strtolower($parts['scheme'] ?? '') !== strtolower($site['scheme'] ?? '')
                || ($parts['port'] ?? null) !== ($site['port'] ?? null)) {
                return null;
            }
        }
        $base = rtrim($site['path'] ?? '', '/');
        $path = $parts['path'] ?? '';
        if (!preg_match('~^'.preg_quote($base, '~').'/d/([1-9][0-9]{0,9})(?:-[^/]+)?(?:/1)?/?$~D', $path, $m)) {
            return null;
        }

        return [(int) $m[1], rawurldecode($parts['fragment'] ?? '')];
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Formatter\Formatter;
use Flarum\Post\CommentPost;
use Local\Ext\Posts\Documents\DocumentLinks;
use Local\Ext\Wiki\BylineFields;
use Local\Ext\Wiki\Bylines;
use Local\Ext\Wiki\Markup;
use Local\Ext\Wiki\Metadata;

/** Extract the print input of a single post. Layout, numbering and page order belong to the edition. */
final readonly class PostSource
{
    public function __construct(private Formatter $formatter, private PrintComponents $components) {}

    public function capture(
        CommentPost $post,
        array $refs,
        array $stable,
        array $names,
        array &$requests,
        ?string $printContent = null,
        ?array $wikiType = null,
        array $credits = [],
        array $bibliography = [],
        bool $collaborative = false,
    ): array {
        $fields = $assets = $links = [];
        foreach ($bibliography['fieldCitations'] ?? [] as $field) {
            $fields[$field['key']][$field['label']] = true;
        }
        $cited = $fields;
        $xml = new \DOMDocument();
        if ($xml->loadXML($post->parsed_content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && !$xml->doctype) {
            $xpath = new \DOMXPath($xml);
            if ($wikiType !== null) {
                foreach ($xpath->query(Markup::COMPONENTS) as $attr) {
                    $this->components->collect($requests, $post->discussion, $wikiType, $attr->value);
                }
            }
            foreach ($xpath->query('//EXTDOCREF[not(ancestor::CODE or ancestor::CODEBLOCK)]/@anchor') as $anchor) {
                $refs[] = ['id' => (int) $post->discussion_id, 'anchor' => $anchor->value, 'local' => true];
            }
            // Track only the borrowed text that is actually inserted into an article or reply.
            $borrowed = '(//EXTWIKILINK[not(string(@variant)) and not(string(@label))] | /r/EXTWIKICARD)'
                .'[not(ancestor::CODE or ancestor::CODEBLOCK)]';
            foreach ($xpath->query($borrowed) as $link) {
                $id = (int) $link->getAttribute('entry');
                if ($link->getAttribute('label') === '') $links[$id]['title'] = true;
                if ($link->tagName === 'EXTWIKICARD') $links[$id]['summary'] = true;
            }
            foreach ($xpath->query('//EXTCITE[not(ancestor::CODE or ancestor::CODEBLOCK)]/@keys') as $keys) {
                foreach (explode(',', $keys->value) as $key) $cited[trim($key)] = true;
            }
            foreach ($xpath->query('//IMG[@extattachment]/@extattachment') as $attr) {
                $assets[$attr->value] = true;
            }
        }

        $html = $this->formatter->render($printContent ?? $post->parsed_content, $post);
        $authors = [];
        if ($credits) {
            $html = Bylines::decorate($html, $credits);
            foreach ($credits as $credit) {
                foreach ($credit['users'] as $i => $user) $authors[$user] = $credit['names'][$i];
                if (!$credit['users'] && $credit['names']) $authors['anonymous'] = $credit['names'][0];
            }
        }
        $missing = false;
        $author = $collaborative ? null : $post->user_id;
        $source = [
            'post' => (int) $post->id,
            'author' => $names[$author] ?? '',
            'html' => StableReferences::freeze($html, $stable, $missing),
            'bylines' => BylineFields::expose($credits),
            'headings' => DocumentLinks::headings(Metadata::body($post->content, $wikiType !== null)),
            'assetIds' => array_keys($assets),
            'refs' => $refs,
        ];
        if ($links) $source['borrowed'] = $links;
        if ($authors) $source['bylineAuthors'] = array_values($authors);
        unset($authors['anonymous']);
        if (isset($names[$author])) $authors[$author] = $names[$author];
        $source['authorIds'] = array_keys($authors);
        if ($cited) {
            $source['bibliography'] = array_intersect_key(array_column($bibliography['bibliography'] ?? [], null, 'key'), $cited);
            $source['fieldCitations'] = array_map('array_keys', $fields);
        }
        if ($missing) $source['missingReference'] = true;
        return $source;
    }
}

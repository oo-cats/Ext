<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Local\Ext\Common\ApiError;
use Local\Ext\Posts\Documents\DocumentBlocks;
use Local\Ext\Posts\Documents\DocumentLinks;

/** Converts the stored formatter output to a closed set of print elements. */
final class PrintDocument
{
    private const PARAGRAPH = '/^p-[a-f0-9]{16}$/D';
    private array $backlinks = [];
    private array $anchors = [];
    private array $outline = [];
    private array $blockNumbers = [];
    private array $articleLevels = [];
    private array $citations = [];
    private array $fieldCitations = [];
    private readonly array $blockTypes;
    private int $discussionId;
    private int $linkOrdinal;
    private string $prefix;
    private array $bibliography;
    private ?int $replyNumber;

    public function __construct(
        private readonly array $plan,
        private readonly array $files,
        private readonly bool $webAnchors = true,
    ) {
        $this->blockTypes = $plan['blockTypes'] ?? DocumentBlocks::definitions();
        $counts = [];
        foreach ($plan['chapters'] as $chapter) {
            $prefix = ($chapter['number'] ?? '') === '' ? '' : $chapter['number'].'.';
            $level = ($chapter['depth'] ?? 0) + (trim($chapter['title']) === '' ? 1 : 2);
            foreach ($chapter['ids'] as $id) {
                $this->articleLevels[$id] = min(6, max(1, $level));
                if (empty($plan['numberBlocks'])) continue;
                foreach ($plan['pages'][$id]['headings'] as $heading) {
                    $family = $this->blockTypes[$heading['block'] ?? ''][1] ?? null;
                    if ($family === null) continue;
                    $counts[$prefix][$family] = ($counts[$prefix][$family] ?? 0) + 1;
                    $this->blockNumbers[$id][$heading['anchor']] = $prefix.$counts[$prefix][$family];
                }
            }
        }
        foreach ($plan['pages'] as $id => $page) {
            foreach ([$page, ...($page['replies'] ?? [])] as $source) {
                foreach ($source['refs'] as $ref) {
                    if ((int) $ref['id'] !== (int) $id && isset($plan['pages'][$ref['id']])) $this->backlinks[$ref['id']][$id] = true;
                }
            }
            foreach ($page['headings'] as $heading) {
                $this->anchors['doc-'.$id][$heading['anchor']] = $heading['title'];
            }
            foreach ($page['bylines'] ?? [] as $anchor => $note) {
                if (!preg_match(self::PARAGRAPH, (string) $anchor) || isset($this->anchors['doc-'.$id][$anchor])) {
                    throw new ApiError('export_anchor_mismatch', 409, meta: ['discussionId' => $id]);
                }
                $this->anchors['doc-'.$id][$anchor] = true;
            }
        }
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function html(?string $edition = null): string
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"></head><body>';
        $excerpt = $this->plan['excerpt'] ?? null;
        $depth = null;
        foreach ($this->plan['chapters'] as $chapter) {
            if ($excerpt) {
                if ($chapter['id'] === $excerpt['chapter']) $depth = $chapter['depth'];
                elseif ($depth !== null && $chapter['depth'] <= $depth) break;
                if ($depth === null) continue;
            }
            if (trim($chapter['title']) !== '') {
                $level = min(6, max(1, 1 + ($chapter['depth'] ?? 0)));
                $html .= '<h'.$level.'>'.self::e($chapter['title']).'</h'.$level.'>';
            }
            foreach ($chapter['ids'] as $id) {
                $id = (int) $id;
                $page = $this->plan['pages'][$id];
                $level = $this->articleLevels[$id];
                $article = '<h'.$level.' id="doc-'.$id.'">'.self::e($page['title']).'</h'.$level.'>'.$this->pageHtml($id);
                if ($edition !== null) {
                    $address = $this->plan['forum'].'/wiki/editions/'.$edition.'/'.$id;
                    $article .= '<p><a href="'.self::e($address).'">在网页阅读本篇 · 第'.$this->plan['number'].'版</a>　'.$this->forumLink().'</p>';
                }
                if (($this->plan['template']['key'] ?? '') === 'byline' && array_any($page['bylines'] ?? [],
                    static fn (array $note): bool => !empty($note['names']) || trim($note['source'] ?? '') !== '')) {
                    $article = '<div id="signed-'.$id.'">'.$article.'</div>';
                }
                $html .= $article;
            }
        }
        return $html.'</body></html>';
    }

    /** Article credits are separate from paragraph signatures and editorial recommendations. */
    public function articleAuthors(): array
    {
        $authors = [];
        foreach ($this->plan['pages'] as $id => $page) {
            if (isset($this->plan['excerpt']) && !isset($this->plan['excerpt']['entries'][$id])) continue;
            if (!empty($page['bylineAuthors'])) {
                $authors['doc-'.$id] = trim(preg_replace('/\s+/u', ' ', implode('、', $page['bylineAuthors'])));
            }
        }
        return $authors;
    }

    /** Public attribution data only. The template reads JSON, never user-supplied Typst. */
    public function bylines(): array
    {
        $notes = [];
        foreach ($this->plan['chapters'] as $chapter) {
            foreach ($chapter['ids'] as $id) {
                if (isset($this->plan['excerpt']) && !isset($this->plan['excerpt']['entries'][$id])) continue;
                foreach ($this->plan['pages'][$id]['bylines'] ?? [] as $anchor => $note) {
                    $name = trim(preg_replace('/\s+/u', ' ', implode('、', $note['names'] ?? [])));
                    $source = trim($note['source'] ?? '');
                    if ($name === '' && $source === '') continue;
                    $notes['doc-'.$id.'-s-'.$anchor] = [
                        'number' => count($notes) + 1, 'name' => $name, 'source' => $source,
                    ];
                }
            }
        }
        return $notes;
    }

    private static function credits(array $page): string
    {
        $html = '';
        $source = [];
        if (($page['author'] ?? '') !== '') $source[] = '作者　'.self::e($page['author']);
        $original = $page['originalTitle'] ?? '';
        if ($original !== '' && $original !== $page['title']) $source[] = '原题《'.self::e($original).'》';
        if ($source) $html .= '<p class="ExtRead-credit">'.implode('　·　', $source).'</p>';
        $note = trim($page['recommendation'] ?? '');
        if ($note !== '') {
            $editor = ($page['editor'] ?? '') !== '' ? '　'.self::e($page['editor']) : '';
            $html .= '<blockquote class="ExtRead-note"><p><strong>编辑推荐</strong>'.$editor.'</p><p>'
                .nl2br(self::e($note), false).'</p></blockquote>';
        }
        return $html;
    }

    public function pageHtml(int $discussionId): string
    {
        $this->discussionId = $discussionId;
        $this->linkOrdinal = 0;
        $page = $this->plan['pages'][$discussionId] ?? throw new ApiError('export_unavailable', 404);
        $replies = $page['replies'] ?? [];
        $html = self::credits($page);
        if (!$replies) return $html.$this->sourceHtml($page);

        $target = 'doc-'.$discussionId.'-replies';
        $html .= '<p class="ExtEdition-generated"><a href="#'.$target.'">精选回复 · '.count($replies).'</a></p>';
        $html .= $this->sourceHtml($page);
        $html .= '<div class="ExtRead-replyTitle" id="'.$target.'"><p><strong>精选回复 · '.count($replies).'</strong></p></div>';
        $numbers = array_column($replies, 'number', 'post');
        foreach ($replies as $reply) {
            $prefix = 'doc-'.$discussionId.'-reply-'.$reply['post'];
            $parent = $reply['parent'] ?? null;
            $number = (int) $reply['number'];
            $author = self::e($reply['author'] ?: '匿名');
            $address = self::e($this->plan['forum'].'/d/'.$discussionId.'/'.$number);
            $html .= '<div class="ExtRead-reply" data-author="'.$author.'" data-number="'.$number.'">';
            $html .= '<div id="'.$prefix.'" class="ExtRead-replyCredit"><p><strong>'.$author.'</strong> · '
                .self::e($reply['date']).' · <a href="'.$address.'">第 '.$number.' 楼</a>';
            if (isset($numbers[$parent])) {
                $html .= ' · <a href="#doc-'.$discussionId.'-reply-'.$parent.'">回应第 '.$numbers[$parent].' 楼</a>';
            }
            $html .= '</p></div>'.$this->sourceHtml($reply, $prefix).'</div>';
        }
        $this->replyNumber = null;
        return $html;
    }

    /** Citations, local links and fallback paragraph numbers belong to the individual post. */
    private function sourceHtml(array $page, ?string $replyPrefix = null): string
    {
        $id = $this->discussionId;
        $this->prefix = $replyPrefix ?? 'doc-'.$id;
        $this->replyNumber = $replyPrefix === null ? null : (int) $page['number'];
        $this->bibliography = $page['bibliography'] ?? [];
        if ($replyPrefix !== null) {
            $this->anchors[$replyPrefix] = array_column($page['headings'], 'title', 'anchor');
        }
        $dom = new DOMDocument();
        $dom->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$page['html'].'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->outline = $this->citations = [];
        $this->fieldCitations = $page['fieldCitations'] ?? [];
        $headingNodes = (new \DOMXPath($dom))->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]');
        $stack = $counts = $named = [];
        foreach ($page['headings'] as $explicit) {
            if ($explicit['level'] > 0) $named[$explicit['anchor']] = $explicit['level'];
        }
        $highest = 6;
        foreach ($headingNodes as $heading) $highest = min($highest, (int) $heading->tagName[1]);
        $numbered = false;
        foreach ($headingNodes as $index => $heading) {
            $level = (int) substr($heading->tagName, 1);
            if (!$numbered && $level === $highest) {
                // Introductory subheadings before the first top-level section carry no number.
                $counts = [];
                $numbered = true;
            }
            while ($stack && end($stack) >= $level) array_pop($stack);
            $stack[] = $level;
            $depth = count($stack);
            $counts = array_slice($counts, 0, $depth);
            $counts[$depth - 1] = ($counts[$depth - 1] ?? 0) + 1;
            $title = trim($heading->textContent);
            // Do not copy the literal cite marker into a generated table of contents.
            if (str_contains($title, '[[cite:')) {
                $copy = $heading->cloneNode(true);
                foreach ((new \DOMXPath($dom))->query('.//span[@class="ExtCite"]', $copy) as $citation) {
                    $citation->parentNode->removeChild($citation);
                    $heading->setAttribute('data-print-citations', '1');
                }
                $title = trim($copy->textContent);
            }
            $anchor = $heading->getAttribute('data-ext-anchor') ?: $heading->getAttribute('id');
            if (preg_match('/\s*\{#([\w-]+)\}\s*$/u', $title, $m)) {
                $anchor = $m[1];
                $title = trim(substr($title, 0, -strlen($m[0])));
            }
            // An earlier heading with the same text must never steal a later heading's target.
            if (($named[$anchor] ?? null) !== $level) $anchor = null;
            else unset($named[$anchor]);
            $destination = $this->prefix.($anchor !== null ? '-s-'.$anchor : '-h-'.($index + 1));
            $heading->setAttribute('data-print-index', (string) $index);
            $this->outline[] = ['title' => $title, 'dest' => $destination, 'depth' => $depth, 'number' => $numbered ? implode('.', $counts) : ''];
        }
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) throw new ApiError('export_anchor_mismatch', 409, meta: ['discussionId' => $id]);
        $expected = $page['bylines'] ?? [];
        $this->markBlocks($body);
        $html = '';
        $ordinal = 0;
        $placement = null;
        foreach ($body->childNodes as $node) {
            // A placeholder before the prose must not change the order of first citation.
            if ($node instanceof DOMElement && $node->getAttribute('class') === 'ExtBibliography') {
                $placement ??= strlen($html);
                continue;
            }
            $anchor = $node instanceof DOMElement ? $node->getAttribute('id') : '';
            $block = $this->node($node);
            if (preg_match(self::PARAGRAPH, $anchor)) {
                if (!isset($expected[$anchor]) || trim($block) === '') {
                    throw new ApiError('export_anchor_mismatch', 409, meta: ['discussionId' => $id]);
                }
                unset($expected[$anchor]);
                // Pandoc emits a labelled, breakable Typst block for this div.
                $block = '<div id="'.$this->prefix.'-s-'.$anchor.'">'.$block.'</div>';
            } elseif ($this->webAnchors && trim($block) !== '' && !($node instanceof DOMElement && (
                $node->hasAttribute('data-print-index') || $node->hasAttribute('data-print-label') || $node->hasAttribute('data-print-end')
            ))) {
                $block = '<div id="'.$this->prefix.'-b-'.(++$ordinal).'">'.$block.'</div>';
            }
            $html .= $block;
        }
        if ($expected) throw new ApiError('export_anchor_mismatch', 409, meta: ['discussionId' => $id]);
        $notes = $this->fieldNotes();
        $notes .= $this->bibliography();
        return $placement === null ? $html.$notes : substr_replace($html, $notes, $placement, 0);
    }

    private function cite(string $keys, string $locator = '', string $context = ''): string
    {
        $prefix = $this->prefix;
        $links = [];
        foreach (array_unique(array_map('trim', explode(',', $keys))) as $key) {
            if (!isset($this->bibliography[$key])) {
                $links[] = '出处待补 · '.self::e($key);
                continue;
            }
            $this->citations[$key] ??= ['number' => count($this->citations) + 1, 'uses' => []];
            $number = $this->citations[$key]['number'];
            $ordinal = count($this->citations[$key]['uses']) + 1;
            $target = $prefix.'-cite-'.$number.'-'.$ordinal;
            $this->citations[$key]['uses'][$target] = $context ?: ($locator ?: '正文 '.$ordinal);
            $links[] = '<span id="'.$target.'"><a href="#'.$prefix.'-bib-'.$number.'">'.$number.'</a></span>';
        }
        $suffix = $locator === '' ? '' : '，'.self::e($locator);
        return '<span class="ExtEdition-generated">['.implode(', ', $links).$suffix.']</span>';
    }

    /** Emit once at the first infobox, or before the bibliography when there is no card. */
    private function fieldNotes(): string
    {
        $notes = [];
        foreach ($this->fieldCitations as $key => $labels) {
            $text = implode('、', $labels);
            $notes[] = self::e($text).' '.$this->cite($key, context: $text);
        }
        $this->fieldCitations = [];
        return $notes ? '<p>资料来源 · '.implode('　', $notes).'</p>' : '';
    }

    private function bibliography(): string
    {
        if (!$this->citations) return '';
        $html = '<div class="ExtEdition-generated"><p><strong>参考文献</strong></p>';
        foreach ($this->citations as $key => ['number' => $number, 'uses' => $uses]) {
            $item = $this->bibliography[$key];
            $title = self::e($item['title']);
            $url = $this->url($item['url'] ?? '');
            if ($url) $title = '<a href="'.self::e($url).'">'.$title.'</a>';
            $parts = [];
            if (isset($item['author'])) $parts[] = self::e($item['author']);
            $parts[] = $title;
            if (isset($item['publication'])) $parts[] = self::e($item['publication']);
            if (isset($item['date'])) $parts[] = self::e($item['date']);
            if (isset($item['accessed'])) $parts[] = '访问于 '.self::e($item['accessed']);
            $html .= '<div id="'.$this->prefix.'-bib-'.$number.'"><p>['.$number.'] '.implode(' · ', $parts);
            foreach ($uses as $target => $label) $html .= '　<a href="#'.$target.'">↩ '.self::e($label).'</a>';
            $html .= '</p></div>';
        }
        return $html.'</div>';
    }

    /** Pair only direct siblings. A stray delimiter stays readable and cannot hide following content. */
    private function markBlocks(DOMElement $body): void
    {
        $start = null;
        foreach ($body->childNodes as $node) {
            if (!$node instanceof DOMElement) continue;
            if ($node->getAttribute('class') === 'ExtDoc-start') {
                $start = $node;
                continue;
            }
            if (!$start || $node->getAttribute('class') !== 'ExtDoc-end') continue;
            $key = $start->getAttribute('data-kind');
            $anchor = $start->getAttribute('data-anchor');
            $name = $this->blockTypes[$key][0] ?? $key;
            $title = trim($start->getAttribute('data-title'));
            if ($this->replyNumber === null && isset($this->blockNumbers[$this->discussionId][$anchor])) {
                $name .= ' '.$this->blockNumbers[$this->discussionId][$anchor];
                $this->anchors[$this->prefix][$anchor] = $name;
            }
            $start->setAttribute('data-print-label', $title === '' ? $name : $name.'　'.$title);
            $node->setAttribute('data-print-end', '1');
            $start = null;
        }
    }

    private function children(?DOMNode $node): string
    {
        $html = '';
        foreach ($node?->childNodes ?? [] as $child) $html .= $this->node($child);
        return $html;
    }

    private function local(string $anchor, string $label): string
    {
        if ($this->replyNumber === null) return $this->internal($this->discussionId, $anchor, $label);
        if (!isset($this->anchors[$this->prefix][$anchor])) return $label.'<small>〔本版未找到此处〕</small>';
        return '<a href="#'.$this->prefix.'-s-'.self::e($anchor).'">'.$label.'</a>';
    }

    private function internal(int $id, string $anchor, string $label): string
    {
        if (!isset($this->plan['titles'][$id]) && !isset($this->plan['pages'][$id])) return '条目不可用';
        if (isset($this->plan['pages'][$id])) {
            if ($anchor !== '' && !isset($this->anchors['doc-'.$id][$anchor])) {
                return $label.'<small>〔本版未找到此处〕</small>';
            }
            $href = '#doc-'.$id.($anchor !== '' ? '-s-'.$anchor : '');
            $excerpt = $this->plan['excerpt'] ?? null;
            if ($excerpt && !isset($excerpt['entries'][$id])) {
                $href = $this->plan['forum'].'/wiki/editions/'.$excerpt['edition'].'/'.$id.$href;
            }
        } else {
            $href = $this->plan['forum'].'/d/'.$id.($anchor !== '' ? '#'.rawurlencode($anchor) : '');
        }
        $occurrence = $this->webAnchors && $href[0] === '#' ? ' id="doc-'.$this->discussionId.'-r-'.(++$this->linkOrdinal).'"' : '';
        return '<a'.$occurrence.' href="'.self::e($href).'">'.$label.'</a>';
    }

    private function forumLink(): string
    {
        return '<a href="'.self::e($this->forumAddress()).'">在论坛查看</a>';
    }

    private function forumAddress(): string
    {
        return $this->plan['forum'].'/d/'.$this->discussionId.($this->replyNumber !== null ? '/'.$this->replyNumber : '');
    }

    private function url(string $href): ?string
    {
        if ($href === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $href)) return null;
        if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
            $parts = parse_url($this->plan['forum']);
            return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').$href;
        }
        return preg_match('#^https?://#i', $href) && filter_var($href, FILTER_VALIDATE_URL) ? $href : null;
    }

    private function namedLinks(array $ids, bool $generated = false): string
    {
        $lines = '';
        foreach (array_unique($ids) as $target) {
            $title = $this->plan['pages'][$target]['title'] ?? $this->plan['titles'][$target] ?? null;
            if ($title !== null) $lines .= '<li>'.$this->internal((int) $target, '', self::e($title)).'</li>';
        }
        return $lines === '' ? '' : ($generated ? '<ul class="ExtEdition-generated">' : '<ul>').$lines.'</ul>';
    }

    private function picture(string $src, string $alt, string $width = ''): string
    {
        $id = basename((string) parse_url($src, PHP_URL_PATH));
        if (isset($this->files[$id]) && preg_match('~/ext/attachments/images/[a-f0-9]{32}$~D', (string) parse_url($src, PHP_URL_PATH))) {
            $size = preg_match('/^(?:[1-9][0-9]?|100)%$/D', $width) ? ' width="'.$width.'"'
                : (preg_match('/^([1-9][0-9]{0,3})(?:px)?$/D', $width, $m) ? ' width="'.min(560, (int) $m[1]).'"' : '');
            return '<img src="'.self::e($this->files[$id]).'" alt="'.self::e($alt).'"'.$size.'>';
        }
        if (preg_match('~/ext/attachments/images/[a-f0-9]{32}$~D', (string) parse_url($src, PHP_URL_PATH))) return self::e($alt !== '' ? '〔'.$alt.'〕' : '〔图片未收录〕');
        $url = $this->url($src);
        return $url ? '<a href="'.self::e($url).'">'.self::e($alt ?: '图片原链接').'</a>' : self::e($alt);
    }

    private function component(string $marker): string
    {
        [$key] = explode('|', $marker);
        $page = $this->plan['pages'][$this->discussionId];
        if (isset($page['components'][$marker])) {
            $html = '';
            foreach ($page['components'][$marker] as $block) {
                if (isset($block['text'])) $html .= '<p>'.self::e($block['text']).'</p>';
                elseif (isset($block['discussion'])) $html .= $this->internal((int) $block['discussion'], '', self::e($block['label'] ?? '条目'));
                elseif (isset($block['image'])) $html .= $this->picture('/ext/attachments/images/'.$block['image'], $block['alt'] ?? '图片');
                elseif (isset($block['rows'])) {
                    $html .= '<table>';
                    foreach ($block['rows'] as $i => $row) {
                        $tag = $i === 0 ? 'th' : 'td';
                        $html .= '<tr>';
                        foreach ($row as $cell) $html .= '<'.$tag.'>'.self::e($cell).'</'.$tag.'>';
                        $html .= '</tr>';
                    }
                    $html .= '</table>';
                }
            }
            return $html;
        }
        if ($key === 'collection') return '';
        $info = $page['info'];
        if ($key === 'backlinks') return $this->namedLinks(array_keys($this->backlinks[$this->discussionId] ?? []), true);
        if ($key === 'related') return $this->namedLinks($page['related']);
        if ($key === 'tags') return '<p>'.self::e(implode(' · ', $info['tags'] ?? [])).'</p>';
        $picture = isset($info['image']['src']) ? $this->picture($info['image']['src'], $page['title'], '35%') : '';
        if ($key === 'cover') return $picture;
        if ($key === 'infobox') {
            $cells = '';
            $facts = $info['facts'] ?? [];
            if ($info['aliases'] ?? []) array_unshift($facts, ['label' => '别名', 'values' => $info['aliases']]);
            if ($info['category']['name'] ?? null) array_unshift($facts, ['label' => '分类', 'values' => [$info['category']['name']]]);
            foreach ($facts as $fact) {
                $cells .= '<tr><th>'.self::e($fact['label']).'</th><td>'.self::e(implode('、', $fact['values'])).'</td></tr>';
            }
            return (str_contains($marker, '|image=off') ? '' : $picture)
                .($cells ? '<table><tbody>'.$cells.'</tbody></table>' : '').'<p>'.self::e($info['summary'] ?? '').'</p>';
        }
        return '<p>'.$this->forumLink().'</p>';
    }

    private function node(DOMNode $node): string
    {
        if ($node instanceof DOMText) return self::e($node->nodeValue);
        if (!$node instanceof DOMElement) return '';
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'svg', 'math', 'input', 'button', 'form'], true)) return '';
        $classes = preg_split('/\s+/', $node->getAttribute('class'));
        if (in_array('ExtDoc-start', $classes, true) && $node->hasAttribute('data-print-label')) {
            $anchor = $node->getAttribute('data-anchor');
            $id = isset($this->anchors[$this->prefix][$anchor]) ? ' id="'.$this->prefix.'-s-'.self::e($anchor).'"' : '';
            return '<div class="ExtDoc-block" data-kind="'.self::e($node->getAttribute('data-kind')).'"'.$id.'>'
                .'<p class="ExtDoc-label"><strong>'.self::e($node->getAttribute('data-print-label')).'</strong></p>';
        }
        if (in_array('ExtDoc-end', $classes, true) && $node->hasAttribute('data-print-end')) return '</div>';
        if (in_array('ExtDoc-reference', $classes, true)) {
            $anchor = $node->getAttribute('data-anchor');
            $label = trim($node->getAttribute('data-label'));
            $automatic = $this->anchors[$this->prefix][$anchor] ?? null;
            if ($label === '') $label = is_string($automatic) ? $automatic : '#'.$anchor;
            return $this->local($anchor, self::e($label));
        }
        if (in_array('ExtCite', $classes, true)) {
            return $this->cite($node->getAttribute('data-keys'), $node->getAttribute('data-locator'));
        }
        if (in_array('ExtWiki-component', $classes, true)) {
            if ($this->replyNumber !== null) return $this->forumLink();
            $marker = $node->getAttribute('data-component');
            return $this->component($marker).(explode('|', $marker, 2)[0] === 'infobox' ? $this->fieldNotes() : '');
        }
        if (in_array('ExtWiki-reference', $classes, true) || in_array('ExtWiki-reference-card', $classes, true)) {
            $id = (int) $node->getAttribute('data-entry');
            $label = self::e($node->textContent !== '' ? $node->textContent
                : ($this->plan['pages'][$id]['title'] ?? $this->plan['titles'][$id] ?? '条目不可用'));
            $link = $this->internal($id, $node->getAttribute('data-anchor'), $label);
            if (!in_array('ExtWiki-reference-card', $classes, true)) return $link;
            $summary = $this->plan['pages'][$id]['info']['summary'] ?? '';
            return '<blockquote><p><strong>'.$link.'</strong></p>'.($summary ? '<p>'.self::e($summary).'</p>' : '').'</blockquote>';
        }
        if (in_array('ExtMusic-ref', $classes, true)) {
            $label = (new \DOMXPath($node->ownerDocument))->query('.//*[contains(@class,"ExtMusic-ref-title")]', $node)->item(0)?->textContent;
            return '<a href="'.self::e($this->forumAddress()).'">'.self::e($label ?? '在论坛播放').'</a>';
        }
        if (in_array('ExtPosts-toc', $classes, true)) {
            $numbered = !in_array('ExtPosts-toc--unnumbered', $classes, true);
            $lines = array_map(static fn ($h) => '<p class="ExtEdition-generated">'.str_repeat('　', $h['depth'] - 1).'<a href="#'.self::e($h['dest']).'">'
                .($numbered && $h['number'] !== '' ? $h['number'].'　' : '').self::e($h['title']).'</a></p>', $this->outline);
            return implode('', $lines);
        }
        if (preg_match('/^h[1-6]$/D', $tag) && $node->hasAttribute('data-print-index')) {
            $h = $this->outline[(int) $node->getAttribute('data-print-index')];
            $n = min(6, $this->articleLevels[$this->discussionId] + $h['depth']);
            $number = !empty($this->plan['numberHeadings']) && $h['number'] !== '' ? $h['number'].'　' : '';
            $title = $node->hasAttribute('data-print-citations')
                ? preg_replace('/\s*\{#[\w-]+\}\s*$/u', '', trim($this->children($node))) : self::e($h['title']);
            if ($this->replyNumber !== null) {
                return '<div class="ExtRead-replyHeading" role="heading" aria-level="'.$n.'" id="'.self::e($h['dest']).'"><p><strong>'
                    .$number.$title.'</strong></p></div>';
            }
            return '<h'.$n.' id="'.self::e($h['dest']).'">'.$number.$title.'</h'.$n.'>';
        }
        if ($tag === 'img') {
            $width = $node->getAttribute('width');
            if (preg_match('/(?:^|;)\s*(?:--ext-post-image-width|width):\s*([0-9]+(?:%|px))/', $node->getAttribute('style'), $m)) $width = $m[1];
            return $this->picture($node->getAttribute('src'), $node->getAttribute('alt'), $width);
        }
        if ($tag === 'a') {
            $raw = $node->getAttribute('href');
            $label = $this->children($node);
            if (str_starts_with($raw, '#')) return $this->local(rawurldecode(substr($raw, 1)), $label);
            $url = $this->url($raw);
            if ($url === null) return $label;
            $target = DocumentLinks::url($url, $this->plan['forum']);
            if ($target !== null) return $this->internal($target[0], $target[1], $label);
            return '<a href="'.self::e($url).'">'.$label.'</a>';
        }
        if (in_array($tag, ['hr', 'br'], true)) return '<'.$tag.'>';
        $children = $this->children($node);
        if ($tag === 'ol' && preg_match('/^[0-9]{1,9}$/D', $node->getAttribute('start'))) {
            return '<ol start="'.$node->getAttribute('start').'">'.$children.'</ol>';
        }
        return in_array($tag, ['p','ul','ol','li','blockquote','pre','code','em','strong','b','i','u','s','del','sub','sup','table','thead','tbody','tr','td','th','figcaption','figure','dl','dt','dd'], true)
            ? '<'.$tag.'>'.$children.'</'.$tag.'>' : $children;
    }
}

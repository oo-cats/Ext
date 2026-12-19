<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Formatter\Formatter;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Source offsets are UTF-16 code units, as in textarea.selectionStart. */
final readonly class Paragraphs
{
    private const LIMIT = 4096;
    private const EMPTY = ['authors' => [], 'anonymous' => false, 'source' => '', 'origins' => []];

    public function __construct(private Formatter $formatter) {}

    private static function units(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** s9e retains delimiters as text nodes, so the top-level XML elements give exact source ranges. */
    public function blocks(string $source, ?User $actor = null, bool $article = false, ?array &$cited = null,
        ?array &$prose = null): array
    {
        $header = !$article && preg_match(Metadata::BLOCK, $source, $match) ? $match[0] : '';
        $offset = self::units($header);
        $body = substr($source, strlen($header));
        $xml = $this->formatter->parse($body, null, $actor);
        $doc = new \DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype
            || $doc->documentElement->textContent !== $body) {
            Input::bad('content', 'wiki_paragraph_source_changed');
        }
        $keys = [];
        $rows = [];
        foreach ($doc->documentElement->childNodes as $node) {
            $raw = $node->textContent;
            $start = $offset;
            $offset += self::units($raw);
            // Keep a per-paragraph index for restricted coauthor invitations. Never trust client-supplied keys.
            $local = [];
            if ($node instanceof \DOMElement) {
                $markers = $node->nodeName === 'EXTCITE' ? [$node] : $node->getElementsByTagName('EXTCITE');
                foreach ($markers as $marker) {
                    foreach (explode(',', $marker->getAttribute('keys')) as $key) $local[$key] = $keys[$key] = true;
                }
            }
            if (!in_array($node->nodeName, ['p', 'LIST', 'QUOTE', 'CODE', 'CODEBLOCK', 'TABLE', 'IMG', 'FIGURE'], true)) continue;
            $rows[] = ['start' => $start, 'end' => $offset, 'hash' => hash('sha256', $raw)]
                + ($local ? ['citedKeys' => array_keys($local)] : []);
        }
        $cited = array_keys($keys);
        if (count($rows) > self::LIMIT) Input::bad('content', 'wiki_too_many_paragraphs');
        [, $rendered] = self::html($this->formatter->render($xml));
        if (count($rendered) !== count($rows)) Input::bad('content', 'wiki_paragraph_layout_changed');
        foreach ($rendered as $i => $node) {
            if ($prose !== null) $prose[$i] = AutoByline::prose($node);
            $rows[$i] += ['kind' => $node->tagName, 'renderHash' => self::fingerprint($node)];
        }
        return $rows;
    }

    public function verify(\Flarum\Post\Post $post, array $paragraphs): void
    {
        [, $nodes] = self::html($this->formatter->render($post->parsed_content, $post));
        if (count($nodes) !== count($paragraphs)) throw new ApiError('wiki_paragraph_layout_changed', 409);
        foreach ($paragraphs as $i => $row) {
            if (!hash_equals($row['renderHash'], self::fingerprint($nodes[$i]))) {
                throw new ApiError('wiki_paragraph_layout_changed', 409);
            }
        }
    }

    public static function html(string $html): array
    {
        $doc = new \DOMDocument();
        $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) throw new ApiError('wiki_paragraph_layout_changed', 409);
        $nodes = [];
        foreach ($body->childNodes as $node) {
            if (in_array($node->nodeName, ['p', 'ul', 'ol', 'blockquote', 'pre', 'table', 'img', 'figure'], true)) $nodes[] = $node;
        }
        return [$body, $nodes];
    }

    public static function fingerprint(\DOMElement $node): string
    {
        $parts = [$node->tagName, $node->textContent, $node->getAttribute('src')];
        foreach ($node->getElementsByTagName('*') as $child) {
            $parts[] = [$child->tagName, $child->getAttribute('data-entry'), $child->getAttribute('data-anchor'),
                $child->getAttribute('alt'), $child->getAttribute('src'), $child->getAttribute('href')];
        }
        return hash('sha256', Input::json($parts));
    }

    /** Older immutable snapshots have no sidecar. Never infer contributors from the commit author. */
    public function complete(array $snapshot, int $commitId): array
    {
        if (!isset($snapshot['paragraphs'])) {
            $snapshot['paragraphs'] = [];
            foreach ($this->blocks($snapshot['content'], article: ArticleDocument::matches($snapshot)) as $i => $block) {
                $snapshot['paragraphs'][] = $block + ['id' => 'p-'.substr(hash('sha256', "wiki:$commitId:$i"), 0, 16)] + self::EMPTY;
            }
        }
        return $snapshot;
    }

    private static function credit(array $row, array $allowed): array
    {
        $authors = Input::list($row['authors'] ?? [], 'authors', 12);
        foreach ($authors as $id) Input::id($id, 'authors');
        $anonymous = Input::flag($row['anonymous'] ?? false, 'anonymous');
        if (($anonymous && $authors) || count(array_unique($authors)) !== count($authors)) Input::bad('authors');
        $source = trim(Input::text($row['source'] ?? '', 'source', 500, true));
        if (preg_match('/[\x00-\x1f\x7f]/', $source)) Input::bad('source');
        $origins = Input::list($row['origins'] ?? [], 'origins', self::LIMIT);
        foreach ($origins as $id) {
            if (!is_string($id) || !isset($allowed[$id]) || $id === ($row['id'] ?? null)) Input::bad('origins');
        }
        return compact('authors', 'anonymous', 'source', 'origins');
    }

    private static function index(array $rows): array
    {
        $groups = [];
        foreach ($rows as $i => $row) $groups[$row['hash']][] = $i;
        return $groups;
    }

    /** Recognize splitting and joining only when the pieces actually form the original paragraph. */
    private static function joined(string $source, array $rows, array $keys, string $digest): bool
    {
        $text = mb_convert_encoding($source, 'UTF-16LE', 'UTF-8');
        $parts = [];
        $expected = $keys[0];
        $end = 0;
        foreach ($keys as $i) {
            $row = $rows[$i];
            if ($i !== $expected++ || $row['start'] < $end) return false;
            $raw = mb_convert_encoding(substr($text, $row['start'] * 2, ($row['end'] - $row['start']) * 2), 'UTF-8', 'UTF-16LE');
            if ($row['hash'] !== hash('sha256', $raw)) return false;
            $parts[] = $raw;
            $end = $row['end'];
        }
        foreach (['', ' ', "\n"] as $separator) {
            if (hash('sha256', implode($separator, $parts)) === $digest) return true;
        }
        return false;
    }

    public function prepare(string $content, User $actor, array $previous, ?array $submitted,
        bool $preview = false, bool $article = false, ?array &$cited = null, ?AutoByline $auto = null): array
    {
        $prior = $previous['paragraphs'] ?? [];
        $submitted = $submitted ?: null;
        $prose = $auto && !$auto->reason ? [] : null;
        $blocks = $this->blocks($content, $actor, $article, $cited, $prose);
        $allowed = $known = array_column($prior, null, 'id');
        foreach ($prior as $row) foreach ($row['origins'] as $origin) $allowed[$origin] = true;
        $old = $prior;
        if ($submitted !== null) {
            $old = $used = [];
            foreach (Input::list($submitted, 'paragraphs', self::LIMIT) as $row) {
                $row = Input::object($row, 'paragraphs');
                Input::fields($row, ['start','end','id','hash','kind','renderHash','authors','anonymous','source','origins','names','choices','citedKeys',
                    'skipAuto','autoEligible','autoReason','inherited'],
                    ['start','end','id','hash']);
                $id = $row['id'];
                if ($id !== null) {
                    if (!is_string($id) || !isset($known[$id]) || isset($used[$id])) Input::bad('paragraphs', 'wiki_paragraph_id_invalid');
                    $used[$id] = true;
                }
                $hash = Input::text($row['hash'], 'hash', 64);
                if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) Input::bad('paragraphs');
                $start = Input::integer($row['start'], 'start', 0, 126000);
                $end = Input::integer($row['end'], 'end', $start, 126000);
                $credit = self::credit($row + ($known[$id] ?? []), $allowed);
                if (array_key_exists('skipAuto', $row) && Input::flag($row['skipAuto'], 'skipAuto')) $credit['skipAuto'] = true;
                $old[] = compact('id', 'hash', 'start', 'end') + $credit;
            }
        }
        $signature = static fn ($row) => [$row['start'], $row['end'], $row['hash']];
        if (!$preview && $submitted !== null && array_map($signature, $blocks) !== array_map($signature, $old)) {
            // A caller may have sent the unmodified base sidecar with an edited body.
            $baseline = array_map(static fn ($p) => array_intersect_key($p, array_flip(
                ['id', 'hash', 'start', 'end', 'authors', 'anonymous', 'source', 'origins'])), $prior);
            if ($old != $baseline) throw new ApiError('wiki_paragraphs_stale', 409);
        }
        $original = $previous['content'] ?? '';
        $alignment = self::align($blocks, $content, $old, $original, $preview);
        [$matched, $choices, $origins, $uncertain] = $alignment;
        if ($prose !== null) {
            $baseline = $prior;
            $before = [];
            if ($auto->template !== null) {
                $original = $auto->template;
                $baseline = $this->blocks($original, $actor, $article, prose: $before);
                foreach ($baseline as $i => $block) $baseline[$i] += ['id' => null] + self::EMPTY;
            }
            // An editor sidecar aligns manual decisions only. It cannot redefine what is new.
            [$continued, , $derived, $ambiguous] = $submitted === null && $auto->template === null
                ? $alignment : self::align($blocks, $content, $baseline, $original, null);
            $inherited = $continued + $derived + $ambiguous;
            if ($prior && array_filter(array_diff_key($prose, $inherited))) {
                // Appends and moves already contain the old text. Only reparse a missing original.
                $visible = array_combine(array_column($blocks, 'hash'), $prose);
                foreach ($prior as $oldBlock) {
                    if (!array_key_exists($oldBlock['hash'], $visible)) {
                        $before = [];
                        $this->blocks($original, $actor, $article, prose: $before);
                        break;
                    }
                    $before[] = $visible[$oldBlock['hash']];
                }
            }
            $copies = array_fill_keys(array_filter($before), true);
        }
        $result = [];
        foreach ($blocks as $i => $block) {
            $prev = isset($matched[$i]) ? $old[$matched[$i]] : [];
            $id = $prev['id'] ?? ($preview ? null : 'p-'.bin2hex(random_bytes(8)));
            $row = $block + compact('id') + array_intersect_key($prev, self::EMPTY) + self::EMPTY;
            if (isset($origins[$i])) $row['origins'] = array_values(array_unique([...$row['origins'], ...$origins[$i]]));
            if (isset($choices[$i])) $row['choices'] = $choices[$i];
            $excluded = $prev['skipAuto'] ?? false;
            if ($preview && $excluded) $row['skipAuto'] = true;
            if ($auto !== null) {
                $existing = isset($inherited[$i]) || isset($prev['id']) || $row['origins'];
                $reason = $auto->reason ?? match (true) {
                    isset($uncertain[$i]) || isset($ambiguous[$i]) => '原段对应不明确',
                    $existing => $auto->template !== null ? '模板原文' : '沿用原稿',
                    $row['kind'] === 'blockquote' => '引文',
                    $row['kind'] === 'pre' => '代码块',
                    $row['kind'] !== 'p' => '列表、表格或图片',
                    !isset($prose[$i]) => '没有普通正文',
                    isset($copies[$prose[$i]]) => '与原文相同',
                    default => null,
                };
                if ($preview) {
                    $originalCredit = $known[$id] ?? self::EMPTY;
                    $edited = $excluded || $row['authors'] !== $originalCredit['authors']
                        || $row['anonymous'] !== $originalCredit['anonymous'] || $row['source'] !== $originalCredit['source'];
                    $row += ['autoEligible' => $reason === null, 'autoReason' => $reason, 'inherited' => $existing && !$edited];
                } elseif ($auto->enabled && $reason === null && !$excluded && !$row['authors']
                    && !$row['anonymous'] && $row['source'] === '') {
                    $row['authors'] = [(string) $actor->id];
                }
            }
            $result[] = $row;
        }
        return $result;
    }

    /** Null mode inspects origin only, without resolving the editor's choices a second time. */
    private static function align(array $blocks, string $content, array $old, string $original, ?bool $preview): array
    {
        $matched = $choices = $origins = $uncertain = [];
        if (!$old) return [[], [], [], []];
        if (array_column($blocks, 'hash') === array_column($old, 'hash')) {
            $matched = array_keys($blocks);
        } else {
            $before = self::index($old);
            $reserved = [];
            $decisions = 0;
            $resolve = static function (array $positions, array $indices) use ($old, $preview, &$choices, &$decisions, &$uncertain): void {
                foreach ($positions as $i) $uncertain[$i] = true;
                if ($preview === null) return;
                $credited = false;
                foreach ($indices as $i) {
                    $p = $old[$i];
                    if ($p['authors'] || $p['anonymous'] || $p['source'] !== '' || !empty($p['skipAuto'])) $credited = true;
                }
                if (!$preview) {
                    if ($credited) throw new ApiError('wiki_paragraph_ambiguous', 409, meta: ['index' => $positions[0]]);
                    return;
                }
                // Bound the number of choices, even for documents containing thousands of identical lines.
                $decisions += count($positions) * count($indices);
                if ($decisions > self::LIMIT) {
                    if ($credited) Input::bad('paragraphs', 'wiki_paragraph_ambiguous');
                    return;
                }
                // A new draft has no permanent IDs yet. Its credits still need explicit reconciliation.
                $options = [];
                foreach ($indices as $k) {
                    $p = $old[$k];
                    if ($p['id'] === null && !$credited) continue;
                    $options[] = ['position' => $k + 1] + array_intersect_key($p, array_flip(['id','authors','anonymous','source','skipAuto']));
                }
                if ($options) foreach ($positions as $i) $choices[$i] = $options;
            };
            foreach (self::index($blocks) as $hash => $positions) {
                $indices = $before[$hash] ?? [];
                if (!$indices) continue;
                if (count($indices) === 1 && count($positions) === 1) {
                    $matched[$positions[0]] = $indices[0];
                    continue;
                }
                // Duplicated text cannot also be considered a rewrite of a different unmatched block.
                foreach ($indices as $k) $reserved[$k] = true;
                foreach ($positions as $i) {
                    $origins[$i] = count($indices) === 1 && $old[$indices[0]]['id'] ? [$old[$indices[0]]['id']] : [];
                }
                $resolve($positions, $indices);
            }
            $missing = array_diff_key($old, array_flip($matched), $reserved);
            $fresh = array_diff_key($blocks, $matched, $origins);
            // A single changed block bounded by the same two neighbours keeps its ID.
            $anchors = $matched;
            foreach ($fresh as $i => $block) {
                if (!isset($missing[$i])) continue;
                $left = $i === 0 || ($anchors[$i - 1] ?? null) === $i - 1;
                $right = ($i + 1 === count($old) && count($old) === count($blocks)) || ($anchors[$i + 1] ?? null) === $i + 1;
                if ($left && $right) {
                    $matched[$i] = $i;
                    unset($missing[$i], $fresh[$i]);
                }
            }
            $missing = array_keys($missing);
            $fresh = array_keys($fresh);
            if (count($missing) === 1 && count($fresh) === 1) {
                $matched[$fresh[0]] = $missing[0];
            } elseif (count($missing) === 1 && $fresh && self::joined($content, $blocks, $fresh, $old[$missing[0]]['hash'])) {
                $matched[array_shift($fresh)] = $missing[0];
                $id = $old[$missing[0]]['id'];
                foreach ($fresh as $i) $origins[$i] = $id === null ? [] : [$id];
            } elseif (count($fresh) === 1 && $missing
                && self::joined($original, $old, $missing, $blocks[$fresh[0]]['hash'])) {
                $matched[$fresh[0]] = array_shift($missing);
                $origins[$fresh[0]] = array_values(array_filter(array_map(static fn ($k) => $old[$k]['id'], $missing)));
            } elseif ($fresh && $missing) {
                $resolve($fresh, $missing);
            }
        }
        return [$matched, $choices, $origins, $uncertain];
    }
}

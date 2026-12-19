<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser;
use s9e\TextFormatter\Parser\Tag;

/** A block marker is a sibling of its paragraphs. Their source ranges and bylines stay intact. */
final class DocumentBlocks
{
    // Name, optional counter family. Prose never invokes a formula renderer.
    private static array $types = [
        'note' => ['提示', null],
        'warning' => ['注意', null],
        'example' => ['示例', 'example'],
        'figure' => ['图', 'figure'],
        'table' => ['表', 'table'],
        'reference' => ['文献', 'reference'],
        'definition' => ['定义', 'definition'],
        'theorem' => ['定理', 'theorem'],
        'lemma' => ['引理', 'theorem'],
        'proof' => ['证明', null],
        'exercise' => ['练习', 'exercise'],
        'equation' => ['公式', 'equation'],
    ];

    public static function register(string $key, string $name, ?string $counter = null): void
    {
        if (isset(self::$types[$key]) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $key)
            || trim($name) === '' || mb_strlen($name) > 32
            || ($counter !== null && !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $counter))) {
            throw new \InvalidArgumentException('Invalid or duplicate document block type');
        }
        self::$types[$key] = [$name, $counter];
    }

    public static function labels(): array
    {
        return array_map(static fn (array $definition): string => $definition[0], self::$types);
    }

    public static function definitions(): array
    {
        return self::$types;
    }

    public static function opening(): string
    {
        return '^ {0,3}:::[ \t]+(?<kind>'.implode('|', array_keys(self::$types)).')'
            .'(?:[ \t]+\[(?<title>[^\[\]\r\n]{1,160})\])?(?:[ \t]+\{#(?<anchor>'.DocumentLinks::ANCHOR.')\})?[ \t]*$';
    }

    public static function configure(Configurator $config): void
    {
        $start = $config->Preg->replace(
            '~'.self::opening().'~mu',
            '<div class="ExtDoc-start" data-kind="{@kind}" data-title="{@title}" data-anchor="{@anchor}"><xsl:value-of select="."/></div>',
            'EXTDOCSTART'
        );
        $start->attributes['title']->required = false;
        $start->attributes['anchor']->required = false;

        $config->Preg->replace(
            '~^ {0,3}:::[ \t]*$~m',
            '<div class="ExtDoc-end"><xsl:value-of select="."/></div>',
            'EXTDOCEND'
        );
        // Litedown allows a lazy continuation in the final list item or quotation.
        // Delimiters on their own lines must not become part of that paragraph's byline.
        foreach ([$start, $config->tags['EXTDOCEND']] as $marker) {
            $marker->rules->breakParagraph();
            $marker->rules->closeAncestor('LIST');
            $marker->rules->closeAncestor('QUOTE');
            $marker->filterChain->append([self::class, 'resumeList'])
                ->addParameterByName('parser')->addParameterByName('text')->addParameterByName('openTags')
                ->setJS(<<<'JS'
                    function (tag, text, openTags) {
                        if (openTags.length < 2 || openTags[0].getName() !== 'LIST' || openTags[1].getName() !== 'LI') return;
                        for (let i = 2; i < openTags.length; i++) if (openTags[i].getName() === 'LIST') return;
                        const listEnd = openTags[0].getEndTag(), itemEnd = openTags[1].getEndTag();
                        if (!listEnd || !itemEnd || itemEnd.getPos() >= listEnd.getPos()) return;
                        let pos = itemEnd.getPos();
                        while (pos < listEnd.getPos() && ' \n\t'.includes(text[pos])) pos++;
                        if (pos >= listEnd.getPos()) return;
                        const list = addStartTag('LIST', pos, 0, -1);
                        list.pairWith(listEnd);
                        const digits = /^[0-9]+/.exec(text.slice(pos, pos + 10));
                        if (digits) {
                            list.setAttribute('type', 'decimal');
                            if (Number(digits[0]) !== 1) list.setAttribute('start', digits[0]);
                        }
                    }
                    JS);
        }

        $link = $config->Preg->replace(
            '~\[\[#(?<anchor>'.DocumentLinks::ANCHOR.')(?:\|(?<label>[^\[\]|\r\n]{1,160}))?\]\]~u',
            '<span class="ExtDoc-reference" data-anchor="{@anchor}" data-label="{@label}"><xsl:value-of select="."/></span>',
            'EXTDOCREF'
        );
        $link->attributes['label']->required = false;
    }

    /** Litedown may already have parsed the next block's list as more items of this list.
     * Keep its LI tags and end boundary, adding only the missing zero-width LIST parent.
     */
    public static function resumeList(Tag $tag, Parser $parser, string $text, array $openTags): void
    {
        if (count($openTags) < 2 || $openTags[0]->getName() !== 'LIST' || $openTags[1]->getName() !== 'LI') return;
        // closeAncestor reprocesses this marker once for each enclosing list.
        foreach (array_slice($openTags, 2) as $ancestor) if ($ancestor->getName() === 'LIST') return;
        $listEnd = $openTags[0]->getEndTag();
        $itemEnd = $openTags[1]->getEndTag();
        if (!$listEnd || !$itemEnd || $itemEnd->getPos() >= $listEnd->getPos()) return;
        $pos = $itemEnd->getPos();
        $pos += strspn($text, " \n\t", $pos);
        if ($pos >= $listEnd->getPos()) return;
        $list = $parser->addStartTag('LIST', $pos, 0, -1);
        $list->pairWith($listEnd);
        $digits = strspn($text, '0123456789', $pos, 10);
        if ($digits) {
            $start = substr($text, $pos, $digits);
            $list->setAttribute('type', 'decimal');
            if ((int) $start !== 1) $list->setAttribute('start', $start);
        }
    }
}

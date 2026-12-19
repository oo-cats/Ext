<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Psr\Http\Message\ServerRequestInterface;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser;
use s9e\TextFormatter\Parser\Tag;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

final class Markup
{
    public const MAX_ENTRY_ID = 4294967295;
    public const INLINE_LINK = 'EXTWIKILINK';
    public const BLOCK_LINK = 'EXTWIKICARD';
    public const COMPONENTS = '//EXTWIKICOMPONENT[not(@literal or ancestor::CODE or ancestor::CODEBLOCK)]/@component';

    private static ?string $creatingSource = null;

    public static function configure(Configurator $config): void
    {
        $config->Preg->replace(Metadata::BLOCK, '', 'EXTWIKIMETA');
        $config->tags['EXTWIKIMETA']->rules->breakParagraph();
        $config->tags['EXTWIKIMETA']->filterChain->append([self::class, 'serverMetadata'])
            ->resetParameters()
            ->setJS('function() { return false; }');
        $key = \Local\Ext\Posts\Documents\DocumentLinks::ANCHOR;
        $cite = $config->Preg->replace(
            '~\[\[cite:(?<keys>'.$key.'(?:,'.$key.'){0,15})(?:\|(?<locator>[^\[\]|\r\n]{1,160}))?\]\]~u',
            '<span class="ExtCite" data-keys="{@keys}" data-locator="{@locator}"><xsl:value-of select="."/></span>',
            'EXTCITE'
        );
        $cite->attributes['locator']->required = false;
        $config->Preg->replace('~^ {0,3}\{\{bibliography\}\}[ \t]*$~m',
            '<div class="ExtBibliography"><xsl:value-of select="."/></div>', 'EXTBIBLIOGRAPHY')->rules->breakParagraph();

        $reference = '\[\[wiki:(?<entry>[1-9][0-9]{0,9})(?:#(?<anchor>[a-zA-Z][a-zA-Z0-9_-]{0,79}))?';
        $label = '\|(?<label>[^\[\]|\r\n]{1,160})';
        $inline = $config->Preg->replace(
            '~'.$reference.'(?:(?!\|card\]\])'.$label.')?\]\]~u',
            '<xsl:choose><xsl:when test="@variant = &quot;avatar&quot;"><xsl:value-of select="."/></xsl:when>'
            .'<xsl:otherwise><span class="ExtWiki-reference" data-entry="{@entry}" data-anchor="{@anchor}"><xsl:value-of select="@label"/></span></xsl:otherwise></xsl:choose>',
            self::INLINE_LINK
        );
        $inline->attributes->add('variant')->required = false;
        $card = $config->Preg->replace(
            '~^[ ]{0,3}'.$reference.'(?:'.$label.')?\|card\]\][ \t]*$~mu',
            '<div class="ExtWiki-reference-card" data-entry="{@entry}" data-anchor="{@anchor}"><xsl:value-of select="@label"/></div>',
            self::BLOCK_LINK
        );
        foreach ([$inline, $card] as $link) {
            $link->attributes['anchor']->required = false;
            $link->attributes['label']->required = false;
            $link->attributes['entry']->filterChain->append([self::class, 'entryId'])
                ->setJS('function (value) { return Number(value) <= '.self::MAX_ENTRY_ID.' ? value : false; }');
        }
        $card->rules->breakParagraph();
        $card->filterChain->append([self::class, 'cardParagraph'])->addParameterByName('text')->addParameterByName('openTags')
            ->setJS(<<<'JS'
                function (tag, text, openTags) {
                    let previous = tag.pos - 2;
                    let next = tag.pos + tag.len + 1;
                    while (previous >= 0 && (text[previous] === ' ' || text[previous] === '\t')) previous--;
                    while (next < text.length && (text[next] === ' ' || text[next] === '\t')) next++;
                    if (openTags.length || (previous >= 0 && text[previous] !== '\n')
                        || (next < text.length && text[next] !== '\n')) tag.invalidate();
                }
                JS);
        $choices = implode('|', array_map(static fn (string $key) => preg_quote($key, '~'), Registry::componentMarkers(Registry::COMMON_COMPONENTS)));
        $config->Preg->replace(
            '~^[ \t]{0,3}\{\{(?!music\.tracklist\}\})(?<component>'.$choices.'|[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+(?:\|[a-zA-Z][a-zA-Z0-9_-]*=[a-zA-Z0-9_.:-]+){0,8})\}\}[ \t]*$~m',
            '<xsl:choose><xsl:when test="@literal"><xsl:apply-templates/></xsl:when>'
                .'<xsl:otherwise><div class="ExtWiki-component" data-component="{@component}">'
                .'<xsl:apply-templates/></div></xsl:otherwise></xsl:choose>',
            'EXTWIKICOMPONENT'
        );
        $config->tags['EXTWIKICOMPONENT']->attributes->add('literal')->required = false;
        $config->tags['EXTWIKICOMPONENT']->rules->breakParagraph();
    }

    public static function entryId(string $value): string|false
    {
        return (int) $value <= self::MAX_ENTRY_ID ? $value : false;
    }

    public static function cardParagraph(Tag $tag, string $text, array $openTags): void
    {
        // The pattern already matches the whole line. Check that the previous and next lines are blank.
        $previous = $tag->getPos() - 2;
        while ($previous >= 0 && ($text[$previous] === ' ' || $text[$previous] === "\t")) {
            --$previous;
        }
        $next = $tag->getPos() + $tag->getLen() + 1;
        $length = strlen($text);
        while ($next < $length && ($text[$next] === ' ' || $text[$next] === "\t")) {
            ++$next;
        }
        if ($openTags !== [] || ($previous >= 0 && $text[$previous] !== "\n") || ($next < $length && $text[$next] !== "\n")) {
            $tag->invalidate();
        }
    }

    public static function serverMetadata(): bool
    {
        return true;
    }

    public static function parse(Parser $parser, mixed $context, string $source): string
    {
        if (str_starts_with($source, '---') && $context instanceof CommentPost
            && (WikiPost::isWikiPost($context) || (!$context->exists && self::$creatingSource === $source))) {
            $parser->enableTag('EXTWIKIMETA');
        } else {
            $parser->disableTag('EXTWIKIMETA');
        }

        return $source;
    }

    public static function creating(string $source, callable $write): mixed
    {
        $previous = self::$creatingSource;
        self::$creatingSource = $source;
        try {
            return $write();
        } finally {
            self::$creatingSource = $previous;
        }
    }

    public static function render(Renderer $renderer, mixed $context, string $xml, ?ServerRequestInterface $request = null): string
    {
        if ($context instanceof Post && str_contains($xml, '<EXTWIKICOMPONENT')) {
            $wiki = WikiPost::isWikiPost($context);
            return Utils::replaceAttributes($xml, 'EXTWIKICOMPONENT', static function (array $attributes) use ($wiki): array {
                if (!$wiki) {
                    $attributes['literal'] = '1';
                }

                return $attributes;
            });
        }

        return $xml;
    }
}

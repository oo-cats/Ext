<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Post\Post;
use Local\Ext\Music\Playlist;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser\Tag;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

final class MusicMarkup
{
    private const OPTIONS = ['queue' => ['head', 'next', 'tail'], 'play' => ['manual', 'now']];
    private const OPTION_ATTRIBUTES = '<xsl:if test="@queue"><xsl:attribute name="data-queue">'
        .'<xsl:value-of select="@queue"/></xsl:attribute></xsl:if>'
        .'<xsl:if test="@play"><xsl:attribute name="data-play"><xsl:value-of select="@play"/></xsl:attribute></xsl:if>';
    private const INVALID_OPTIONS = '<xsl:if test="@options and not(@queue or @play)"><xsl:value-of select="@options"/></xsl:if>';

    public static function configure(Configurator $config): void
    {
        foreach (['track' => ['[a-f0-9]{32}', 'EXTMUSIC'], 'playlist' => ['[1-9][0-9]{0,9}', 'EXTMUSICPLAYLIST']] as $kind => [$id, $name]) {
            $tag = $config->Preg->replace(
                '~\[\[music:(?<kind>'.$kind.'):(?<target>'.$id.')\|(?<label>[^\[\]\x60\r\n]{1,160})\]\](?:[ \t]*(?<options>\{[^{}\r\n]{0,64}\}))?~u',
                '<span class="ExtMusic-ref" data-kind="{@kind}" data-target="{@target}">'.self::OPTION_ATTRIBUTES
                .'<span class="ExtMusic-ref-title"><xsl:value-of select="@label"/></span>'
                .'<button class="ExtMusic-ref-add" type="button" disabled="disabled">加入队列</button></span>'.self::INVALID_OPTIONS,
                $name
            );
            self::configureOptions($tag);
        }

        $tag = $config->Preg->replace(
            '~^[ \t]{0,3}\{\{music\.tracklist\}\}(?:[ \t]*(?<options>\{(?:[^\r\n]{0,64}\}|[^{}\r\n]{0,64}(?=[ \t]*$))))?[ \t]*$~m',
            '<xsl:choose><xsl:when test="@literal">{{music.tracklist}}<xsl:value-of select="@options"/></xsl:when>'
                .'<xsl:otherwise><div class="ExtMusic-tracklist">'.self::OPTION_ATTRIBUTES.'</div>'.self::INVALID_OPTIONS
                .'</xsl:otherwise></xsl:choose>',
            'EXTMUSICTRACKLIST'
        );
        self::configureOptions($tag);
        $tag->attributes->add('literal')->required = false;
        $tag->rules->breakParagraph();
    }

    private static function configureOptions($tag): void
    {
        $tag->attributes['options']->required = false;
        foreach (array_keys(self::OPTIONS) as $name) {
            $tag->attributes->add($name)->required = false;
        }
        $tag->filterChain->append([self::class, 'readOptions'])
            ->addParameterByName('text')
            ->addParameterByValue(self::OPTIONS)
            ->setJS(<<<'JS'
                (function (tag, text, allowed) {
                  const position = tag.getPos();
                  let start = position;
                  while (start > 0 && text[start - 1] === '\\') start--;
                  if ((position - start) % 2 !== 0) {
                    tag.invalidate();
                    return;
                  }
                  if (!tag.hasAttribute('options')) return;
                  const raw = tag.getAttribute('options');
                  if (!/^\{[a-z= \t]{1,64}\}$/.test(raw)) return;
                  const options = new Map();
                  for (const token of raw.slice(1, -1).trim().split(/[ \t]+/)) {
                    const separator = token.indexOf('=');
                    if (separator < 0) return;
                    const name = token.slice(0, separator);
                    const value = token.slice(separator + 1);
                    if (!Object.hasOwn(allowed, name) || options.has(name) || !allowed[name].includes(value)) return;
                    options.set(name, value);
                  }
                  for (const [name, value] of options) tag.setAttribute(name, value);
                })
                JS);
    }

    public static function readOptions(Tag $tag, string $text, array $allowed): void
    {
        $position = $tag->getPos();
        $start = $position;
        while ($start > 0 && $text[$start - 1] === '\\') {
            $start--;
        }
        if (($position - $start) % 2 !== 0) {
            $tag->invalidate();

            return;
        }
        if (!$tag->hasAttribute('options') || !preg_match('/^\{[a-z= \t]{1,64}\}$/D', $tag->getAttribute('options'))) {
            return;
        }
        $raw = $tag->getAttribute('options');
        $options = [];
        foreach (preg_split('/[ \t]+/', trim(substr($raw, 1, -1), " \t")) as $token) {
            [$name, $value] = array_pad(explode('=', $token, 2), 2, '');
            if (!isset($allowed[$name]) || isset($options[$name]) || !in_array($value, $allowed[$name], true)) {
                return;
            }
            $options[$name] = $value;
        }
        foreach ($options as $name => $value) {
            $tag->setAttribute($name, $value);
        }
    }

    public static function render(Renderer $renderer, mixed $context, string $xml): string
    {
        if ($context instanceof Post && str_contains($xml, '<EXTMUSICTRACKLIST') && !self::isTracklistContext($context)) {
            return Utils::replaceAttributes($xml, 'EXTMUSICTRACKLIST', static function (array $attributes): array {
                $attributes['literal'] = '1';

                return $attributes;
            });
        }

        return $xml;
    }

    private static function isTracklistContext(Post $post): bool
    {
        return Playlist::isMusicDocument($post) && (!$post->exists || (int) $post->discussion->ext_music_playlist_revision > 0);
    }
}

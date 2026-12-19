<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser\Tag;

final class Typography
{
    public const MIN_SIZE = 12;
    public const MAX_SIZE = 36;

    public static function editorOptions(): array
    {
        return resolve(TypographySettings::class)->options();
    }

    // Keep the compiled s9e formatter independent of the administrator's current catalogue.
    public static function checkFont(Tag $tag): void
    {
        $key = $tag->getAttribute('font');
        if (!isset(self::editorOptions()['stacks'][$key])) $tag->invalidate();
    }

    public static function configure(Configurator $config): void
    {
        $config->Preg->replace(
            '~^[ ]{0,3}\[indent\](?:[ ]*\n[ ]{0,3}|[ ]*)(?=\S)~m',
            '<span class="ExtPosts-indent" aria-hidden="true"></span>',
            'EXTINDENT',
        );
        $config->tags['EXTINDENT']->filterChain->append([self::class, 'atParagraphStart'])
            ->addParameterByName('text')
            ->setJS(file_get_contents(__DIR__.'/../js/format-indent.js'));
        $config->BBCodes->addCustom(
            '[font={SIMPLETEXT}]{TEXT}[/font]',
            '<span class="ExtPosts-font" data-font="{SIMPLETEXT}">{TEXT}</span>',
            ['tagName' => 'EXTFONT'],
        );
        $config->tags['EXTFONT']->filterChain->append([self::class, 'checkFont'])
            ->setJS(<<<'JS'
                (function (tag) {
                    const stacks = window.ExtPostFontStacks || {};
                    if (!Object.prototype.hasOwnProperty.call(stacks, tag.getAttribute('font'))) tag.invalidate();
                })
                JS);
        $config->BBCodes->addCustom(
            '[fontsize={RANGE='.self::MIN_SIZE.','.self::MAX_SIZE.'}]{TEXT}[/fontsize]',
            '<span class="ExtPosts-size" style="font-size:{RANGE}px">{TEXT}</span>',
            ['tagName' => 'EXTSIZE'],
        );
    }

    public static function atParagraphStart(Tag $tag, string $text): void
    {
        for ($offset = $tag->getPos() - 2; $offset >= 0; --$offset) {
            if ($text[$offset] === "\n") {
                return;
            }
            if ($text[$offset] !== ' ' && $text[$offset] !== "\t") {
                $tag->invalidate();

                return;
            }
        }
    }
}

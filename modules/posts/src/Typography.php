<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser\Tag;

final class Typography
{
    private const FONTS = ['sans' => '无衬线', 'serif' => '衬线', 'mono' => '等宽'];
    private const MIN_SIZE = 12;
    private const MAX_SIZE = 36;
    private const SIZE_PRESETS = [12, 14, 16, 18, 20, 24, 32, 36];

    public static function editorOptions(): array
    {
        return ['fonts' => self::FONTS, 'size' => [
            'min' => self::MIN_SIZE, 'max' => self::MAX_SIZE, 'presets' => self::SIZE_PRESETS,
        ]];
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
            '[font={CHOICE='.implode(',', array_keys(self::FONTS)).'}]{TEXT}[/font]',
            '<span class="ExtPosts-font" data-font="{CHOICE}">{TEXT}</span>',
            ['tagName' => 'EXTFONT'],
        );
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

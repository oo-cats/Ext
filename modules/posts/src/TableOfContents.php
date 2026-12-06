<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use s9e\TextFormatter\Configurator;

final class TableOfContents
{
    public static function configure(Configurator $config): void
    {
        $config->Preg->replace(
            '~^[ \t]{0,3}\[toc\][ \t]*$~m',
            '<nav class="ExtPosts-toc" aria-label="目录"></nav>',
            'EXTTOC'
        );
        $config->tags['EXTTOC']->rules->breakParagraph();

        $config->Preg->replace(
            '~^[ \t]{0,3}\[toc\*\][ \t]*$~m',
            '<nav class="ExtPosts-toc ExtPosts-toc--unnumbered" aria-label="目录"></nav>',
            'EXTTOCUNNUMBERED'
        );
        $config->tags['EXTTOCUNNUMBERED']->rules->breakParagraph();
    }
}

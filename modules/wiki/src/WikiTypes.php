<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;

final readonly class WikiTypes
{
    public function __construct(private Registry $registry) {}

    public function definition(Discussion $entry): ?array
    {
        return WikiPost::isDiscussion($entry)
            ? ($this->registry->find('types', WikiDocument::TYPE, (int) $entry->ext_document_version)['definition'] ?? null)
            : null;
    }
}

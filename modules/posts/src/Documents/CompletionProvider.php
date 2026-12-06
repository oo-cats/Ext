<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

interface CompletionProvider
{
    /**
     * Return the body markers for this type when it is registered.
     *
     * @return list<string> Marker text inside the component delimiters
     */
    public static function completionMarkers(array $type): array;
}

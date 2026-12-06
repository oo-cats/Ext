<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

interface TemplateDocument
{
    /** Validate template metadata and return the body and optional cover attachment ID. */
    public function templateContent(string $source, array $definition): array;

    /** Validate the type's own components in the parsed body. */
    public function validateTemplateMarkup(string $xml, array $definition): void;
}

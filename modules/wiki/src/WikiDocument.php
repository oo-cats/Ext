<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\CompletionProvider;
use Local\Ext\Posts\Documents\Document;
use Local\Ext\Posts\Documents\TemplateDocument;
use s9e\TextFormatter\Utils;

final readonly class WikiDocument implements Document, CompletionProvider, TemplateDocument
{
    public const TYPE = 'wiki';

    public function __construct(private WikiWrites $writes) {}

    public static function completionMarkers(array $type): array
    {
        $components = $type['components'];
        $markers = array_keys($components);
        if (isset($components['infobox'])) {
            $markers[] = 'infobox|image=off';
        }

        return $markers;
    }

    public function templateContent(string $source, array $definition): array
    {
        $values = Metadata::read($source) ?? [];
        Input::fields($values, Metadata::FIELDS);
        EntryFields::summary($values);
        EntryFields::strings($values, 'aliases');
        KeywordTags::read($values);
        Metadata::related($values);
        $schema = $definition['fieldSchema'];
        unset($schema['required']);
        Metadata::extra($values, $schema);

        return [preg_replace(Metadata::BLOCK, '', $source, 1), Metadata::image($values)];
    }

    public function validateTemplateMarkup(string $xml, array $definition): void
    {
        foreach (Utils::getAttributeValues($xml, 'EXTWIKICOMPONENT', 'component') as $marker) {
            $key = explode('|', $marker, 2)[0];
            if (!isset($definition['components'][$key])) {
                Input::bad('source', 'template_component_unavailable');
            }
        }
    }

    public function prepare(Discussion $discussion, array $type): void {}

    public function save(Discussion $discussion, User $actor, array $fields, array $type, array $templateMedia = []): void
    {
        $this->writes->initialize($discussion, $actor, $fields, $templateMedia['image'] ?? []);
    }
}

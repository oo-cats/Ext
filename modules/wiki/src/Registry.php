<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

final class Registry extends \Local\Ext\Common\Registry
{
    private const DEFAULTS = ['fieldSchema' => ['type' => 'object', 'additionalProperties' => false],
        'publicFields' => [], 'components' => []];
    public const COMMON_COMPONENTS = ['infobox' => 1, 'cover' => 1, 'tags' => 1, 'related' => 1, 'backlinks' => 1,
        'ratings' => 1, 'collection' => 1];

    public function entryType(array $definition): void
    {
        $this->add('types', self::entryDefinition($definition));
    }

    public static function documentType(array $definition): array
    {
        $definition = self::entryDefinition($definition);
        return [
            'typeKey' => WikiDocument::TYPE, 'typeVersion' => $definition['typeVersion'], 'label' => 'Wiki',
            'editorKey' => 'wiki', 'rootTag' => true, 'components' => $definition['components'],
            'fieldSchema' => $definition['fieldSchema'], 'nativeField' => 'extWikiFields',
        ] + array_intersect_key($definition, ['defaultTemplate' => true]);
    }

    private static function entryDefinition(array $definition): array
    {
        $definition += self::DEFAULTS;
        $definition['typeKey'] = WikiDocument::TYPE;
        $definition['components'] = $definition['components'] + self::COMMON_COMPONENTS;

        return $definition;
    }

    public function component(WikiComponent $provider): void
    {
        $this->add('components', $provider->definition(), $provider);
    }
}

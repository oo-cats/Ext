<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Discussion\Discussion;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Common\Registry;
use LogicException;

final class Types extends Registry
{
    public function __construct(private readonly Container $container) {}

    public function register(string $class, array $definition): void
    {
        if (!is_subclass_of($class, Document::class)) {
            throw new LogicException("$class must implement ".Document::class);
        }
        if (($definition['typeKey'] ?? null) === 'discussion') {
            throw new LogicException('The discussion type key is reserved for native discussions');
        }
        if (array_key_exists('defaultTemplate', $definition)
            && (!is_string($definition['defaultTemplate']) || mb_strlen($definition['defaultTemplate']) > 63000)) {
            throw new LogicException("$class defaultTemplate must be post source up to 63000 characters");
        }
        if (is_subclass_of($class, CompletionProvider::class)) {
            $definition['markers'] = $class::completionMarkers($definition);
        }
        $definition['provider'] = $class;
        $this->add('documents', $definition);
    }

    public function type(string $key, ?int $version = null): ?array
    {
        return $this->find('documents', $key, $version)['definition'] ?? null;
    }

    public function provider(array $type): Document
    {
        return $this->container->make($type['provider']);
    }

    public function catalogue(): array
    {
        return array_map(static fn (array $type): array => array_intersect_key($type, array_flip([
            'typeKey', 'typeVersion', 'label', 'editorKey', 'fieldSchema', 'markers', 'trackLimit', 'rootTag',
        ])), $this->definitions('documents'));
    }

    public static function token(?string $key, ?int $version): string
    {
        return $key === null ? 'discussion' : $key.'@'.$version;
    }

    public static function selection(Discussion $discussion): string
    {
        return self::token($discussion->ext_document_type,
            $discussion->ext_document_version === null ? null : (int) $discussion->ext_document_version);
    }
}

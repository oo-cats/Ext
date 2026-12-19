<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Document;
use Local\Ext\Posts\Documents\GuardsCreation;

/** An ordinary Markdown first post with proposal review and paragraph credits. */
final readonly class ArticleDocument implements Document, GuardsCreation
{
    public const TYPE = 'article';

    public function __construct(private WikiWrites $writes) {}

    public static function definition(): array
    {
        return [
            'typeKey' => self::TYPE, 'typeVersion' => 1, 'label' => '共编文章',
            'editorKey' => 'wiki', 'rootTag' => true, 'printable' => true,
            'fieldSchema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
        ];
    }

    public static function matches(array $snapshot): bool
    {
        return ($snapshot['documentType'] ?? null) === self::TYPE;
    }

    public function assertCreating(): void
    {
        $this->writes->assertCreating();
    }

    public function save(Discussion $discussion, User $actor, array $fields, array $type, array $templateMedia = []): void
    {
        if ($fields !== []) Input::bad('extDocumentFields');
    }
}

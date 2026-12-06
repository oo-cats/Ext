<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Post\Post;
use Local\Ext\Posts\PostReferenceHandler;
use s9e\TextFormatter\Utils;

final readonly class PostReferences implements PostReferenceHandler
{
    public function __construct(private References $references) {}

    public static function hasReference(string $content, bool $parsed): bool
    {
        return str_contains($content, 'extattachment=') || (!$parsed && str_contains($content, 'attachment:'));
    }

    public function sync(Post $saved, array $templateMedia = []): void
    {
        $owner = (int) ($saved->edited_user_id ?? $saved->user_id);
        foreach (['IMG' => Kind::Image, 'URL' => Kind::Document] as $tag => $kind) {
            $ids = [];
            Utils::replaceAttributes($saved->parsed_content ?? '', $tag, static function (array $attributes) use (&$ids): array {
                if (isset($attributes['extattachment'])) {
                    $ids[] = $attributes['extattachment'];
                }

                return $attributes;
            });
            $this->references->replace('post', (string) $saved->id, $kind, $ids, $owner, ignoreUnowned: true,
                shared: $templateMedia[$kind->value] ?? []);
        }
    }
}

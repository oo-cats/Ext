<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Input;

final readonly class WikiImages
{
    public const SCOPE = 'wiki.image';

    public function __construct(private References $references, private Container $container) {}

    public function replace(Discussion $entry, User $actor, ?string $id, array $templateImages = []): void
    {
        try {
            $this->references->replace(self::SCOPE, (string) $entry->first_post_id, Kind::Image,
                $id === null ? [] : [$id], (int) $actor->id, sourcePostId: (int) $entry->first_post_id, shared: $templateImages);
        } catch (ValidationException) {
            Input::bad('fields/image', 'image_unavailable');
        }
    }

    public function forPosts(User $viewer, array $postIds): array
    {
        return array_map($this->view(...), $this->references->postImages(self::SCOPE, $viewer, $postIds));
    }

    public function preview(User $actor, ?Discussion $entry, ?string $id, array $templateImages = []): ?array
    {
        if ($id === null) {
            return null;
        }
        $retained = $entry === null ? null : $this->references->bySubject(self::SCOPE, (string) $entry->first_post_id, Kind::Image)
            ->value('attachment_id');
        if (!$this->references->canUseImage($id, (int) $actor->id, in_array($id, $templateImages, true) ? $id : $retained)) {
            Input::bad('fields/image', 'image_unavailable');
        }

        return $this->view($id);
    }

    private function view(string $id): array
    {
        // The URL generator resolves API routes, so defer it until an image is projected.
        $urls = $this->container->make(UrlGenerator::class);

        return ['src' => $urls->to('api')->path('ext/attachments/images/'.$id)];
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Extend;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Wiki\BylineFields;
use Local\Ext\Wiki\Markup;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiWrites;

final class NativeWiki implements Extend\ExtenderInterface
{
    public function extend(Container $container, ?Extension $extension = null): void
    {
        (new Extend\ApiResource(DiscussionResource::class))
            ->endpoint('update', static fn (Endpoint $endpoint) => $container->make(WikiWrites::class)->wrap($endpoint, 'discussion'))
            ->extend($container, $extension);
        (new Extend\ApiResource(PostResource::class))
            ->field('contentHtml', static fn (Schema\Str $field) => $field->serialize(
                static function (string $html, Context $context) use ($container): string {
                    $post = $context->model;
                    if ($post->number !== 1 || $post->renderFailed) return $html;
                    return $container->make(BylineFields::class)->decorate($post, $html);
                }
            ))
            ->fields(static fn () => [
                Schema\Arr::make('extBibliography')->visible(WikiPost::isCollaborativePost(...))
                    ->get(static fn ($post) => $container->make(BylineFields::class)->bibliography($post)),
                Schema\Arr::make('extWikiBylines')->visible(WikiPost::isCollaborativePost(...))
                    ->get(static fn ($post) => BylineFields::expose($container->make(BylineFields::class)->read($post))),
                Schema\Integer::make('extWikiExpectedRevision')->writableOnUpdate()->visible(false)->set(static function (): void {}),
            ])
            ->endpoint('create', self::firstPost(...))
            ->endpoint('update', static fn (Endpoint $endpoint) => $container->make(WikiWrites::class)->wrap($endpoint, 'post'))
            ->extend($container, $extension);
    }

    private static function firstPost(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(static function (Context $context) use ($native): mixed {
            $data = $context->body()['data'] ?? [];
            $source = $data['attributes']['content'] ?? null;
            $discussionId = $data['relationships']['discussion']['data']['id'] ?? null;
            if ($context->internal('isFirstPost') && is_string($source) && str_starts_with($source, '---')
                && is_scalar($discussionId) && WikiPost::discussions()->whereKey($discussionId)->exists()) {
                return Markup::creating($source, static fn () => $native->process($context));
            }

            return $native->process($context);
        });
    }
}

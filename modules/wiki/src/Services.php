<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Discussion\Discussion;
use Local\Ext\Common\RevisionHistory;
use Illuminate\Contracts\Container\Container;

final class Services extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(WikiWrites::class);
        $this->container->singleton(BylineFields::class);
        $this->container->extend('flarum.api.throttlers', static function (array $rules, Container $container): array {
            // Preserve other throttle policies and run the original check on every user-initiated post.
            if (isset($rules['postTimeout'])) {
                $postTimeout = $rules['postTimeout'];
                $rules['postTimeout'] = static fn ($request) => $container->resolved(WikiWrites::class)
                    && $container->make(WikiWrites::class)->isApprovedWrite($request)
                    ? null : $postTimeout($request);
            }
            return $rules;
        });
        $this->container->singleton(WikiTypes::class);
        Registry::configure($this->container, static function (Registry $registry, Container $container): void {
            foreach (array_keys(Registry::COMMON_COMPONENTS) as $key) {
                $registry->component($key === 'ratings' ? $container->make(RatingComponent::class)
                    : $container->make(CoreComponent::class, ['key' => $key]));
            }
        });
    }
    public function boot(): void
    {
        $container = $this->container;
        Discussion::deleted(static function (Discussion $entry) use ($container): void {
            if (WikiPost::isDiscussion($entry) || $entry->ext_wiki_history_key !== null) {
                $container->make(RevisionHistory::class)->forget(WikiRevisions::KIND, WikiRevisions::subject($entry));
            }
        });
    }
}

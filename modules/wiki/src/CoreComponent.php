<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;

final readonly class CoreComponent implements WikiComponent
{
    public function __construct(private string $key, private Container $container) {}

    public function definition(): array
    {
        $properties = match ($this->key) {
            'infobox' => ['image' => ['type' => 'string', 'default' => 'on', 'enum' => ['on', 'off']]],
            default => [],
        };

        return ['typeKey' => $this->key, 'typeVersion' => 1, 'label' => $this->key === 'collection' ? '我的收藏' : $this->key,
            'rendererKey' => 'wiki.'.$this->key,
            'paramsSchema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false]];
    }

    public function readMany(User $viewer, array $requests): array
    {
        $categories = $this->key === 'infobox' ? $this->container->make(WikiTags::class)->forEntries(
            $viewer, array_map(static fn (array $request) => $request['entry']->id, $requests)
        ) : [];
        $result = [];
        foreach ($requests as $request) {
            $entry = $request['entry'];
            $cursor = $request['cursor'];
            $data = match ($this->key) {
                'infobox' => $this->infobox($entry, $categories[$entry->id] ?? null,
                    ($request['params']['image'] ?? 'on') === 'off' ? null : ($request['image'] ?? null)),
                'tags' => ['items' => KeywordTags::read($this->container->make(EntryFields::class)->read($entry))],
                'cover' => ['image' => $request['image'] ?? null, 'title' => $entry->title],
                'ratings' => $this->container->make(EntryRatings::class)->summary($entry, $viewer),
                // The private CollectionApi provides the viewer's state separately.
                'collection' => [],
                'related' => $this->container->make(EntryRelations::class)->related($entry, $viewer, $cursor),
                'backlinks' => $this->container->make(EntryRelations::class)->backlinks($entry, $viewer, $cursor),
            };
            $next = $data['next'] ?? null;
            if (is_array($data)) {
                unset($data['next']);
            }
            $result[$request['requestKey']] = ['data' => $data, 'cursor' => $next];
        }

        return $result;
    }

    private function infobox(Discussion $entry, ?array $category, ?array $image): array
    {
        $type = $this->container->make(WikiTypes::class)->definition($entry);
        $fields = $this->container->make(EntryFields::class)->read($entry, publicType: $type);

        return self::info($entry->title, $category, $type, $fields, $image);
    }

    public static function info(string $title, ?array $category, ?array $type, array $fields, ?array $image): array
    {
        $facts = [];
        foreach ($type['fieldSchema']['properties'] ?? [] as $key => $schema) {
            $value = $fields['extra'][$key] ?? null;
            $values = array_values(array_filter(is_array($value) && array_is_list($value) ? $value : [$value],
                static fn ($item): bool => is_scalar($item) && (!is_string($item) || trim($item) !== '')));
            if ($values !== []) {
                $facts[] = ['key' => $key, 'label' => $schema['title'] ?? $key, 'values' => $values];
            }
        }
        unset($fields['extra']);

        return ['title' => $title, 'typeKey' => WikiDocument::TYPE, 'category' => $category, 'facts' => $facts, ...$fields, 'image' => $image];
    }
}

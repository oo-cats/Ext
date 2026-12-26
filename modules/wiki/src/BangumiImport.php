<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Prepare one editor change. This class never downloads an image or persists a draft. */
final readonly class BangumiImport
{
    private array $item;
    private array $patch;
    private array $book;
    private string $title;
    private bool $cite;
    private bool $bookOnly;

    public function __construct(array $proposal, private array $type, private string $source,
        private array $values, private string $beforeTitle, array $body)
    {
        $this->item = $proposal['item'];
        $this->book = Bibliography::read(array_intersect_key($body, array_flip(Bibliography::FIELDS)))
            + ['bibliography' => [], 'fieldCitations' => []];
        $this->bookOnly = Input::flag($body['bookOnly'] ?? false, 'bookOnly');
        $this->cite = Input::flag($body['cite'] ?? true, 'cite');
        $patch = Input::object($body['selection'] ?? [], 'selection');
        Input::fields($patch, ['title', 'extra', 'aliases', 'replaceExtra', 'addTags']);
        if ($this->bookOnly) {
            if ($patch || isset($body['expectedCover'])) Input::bad('bookOnly');
            $this->title = $beforeTitle;
            $this->patch = [];
            return;
        }

        // Check only the values the editor actually saw and chose.
        $allowed = $proposal['patch'];
        if (isset($patch['title'])) {
            if (isset($body['entryId']) || trim($beforeTitle) !== '') Input::bad('title');
            self::match($patch['title'] === $this->item['title']);
        }
        $this->title = $patch['title'] ?? $beforeTitle;
        unset($patch['title']);
        foreach (Input::object($patch['extra'] ?? [], 'extra') as $field => $value) {
            self::match(isset($allowed['extra'][$field], $type['fieldSchema']['properties'][$field])
                && $allowed['extra'][$field] === $value);
        }
        $aliases = array_fill_keys($allowed['aliases'], true);
        foreach (EntryFields::strings($patch, 'aliases') as $alias) self::match(isset($aliases[$alias]));
        $tags = array_fill_keys([...$proposal['metaTags'], ...$proposal['userTags']], true);
        foreach (KeywordTags::read(['tags' => $patch['addTags'] ?? []]) as $tag) {
            self::match(isset($tags[$tag['label']]));
        }
        $this->patch = $patch;
    }

    private static function match(bool $matches): void
    {
        if (!$matches) throw new ApiError('bangumi_source_changed');
    }

    public function draft(?string $imageId = null): array
    {
        if ($this->bookOnly) {
            return ['title' => $this->beforeTitle, 'source' => $this->source, 'book' => $this->reference([])];
        }
        $patch = $this->patch;
        if ($imageId !== null) $patch['image'] = 'attachment:'.$imageId;
        $merged = Preview::merge($this->values, $patch, $this->type['fieldSchema'], $this->title);
        Metadata::related($merged);
        $fields = Preview::fields($merged, $this->type, $this->source, KeywordTags::read($merged));
        $targets = Bibliography::targets($this->title, $fields, $this->type);
        $draft = Preview::draft($this->source, $this->values, $merged, $this->type, $this->beforeTitle, $targets);
        // A difference introduced by normalizing an unrelated field never gets a citation.
        $added = array_filter($draft['addedFields'], fn ($field) => match ($field['target']) {
            'title' => $this->title !== $this->beforeTitle,
            'image' => $imageId !== null,
            'tags' => !empty($patch['addTags']),
            'aliases' => !empty($patch['aliases']),
            default => isset($patch['extra'][substr($field['target'], 6)]),
        });

        return ['title' => $this->title, 'source' => $draft['source'],
            'book' => $this->cite && $added ? $this->reference($added) : $this->book];
    }

    private function reference(array $fields): array
    {
        $book = $this->book;
        $id = $this->item['id'];
        $kind = $this->item['kind'];
        $object = $kind.':'.$id;
        $keys = [];
        foreach ($book['bibliography'] as $row) {
            $keys[$row['key']] = true;
            if (($row['bangumi'] ?? null) === $object) $key = $row['key'];
        }
        if (!isset($key)) {
            $stem = 'bgm-'.($kind === 'character' ? 'c' : 's').$id;
            $key = $stem;
            for ($n = 2; isset($keys[$key]); ++$n) $key = $stem.'-'.$n;
            $book['bibliography'][] = ['key' => $key, 'title' => $this->item['title'] ?: 'Bangumi #'.$id,
                'publication' => 'Bangumi', 'accessed' => gmdate('Y-m-d'), 'bangumi' => $object];
        }
        // Scalar replacements supersede the former source. Each tag or alias has its own source.
        $slot = static fn (array $row): string => in_array($row['target'], ['tags', 'aliases'], true)
            ? $row['target'].':'.$row['value'] : $row['target'];
        $new = [];
        foreach ($fields as $field) {
            $new[$slot($field)] = ['key' => $key, 'target' => $field['target'], 'value' => $field['value']];
        }
        $links = array_filter($book['fieldCitations'], static fn ($row) => !isset($new[$slot($row)]));
        $book['fieldCitations'] = [...$links, ...array_values($new)];

        return Bibliography::read($book);
    }
}

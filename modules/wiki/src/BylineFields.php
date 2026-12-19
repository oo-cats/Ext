<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Post\Post;
use Local\Ext\Common\ApiError;
use WeakMap;

final class BylineFields
{
    private WeakMap $posts;

    public function __construct(private readonly Bylines $bylines, private readonly WikiWrites $writes)
    {
        $this->posts = new WeakMap();
    }

    /** Keep account IDs and editing metadata out of forum and edition resources. */
    public static function expose(array $credits): array
    {
        return array_map(static fn (array $row): array => [
            'names' => $row['names'], 'source' => $row['source'],
        ], $credits);
    }

    public function read(Post $post): array
    {
        // Internal post updates precede advancement of the approved revision in the same transaction.
        if ($this->writes->publishing() || !WikiPost::isCollaborativePost($post) || !$post->discussion->ext_wiki_head_commit_id) return [];
        $entry = $post->discussion;
        $head = (int) $entry->ext_wiki_head_commit_id;
        if (($this->posts[$post][0] ?? null) !== $head) {
            $books = [];
            try {
                $credits = $this->bylines->forEntries([$entry->id => $head], $books)[$entry->id] ?? [];
            } catch (ApiError $e) {
                // An older post may use a different formatter. Keep it readable without guessing at authors.
                if (!in_array($e->reason, ['wiki_paragraph_layout_changed', 'wiki_paragraph_source_changed', 'wiki_too_many_paragraphs'], true)) throw $e;
                $credits = [];
            }
            $this->posts[$post] = [$head, $credits, $books[$entry->id] ?? []];
        }

        return $this->posts[$post][1];
    }

    public function bibliography(Post $post): array
    {
        $this->read($post);
        return $this->posts[$post][2] ?? [];
    }

    public function decorate(Post $post, string $html): string
    {
        try {
            return Bylines::decorate($html, $this->read($post));
        } catch (ApiError $e) {
            if ($e->reason !== 'wiki_paragraph_layout_changed') throw $e;
            return $html;
        }
    }
}

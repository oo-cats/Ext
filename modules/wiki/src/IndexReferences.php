<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use DOMDocument;
use DOMXPath;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Posts\PostReferenceHandler;

final readonly class IndexReferences implements PostReferenceHandler
{
    public function __construct(private ConnectionInterface $db) {}

    public static function hasReference(string $content, bool $parsed): bool
    {
        return self::hasMarker($content) || (!$parsed && str_contains($content, '[[wiki:'));
    }

    public function sync(Post $saved, array $templateMedia = []): void
    {
        $this->syncContent((int) $saved->id, $saved->parsed_content ?? '');
    }

    public function reconcile(int $postId): void
    {
        $this->db->transaction(function () use ($postId): void {
            $post = $this->db->table('posts')->where('id', $postId)->lockForUpdate()->first(['content']);
            if ($post === null) {
                return;
            }

            $this->syncContent($postId, $post->content ?? '');
        });
    }

    private function syncContent(int $postId, string $xml): void
    {
        $links = $this->db->table('ext_wiki_links')->where('source_post_id', $postId)->where('kind', 'citation');
        $targets = self::targets($xml);
        if ($targets !== []) {
            $targets = WikiPost::discussions()->whereIntegerInRaw('id', $targets)->pluck('id')->all();
        }
        $wanted = array_fill_keys($targets, true);
        $stored = array_fill_keys((clone $links)->pluck('target_id')->all(), true);
        $removed = array_keys(array_diff_key($stored, $wanted));
        if ($removed !== []) {
            (clone $links)->whereIntegerInRaw('target_id', $removed)->delete();
        }
        $added = array_keys(array_diff_key($wanted, $stored));
        if ($added !== []) {
            $this->db->table('ext_wiki_links')->insert(array_map(static fn (int $target) => [
                'source_post_id' => $postId,
                'target_id' => $target,
                'kind' => 'citation',
            ], $added));
        }
    }

    private static function hasMarker(string $xml): bool
    {
        return str_contains($xml, '<'.Markup::INLINE_LINK.' ') || str_contains($xml, '<'.Markup::BLOCK_LINK.' ');
    }

    /** @return list<int> */
    public static function targets(string $xml): array
    {
        if (!self::hasMarker($xml)) {
            return [];
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            return [];
        }
        $targets = [];
        $links = (new DOMXPath($document))->query('//'.Markup::INLINE_LINK.'[not(string(@variant))] | /r/'.Markup::BLOCK_LINK);
        foreach ($links as $tag) {
            $id = (int) $tag->getAttribute('entry');
            if ($id > 0 && $id <= Markup::MAX_ENTRY_ID) {
                $targets[$id] = true;
            }
        }

        return array_keys($targets);
    }
}

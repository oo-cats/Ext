<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Foundation\Config;
use Local\Ext\Posts\Documents\DocumentLinks;
use Local\Ext\Common\Input;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Posts\PostReferenceHandler;

final readonly class IndexReferences implements PostReferenceHandler
{
    public function __construct(private ConnectionInterface $db, private ?Config $site = null) {}

    public static function hasReference(string $content, bool $parsed): bool
    {
        return str_contains($content, '<EXTWIKI') || str_contains($content, '<URL')
            || (!$parsed && (str_contains($content, '[[wiki:') || str_contains($content, '[[ref:') || str_contains($content, '/d/')));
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

            // This repair is also called by the earlier direct-link migration.
            $this->syncContent($postId, $post->content ?? '', $this->db->getSchemaBuilder()->hasTable('ext_wiki_reference_uses'));
        });
    }

    private function syncContent(int $postId, string $xml, bool $includeCodes = true): void
    {
        $refs = DocumentLinks::references($xml, (string) $this->site?->url());
        if ($includeCodes) {
            $uses = $this->db->table('ext_wiki_reference_uses')->where('source_post_id', $postId);
            $stored = $uses->pluck('code')->all();
            $removed = array_diff($stored, $refs['codes']);
            if ($removed) $uses->whereIn('code', $removed)->delete();
            $added = array_diff($refs['codes'], $stored);
            if ($added) {
                $this->db->table('ext_wiki_reference_uses')->insert(array_map(
                    static fn ($code) => ['source_post_id' => $postId, 'code' => $code], array_values($added)));
            }
        }

        $links = $this->db->table('ext_wiki_links')->where('source_post_id', $postId)->where('kind', 'citation');
        $wanted = [];
        foreach ($refs['targets'] as $link) {
            $wanted[$link['id']][] = $link['anchor'];
        }
        if ($wanted !== []) {
            $visibleTargets = WikiPost::discussions()->whereIntegerInRaw('id', array_keys($wanted))->pluck('id')->all();
            $wanted = array_intersect_key($wanted, array_flip($visibleTargets));
        }
        $stored = (clone $links)->pluck('anchors', 'target_id')->all();
        $removed = array_keys(array_diff_key($stored, $wanted));
        if ($removed !== []) {
            (clone $links)->whereIntegerInRaw('target_id', $removed)->delete();
        }
        $rows = [];
        foreach ($wanted as $target => $anchors) {
            sort($anchors, SORT_STRING);
            $value = Input::json($anchors);
            if (($stored[$target] ?? null) !== $value) {
                $rows[] = ['source_post_id' => $postId, 'target_id' => $target, 'kind' => 'citation', 'anchors' => $value];
            }
        }
        if ($rows !== []) {
            $this->db->table('ext_wiki_links')->upsert($rows, ['source_post_id', 'kind', 'target_id'], ['anchors']);
        }
    }

    public static function targets(string $xml): array
    {
        return array_values(array_unique(array_column(DocumentLinks::references($xml)['targets'], 'id')));
    }
}

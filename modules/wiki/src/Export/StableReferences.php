<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use DOMDocument;
use DOMXPath;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\DocumentLinks;
use Local\Ext\Wiki\Bylines;
use Local\Ext\Wiki\Metadata;
use Local\Ext\Wiki\ArticleDocument;
use Local\Ext\Wiki\WikiPost;
use s9e\TextFormatter\Configurator;

final readonly class StableReferences
{
    private const TABLE = 'ext_wiki_references';
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private ConnectionInterface $db, private Bylines $bylines) {}

    public static function configure(Configurator $config): void
    {
        $tag = $config->Preg->replace(
            '~\[\[ref:(?<code>[A-Z2-9]{6})(?:\|(?<label>[^\[\]|\r\n]{1,160}))?\]\]~u',
            '<span class="ExtWiki-stable" data-code="{@code}" data-label="{@label}">'
            .'<xsl:choose><xsl:when test="@label"><xsl:value-of select="@label"/></xsl:when>'
            .'<xsl:otherwise><xsl:value-of select="@code"/></xsl:otherwise></xsl:choose></span>',
            'EXTWIKIREF'
        );
        $tag->attributes['label']->required = false;
    }

    /** A deleted target must not be rebound automatically if a future author reuses its local name. */
    public static function detachMissing(ConnectionInterface $db, int $entry, array $snapshot): void
    {
        $query = $db->table(self::TABLE)->where('discussion_id', $entry)->whereNotNull('anchor');
        $bound = (clone $query)->lockForUpdate()->pluck('anchor')->all();
        if (!$bound) return;
        $missing = array_diff($bound, array_column(DocumentLinks::headings(Metadata::body($snapshot['content'], !ArticleDocument::matches($snapshot))), 'anchor'),
            array_column($snapshot['paragraphs'], 'id'));
        if ($missing) {
            // Keep the source for manual transfer or retirement. Invalidate stale manager windows.
            $query->whereIn('anchor', $missing)->increment('version', 1, ['anchor' => null, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        }
    }

    /** Collect addressable targets from the approved Wiki source, never from a proposal. */
    private function targets(iterable $entries, ?array $paragraphEntries = null): array
    {
        $heads = $targets = [];
        foreach ($entries as $entry) {
            if (!$entry->ext_wiki_head_commit_id || !$entry->firstPost) continue;
            if ($paragraphEntries === null || isset($paragraphEntries[$entry->id])) {
                $heads[$entry->id] = (int) $entry->ext_wiki_head_commit_id;
            }
            foreach (DocumentLinks::headings(Metadata::body($entry->firstPost->content, WikiPost::isDiscussion($entry))) as $heading) {
                $targets[$entry->id][$heading['anchor']] = $heading['title'];
            }
        }
        foreach ($this->bylines->forEntries($heads) as $id => $paragraphs) {
            $i = 0;
            foreach ($paragraphs as $anchor => $_) $targets[$id][$anchor] = '段落 '.(++$i);
        }
        return $targets;
    }

    private function visible(User $actor)
    {
        return $this->db->table(self::TABLE.' as r')->join('discussions as d', 'd.id', '=', 'r.discussion_id')
            ->whereNotNull('r.anchor')
            ->whereIn('r.discussion_id', WikiPost::collaborativeDiscussions($actor)->select('discussions.id'))
            ->select(['r.code', 'r.discussion_id', 'r.anchor', 'r.version', 'd.title']);
    }

    public function search(User $actor, string $term): array
    {
        $rows = $this->visible($actor);
        if ($term !== '') {
            $rows->where(static function ($query) use ($term): void {
                $query->where('r.code', 'like', addcslashes(strtoupper($term), '%_\\').'%')
                    ->orWhere('d.title', 'like', '%'.addcslashes($term, '%_\\').'%')
                    ->orWhere('r.anchor', 'like', addcslashes($term, '%_\\').'%');
            });
        }
        return array_values($this->describe($actor, $rows->orderByDesc('r.updated_at')->limit(20)->get()));
    }

    public function resolve(User $actor, array $codes): array
    {
        $items = [];
        foreach (array_chunk(array_unique($codes), 50) as $chunk) {
            $items += $this->describe($actor, $this->visible($actor)->whereIn('r.code', $chunk)->get());
        }
        return $items;
    }

    private function describe(User $actor, $rows): array
    {
        if ($rows->isEmpty()) return [];
        $entries = WikiPost::collaborativeDiscussions($actor)->whereIntegerInRaw('discussions.id', $rows->pluck('discussion_id')->all())
            ->with('firstPost')->get();
        $paragraphEntries = [];
        foreach ($rows as $row) {
            if (preg_match('/^p-[a-f0-9]{16}$/D', $row->anchor)) $paragraphEntries[$row->discussion_id] = true;
        }
        $targets = $this->targets($entries, $paragraphEntries);
        $items = [];
        foreach ($rows as $row) {
            $label = $targets[$row->discussion_id][$row->anchor] ?? null;
            if ($label === null) continue;
            $items[$row->code] = ['code' => $row->code, 'entry' => (string) $row->discussion_id,
                'title' => $row->title, 'anchor' => $row->anchor, 'label' => $label, 'version' => (int) $row->version];
        }
        return $items;
    }

    public function choices(User $actor, string $entryId): array
    {
        $entry = WikiPost::collaborativeDiscussions($actor)->with('firstPost')->findOrFail($entryId);
        $targets = [];
        foreach ($this->targets([$entry])[$entryId] ?? [] as $anchor => $label) {
            $targets[] = compact('anchor', 'label');
        }
        $existing = $this->db->table(self::TABLE)->where('discussion_id', $entryId)
            ->orderBy('anchor')->get(['code', 'anchor', 'version'])->all();
        return ['entry' => $entryId, 'revisionId' => (int) $entry->ext_wiki_head_commit_id,
            'title' => $entry->title, 'targets' => $targets, 'existing' => $existing];
    }

    private static function code(): string
    {
        $value = '';
        for ($i = 0; $i < 6; $i++) $value .= self::ALPHABET[random_int(0, 31)];
        return $value;
    }

    public function change(User $actor, ?string $code, array $body): array
    {
        if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
        return $this->db->transaction(function () use ($actor, $code, $body): array {
            $query = $this->db->table(self::TABLE);
            $now = gmdate('Y-m-d H:i:s');
            if ($code !== null) {
                $old = (clone $query)->where('code', $code)->lockForUpdate()->first();
                if (!$old || !$old->discussion_id) throw new ApiError('reference_unavailable', 404);
                if (Input::integer($body['version'] ?? null, 'version') !== (int) $old->version) {
                    throw new ApiError('reference_changed', 409);
                }
                WikiPost::collaborativeDiscussions($actor)->whereKey($old->discussion_id)->lockForUpdate()->firstOrFail();
                if (($body['retire'] ?? false) === true) {
                    Input::fields($body, ['version', 'retire']);
                    $query->where('code', $code)->update(['discussion_id' => null, 'anchor' => null,
                        'version' => $old->version + 1, 'updated_at' => $now]);
                    return ['code' => $code, 'retired' => true];
                }
            }
            $fields = ['entry', 'anchor', 'revisionId'];
            if ($code !== null) $fields[] = 'version';
            Input::fields($body, $fields, $fields);
            $id = Input::id($body['entry'], 'entry');
            $anchor = Input::text($body['anchor'], 'anchor', 80);
            $head = Input::integer($body['revisionId'], 'revisionId', 1, PHP_INT_MAX);
            $entry = WikiPost::collaborativeDiscussions($actor)->with('firstPost')->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($head !== (int) $entry->ext_wiki_head_commit_id) throw new ApiError('reference_changed', 409);
            if (!isset($this->targets([$entry])[$id][$anchor])) Input::bad('anchor', 'reference_target_missing');
            $target = ['discussion_id' => $id, 'anchor' => $anchor];
            $current = (clone $query)->where($target)->lockForUpdate()->first();
            if ($current) {
                if ($code !== null && $current->code !== $code) throw new ApiError('reference_in_use', 409);
                return ['code' => $current->code, 'version' => (int) $current->version];
            }
            if ($code !== null) {
                $query->where('code', $code)->update($target + ['updated_at' => $now, 'version' => $old->version + 1]);
                return ['code' => $code, 'version' => $old->version + 1];
            }
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $fresh = self::code();
                if ($query->insertOrIgnore($target + ['code' => $fresh, 'updated_at' => $now])) {
                    return ['code' => $fresh, 'version' => 1];
                }
            }
            throw new ApiError('reference_conflict', 409);
        }, 3);
    }

    /** Resolve one BFS layer in batches. Formatter XML stays intact for the byline fingerprint check. */
    public function expand(User $actor, iterable $batch, string $forum): array
    {
        $contents = [];
        foreach ($batch as $entry) $contents[$entry->id] = $entry->firstPost?->parsed_content ?? '';
        return $this->expandContent($actor, $contents, $forum);
    }

    public function expandContent(User $actor, array $contents, string $forum): array
    {
        $links = $codes = [];
        foreach ($contents as $id => $content) {
            $refs = DocumentLinks::references($content, $forum);
            $links[$id] = $refs;
            foreach ($refs['codes'] as $code) {
                $codes[$code] = $code;
                if (count($codes) > ExportPlan::MAX_REFERENCES) throw new ApiError('export_scope_too_large', 422);
            }
        }
        $found = $this->resolve($actor, array_values($codes));
        $expanded = [];
        foreach ($links as $entry => $refs) {
            $targets = $refs['targets'];
            $stable = [];
            foreach ($refs['codes'] as $code) {
                if (!isset($found[$code])) continue;
                $ref = $stable[$code] = $found[$code];
                $targets[] = ['id' => (int) $ref['entry'], 'anchor' => $ref['anchor']];
            }
            $expanded[$entry] = [$targets, $stable];
        }
        return $expanded;
    }

    /** Materialize the approved destination after attribution and before PrintDocument renders either format. */
    public static function freeze(string $html, array $resolved, bool &$missing): string
    {
        $missing = false;
        if (!str_contains($html, 'ExtWiki-stable')) return $html;
        $doc = new DOMDocument();
        $doc->loadHTML('<html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        foreach ((new DOMXPath($doc))->query('//span[@class="ExtWiki-stable"]') as $node) {
            $item = $resolved[$node->getAttribute('data-code')] ?? null;
            if (!$item) {
                $missing = true;
                $node->parentNode->replaceChild($doc->createTextNode('引用不可用'), $node);
                continue;
            }
            $node->setAttribute('class', 'ExtWiki-reference');
            $node->setAttribute('data-entry', $item['entry']);
            $node->setAttribute('data-anchor', $item['anchor']);
            $label = $node->getAttribute('data-label');
            $node->textContent = $label !== '' ? $label : $item['label'];
        }
        $html = '';
        foreach ($doc->getElementsByTagName('body')->item(0)->childNodes as $node) $html .= $doc->saveHTML($node);
        return $html;
    }
}

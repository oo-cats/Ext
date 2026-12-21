<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Formatter\Formatter;
use Flarum\Post\CommentPost;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Posts\Documents\DocumentLinks;
use Local\Ext\Wiki\Export\Editions;
use Local\Ext\Wiki\Export\ReaderIndex;

final class DocumentSearchApi extends Api
{
    private const BATCH = 10;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Tokens $tokens,
        private readonly Formatter $formatter,
        private readonly Bylines $bylines,
        private readonly Editions $editions,
        private readonly SearchTerms $terms,
    ) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        Input::fields($body, []);
        $filters = isset($query['edition']) ? ['edition'] : ['type', 'tagId', 'tags'];
        Input::fields($query, [...$filters, 'q', 'entryId', 'limit', 'cursor'], ['q']);
        $query['q'] = trim(Input::text($query['q'], 'q', 100));
        if (isset($query['entryId'])) Input::id($query['entryId'], 'entryId');
        $limit = Input::integer((int) Input::id($query['limit'] ?? '20', 'limit'), 'limit', 1, 20);

        // One MySQL snapshot for permission checks, the first post and its approved paragraph identifiers.
        return $this->db->transaction(fn () => isset($query['edition'])
            ? $this->edition($actor, $query) : $this->current($actor, $query, $limit));
    }

    private function edition(User $actor, array $query): JsonResponse
    {
        $id = Input::text($query['edition'], 'edition', 32);
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) Input::bad('edition');
        $edition = $this->editions->load($actor, $id);
        $titles = [];
        foreach (Input::decode($edition->outline) as $chapter) {
            foreach ($chapter['items'] as $entry) {
                $titles[$entry['id']] = $entry['title'];
            }
        }

        // These blocks and anchors belong to the frozen edition, including its per-book title overrides.
        $rows = $this->db->table('ext_wiki_read_blocks')->where('edition_id', $id)
            ->when(isset($query['entryId']), fn ($q) => $q->where('entry_id', $query['entryId']))
            ->whereRaw('LOCATE(?, body) > 0', [$query['q']])
            ->select('id', 'entry_id', 'target')
            ->selectRaw('SUBSTRING(body, GREATEST(1, CAST(LOCATE(?, body) AS SIGNED) - 35), 160) AS snippet', [$query['q']]);
        [$results, $cursor] = $this->tokens->page($rows, $query, 'wiki-edition-search:'.($actor->id ?? 0));
        $credits = ReaderIndex::replyCredits($this->db, $id, $results);
        $items = [];
        foreach ($results as $row) {
            if (!isset($titles[$row->entry_id])) continue;
            $items[] = ['id' => (string) $row->id, 'entryId' => (string) $row->entry_id,
                'title' => $titles[$row->entry_id], 'anchor' => $row->target, 'snippet' => $row->snippet,
                'replyCredit' => $credits[$row->target] ?? null];
        }
        return $this->response($items, meta: ['nextCursor' => $cursor, 'edition' => [
            'id' => $edition->id, 'number' => (int) $edition->number, 'title' => $edition->title,
        ]]);
    }

    private function current(User $actor, array $query, int $limit): JsonResponse
    {
        if (array_key_exists('tags', $query)) {
            if (($query['type'] ?? null) !== WikiDocument::TYPE) Input::bad('tags');
            $query['tags'] = array_column(KeywordTags::read($query, KeywordTags::MAX_FILTERS), 'key');
            sort($query['tags'], SORT_STRING);
        }
        $filters = $query;
        unset($filters['cursor'], $filters['limit']);
        ksort($filters);
        $scope = 'wiki-search:'.($actor->id ?? 0).':'.hash('sha256', Input::json($filters));
        $cursor = isset($query['cursor']) ? $this->tokens->unpack($scope, $query['cursor'], 'cursor', 'invalid_cursor') : null;
        $docs = WikiPost::collaborativeDiscussions($actor)->whereNotNull('discussions.ext_wiki_head_commit_id');
        WikiRevisionIndex::visible($docs->getQuery(), $actor, 'discussions.ext_wiki_head_commit_id');
        if ($cursor) $docs->where('discussions.id', '<=', $cursor['entry']);
        if (isset($query['entryId'])) $docs->whereKey($query['entryId']);
        if (isset($query['type'])) {
            $docs->where('discussions.ext_document_type', Input::option($query['type'], 'type', WikiPost::COLLABORATIVE_TYPES));
        }
        if (isset($query['tagId'])) {
            $tag = Input::id($query['tagId'], 'tagId');
            $docs->whereHas('tags', static fn ($q) => $q->whereVisibleTo($actor)->where('tags.id', $tag));
        }
        $this->terms->filterTags($docs, $query['tags'] ?? []);
        $term = $query['q'];
        // Inline formatting can split a visible word across XML nodes. Reject impossible matches in SQL,
        // then compare the complete literal phrase against rendered text only, never raw XML or front matter.
        preg_match_all('/[\p{L}\p{N}]/u', $term, $letters);
        $chars = array_values(array_unique($letters[0]));
        if ($chars) {
            $samples = array_unique([$chars[0], $chars[intdiv(count($chars), 2)], end($chars)]);
            $docs->where(static function ($q) use ($term, $samples): void {
                $q->whereRaw('LOCATE(?, title) > 0', [$term])->orWhereExists(static function ($p) use ($samples): void {
                    $p->selectRaw('1')->from('posts')->whereColumn('posts.id', 'discussions.first_post_id');
                    foreach ($samples as $char) $p->whereRaw('LOCATE(?, content) > 0', [$char]);
                });
            });
        }
        $rows = $docs->with('firstPost')->orderByDesc('discussions.id')->limit(self::BATCH + 1)->get();
        $batch = $rows->take(self::BATCH);
        $credits = $this->bylines->forEntries($batch->pluck('ext_wiki_head_commit_id', 'id')->all());
        $items = [];
        foreach ($batch as $entry) {
            if (!$entry->firstPost instanceof CommentPost) continue;
            $id = (string) $entry->id;
            $revision = (string) $entry->ext_wiki_head_commit_id;
            $start = $cursor && $cursor['entry'] === $id && $cursor['revision'] === $revision ? $cursor['index'] : 0;
            $entry->firstPost->setRelation('discussion', $entry);
            foreach ($this->blocks($entry->firstPost, $entry->title, $credits[$id] ?? []) as $index => [$anchor, $text]) {
                if ($index < $start) continue;
                $position = mb_stripos($text, $term);
                if ($position === false) continue;
                if (count($items) >= $limit) {
                    $next = $this->tokens->pack($scope, ['entry' => $id, 'revision' => $revision, 'index' => $index]);
                    return $this->response($items, meta: ['nextCursor' => $next]);
                }
                $items[] = ['id' => $id.':'.$revision.':'.$index, 'entryId' => $id, 'revisionId' => $revision,
                    'title' => $entry->title, 'type' => $entry->ext_document_type, 'anchor' => $anchor,
                    'snippet' => mb_substr($text, max(0, $position - 35), 160)];
            }
        }
        $next = $rows[self::BATCH] ?? null;
        return $this->response($items, meta: ['nextCursor' => $next ? $this->tokens->pack($scope, [
            'entry' => (string) $next->id, 'revision' => (string) $next->ext_wiki_head_commit_id, 'index' => 0,
        ]) : null]);
    }

    /** Only emit paragraph links the forum renderer accepts for this exact published version. */
    private function blocks(CommentPost $post, string $title, array $credits): \Generator
    {
        yield ['', $title];
        try {
            $html = Bylines::decorate($this->formatter->render($post->parsed_content, $post), $credits);
            [$body] = Paragraphs::html($html);
        } catch (ApiError $error) {
            if ($error->reason !== 'wiki_paragraph_layout_changed') throw $error;
            return;
        }
        $heading = 0;
        foreach ($body->childNodes as $node) {
            if (!$node instanceof \DOMElement) continue;
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if (preg_match('/^h[1-6]$/D', $node->tagName)) {
                $anchor = 'ext-toc-'.$post->id.'-'.(++$heading);
                if (preg_match('/\s+\{#('.DocumentLinks::ANCHOR.')\}$/D', $text, $match)) {
                    $anchor = $match[1];
                    $text = substr($text, 0, -strlen($match[0]));
                }
            } else {
                $anchor = $node->getAttribute('id');
                if (!isset($credits[$anchor])) continue;
            }
            yield [$anchor, $text];
        }
    }
}

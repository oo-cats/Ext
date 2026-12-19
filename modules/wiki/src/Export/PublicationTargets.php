<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

/** Search writable chapters across manuscripts without loading entries or frozen publication data. */
final class PublicationTargets extends Api
{
    private const PAGE_SIZE = 24;

    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens,
        private readonly Manuscripts $manuscripts, private readonly CatalogueGrants $grants) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        Input::fields($body, []);
        Input::fields($query, ['q', 'cursor', 'from', 'chapter'], isset($query['from']) || isset($query['chapter']) ? ['from', 'chapter'] : []);
        $q = trim(Input::text($query['q'] ?? '', 'q', 120, true));
        $from = isset($query['from']) ? (int) Input::id($query['from'], 'from') : null;
        $chapter = $from ? Input::text($query['chapter'], 'chapter', 48) : null;

        $grammar = $this->db->getQueryGrammar();
        $draft = $grammar->wrap('m.draft');
        $alias = $grammar->wrapTable('s');
        $sections = $this->db->raw("JSON_TABLE($draft, '$.selection.chapters[*]' COLUMNS (
            ordinal FOR ORDINALITY, chapter VARCHAR(48) PATH '$.id', heading VARCHAR(200) PATH '$.title'
        )) AS $alias");
        $targets = $this->db->table(Manuscripts::TABLE.' as m')
            ->join('ext_wiki_catalogues as p', 'p.id', '=', 'm.catalogue_id')
            ->whereIn('m.state', Manuscripts::OPEN_STATES)->whereNull('m.lease');
        if (!$actor->isAdmin()) {
            $targets->join(CatalogueGrants::TABLE.' as g', static fn ($join) => $join
                ->on('g.catalogue_id', '=', 'm.catalogue_id')->where('g.user_id', '=', $actor->id));
            $chapters = $grammar->wrap('g.chapters');
            $targets->where(static fn ($where) => $where->where('g.can_edit', true)
                ->orWhereRaw("JSON_CONTAINS($chapters, JSON_QUOTE($alias.chapter))"));
        }
        $targets->crossJoin($sections);
        if ($from) {
            $publication = $this->manuscripts->parent($from);
            $this->grants->requireDraft($actor, $publication);
            $targets->where('m.catalogue_id', $publication)->where('m.id', '<>', $from)
                ->whereRaw("BINARY $alias.chapter = ?", [$chapter])
                ->whereNull('m.proof_id')->where('m.automatic', false)->whereNull('m.locked_at');
        }
        Manuscripts::matchTitles($targets, $q, includeChapter: true);

        $scope = 'publication-targets:'.$actor->id.':'.hash('sha256', Input::json([$q, $from, $chapter]));
        if (isset($query['cursor'])) {
            [$id, $ordinal] = $this->tokens->unpack($scope, $query['cursor'], 'cursor', 'invalid_cursor');
            $targets->where(static fn ($where) => $where->where('m.id', '<', $id)
                ->orWhere(static fn ($row) => $row->where('m.id', $id)->where('s.ordinal', '>', $ordinal)));
        }
        $rows = $targets->orderByDesc('m.id')->orderBy('s.ordinal')->limit(self::PAGE_SIZE + 1)->get([
            'm.id', 'm.title', 'm.label', 'm.issue_date', 'm.version', 'm.head_id', 'm.catalogue_id', 'p.title as publication',
            's.ordinal', 's.chapter', 's.heading', 'm.proof_id', 'm.automatic', 'm.locked_at', 'm.state', 'm.lease',
        ]);
        $more = $rows->count() > self::PAGE_SIZE;
        $page = $rows->take(self::PAGE_SIZE);
        $items = $page->map(static fn ($row) => [
            'id' => $row->id.'/'.$row->chapter,
            'publication' => ['id' => (string) $row->catalogue_id, 'title' => $row->publication],
            'manuscript' => ['id' => (string) $row->id, 'title' => $row->title, 'label' => $row->label,
                'issueDate' => $row->issue_date, 'version' => (int) $row->version, 'revisionId' => (int) $row->head_id,
                'quick' => Manuscripts::quick($row)],
            'chapter' => ['id' => $row->chapter, 'title' => $row->heading, 'position' => (int) $row->ordinal],
        ])->all();
        $last = $page->last();
        return $this->response($items, meta: ['nextCursor' => $more ? $this->tokens->pack($scope, [$last->id, $last->ordinal]) : null]);
    }
}

<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

final readonly class Manuscripts
{
    public const TABLE = 'ext_wiki_manuscripts';
    public const OPEN_STATES = ['editing', 'held', 'ready', 'rendering', 'failed'];

    public function __construct(private ConnectionInterface $db, private RevisionHistory $history,
        private PdfTemplates $templates, private CatalogueGrants $grants) {}

    public function parent(int $id): int
    {
        return $this->db->table(self::TABLE)->where('id',$id)->value('catalogue_id')
            ?? throw new ApiError('manuscript_missing',404);
    }

    /** The publication is already locked. A calendar slot can be opened ahead of time. */
    public function create(User $actor, object $book, array $values = []): object
    {
        $table = $this->db->table(self::TABLE);
        if (isset($values['slot_key'])) {
            $opened = (clone $table)->where(['catalogue_id'=>$book->id,'slot_key'=>$values['slot_key']])->first();
            if ($opened) return $opened;
        }
        $revision = (int) ($values['revision_id'] ?? $book->head_id);
        $defaults = $this->history->get(Catalogues::KIND,(string)$book->id,$revision)['snapshot'];
        $selection = $defaults['selection'];
        $draft = ['selection'=>$selection];
        $template = $values['template'] ?? Input::json($this->templates->freeze($selection['template']));
        $id = $table->insertGetId($values + [
            'catalogue_id'=>$book->id, 'revision_id'=>$revision, 'title'=>$selection['title'],
            'template'=>$template, 'schedule'=>'{}', 'draft'=>Input::json($draft),
        ]);
        $head = $this->history->publish(IssueDesk::KIND,(string)$id,$draft,$actor->id);
        $table->where('id',$id)->update(['head_id'=>$head]);
        return $table->where('id',$id)->first();
    }

    public static function date(mixed $input): ?string
    {
        if ($input === null || $input === '') return null;
        $date = Input::text($input,'date',10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)substr($date,5,2),(int)substr($date,8), (int)substr($date,0,4))) {
            Input::bad('date');
        }
        return $date;
    }

    public static function quick(object $row): ?string
    {
        if ($row->lease || !in_array($row->state, self::OPEN_STATES, true)) return null;
        return $row->proof_id || $row->automatic || $row->locked_at ? 'suggest' : 'add';
    }

    private static function summary(object $row, array $access): array
    {
        $chapters = [];
        if ($access['edit'] || $access['chapters']) {
            foreach (Input::decode($row->draft)['selection']['chapters'] as $chapter) {
                if ($access['edit'] || in_array($chapter['id'],$access['chapters'],true)) {
                    $chapters[] = ['id'=>$chapter['id'],'title'=>$chapter['title']];
                }
            }
        }
        return ['id'=>(string)$row->id,'title'=>$row->title,'label'=>$row->label,'issueDate'=>$row->issue_date,
            'state'=>$row->state,'version'=>(int)$row->version,'revisionId'=>(int)$row->head_id,'chapters'=>$chapters,
            'quick'=>$chapters ? self::quick($row) : null,'editionId'=>$row->current_id,'editionNumber'=>$row->edition_number,
            'automatic'=>(bool)$row->automatic];
    }

    /** Counts and filtered results use the same rights and never read draft or frozen JSON. */
    private function work(User $actor, bool $actionable): Builder
    {
        $rows = $this->db->table(self::TABLE.' as m');
        $admin = $actor->isAdmin();
        if (!$admin) {
            $rows->join(CatalogueGrants::TABLE.' as g', 'g.catalogue_id', '=', 'm.catalogue_id')
                ->where('g.user_id', $actor->id);
        }
        if (!$actionable) return $rows;
        return $rows->where(function ($query) use ($admin) {
            $query->where(fn ($q) => $q->where('m.state','ready')->where('m.automatic',false)
                ->when(!$admin, fn ($r) => $r->where('g.can_publish',true)))
                ->orWhere(fn ($q) => $q->whereIn('m.state',['failed','held'])
                    ->when(!$admin, fn ($r) => $r->where(fn ($g) => $g->where('g.can_edit',true)->orWhere('g.can_publish',true))));
        });
    }

    public function taskCounts(User $actor): array
    {
        return $this->work($actor,true)->select('m.state')->selectRaw('COUNT(*) AS total')
            ->groupBy('m.state')->pluck('total','state')->all() + ['ready'=>0,'failed'=>0,'held'=>0];
    }

    /** Shared by the desk and the chapter picker. Treat wildcards in titles literally. */
    public static function matchTitles(Builder $rows, string $term, bool $includeChapter = false): void
    {
        if ($term === '') return;
        $columns = ['p.title', 'm.title', 'm.label', 'm.issue_date'];
        if ($includeChapter) $columns[] = 's.heading';
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $rows->where(static function (Builder $where) use ($columns, $pattern): void {
            foreach ($columns as $column) {
                $where->orWhereRaw($where->getGrammar()->wrap($column)." LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    public function search(User $actor, array $query): array
    {
        Input::fields($query,['task','q','before','counts']);
        $counts = Input::option($query['counts'] ?? '0','counts',['0','1']) === '1';
        $task = Input::option($query['task'] ?? 'all','task',['all','ready','held','failed']);
        $term = trim(Input::text($query['q'] ?? '', 'q', 120, true));
        $before = isset($query['before']) ? (int)Input::id($query['before'],'before') : null;
        $rows = $this->work($actor, $task !== 'all')->join('ext_wiki_catalogues as p','p.id','=','m.catalogue_id')
            ->leftJoin('ext_wiki_editions as e','e.id','=','m.current_id')
            ->when($task !== 'all', fn ($q) => $q->where('m.state',$task))
            ->when($before, fn ($q) => $q->where('m.id','<',$before));
        self::matchTitles($rows, $term);
        $page = $rows->orderByDesc('m.id')->limit(25)->get(['m.id','m.label','m.title','m.state','m.issue_date',
            'm.current_id','m.automatic','e.number','m.catalogue_id','p.title as publication']);
        return ['admin'=>$actor->isAdmin(),
            'items'=>$page->take(24)->map(static fn ($row) => [
                'id'=>(string)$row->id, 'title'=>$row->title, 'label'=>$row->label, 'issueDate'=>$row->issue_date,
                'state'=>$row->state, 'automatic'=>(bool)$row->automatic, 'editionId'=>$row->current_id,
                'editionNumber'=>$row->number, 'catalogueId'=>(string)$row->catalogue_id, 'publication'=>$row->publication,
            ])->all(),
            'next'=>count($page)>24 ? (string)$page[23]->id : null,
        ] + ($counts ? ['tasks'=>$this->taskCounts($actor)] : []);
    }

    /** Bound the dashboard by publication count and manuscript count, without loading any frozen pages. */
    public function summaries(array $access, ?int $before = null, int $limit = 4): array
    {
        if (!$access) return [];
        $query = $this->db->table(self::TABLE.' as m');
        if (count($access) === 1) {
            // Seek directly into the (catalogue_id, id) index for a single publication's history.
            $query->where('m.catalogue_id', array_key_first($access))
                ->when($before, fn ($q) => $q->where('m.id','<',$before))->limit($limit);
        } else {
            $ranked = $this->db->table(self::TABLE)->select(['id','catalogue_id'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY catalogue_id ORDER BY id DESC) AS ordinal')
                ->whereIn('catalogue_id',array_keys($access))->when($before,fn ($q)=>$q->where('id','<',$before));
            $query->joinSub($ranked,'r','r.id','=','m.id')->where('r.ordinal','<=',$limit);
        }
        $rows = $query->leftJoin('ext_wiki_editions as e','e.id','=','m.current_id')->orderByDesc('m.id')
            ->get(['m.id','m.catalogue_id','m.title','m.label','m.issue_date','m.state','m.version','m.head_id','e.number as edition_number',
                'm.draft','m.proof_id','m.automatic','m.locked_at','m.current_id','m.lease']);
        $result = [];
        foreach ($rows as $row) $result[$row->catalogue_id][] = self::summary($row,$access[$row->catalogue_id]);
        return $result;
    }

    public function listing(User $actor, int $id, ?int $before): array
    {
        $access = $this->grants->requireDraft($actor,$id);
        $items = $this->summaries([$id=>$access],$before,25)[$id] ?? [];
        $next = count($items)>24 ? $items[23]['id'] : null;
        return ['items'=>array_slice($items,0,24),'next'=>$next];
    }
}

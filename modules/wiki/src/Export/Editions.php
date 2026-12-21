<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Editions
{
    public function __construct(private ConnectionInterface $db, private ExportJobs $jobs, private CatalogueGrants $grants) {}

    /** Shared visibility predicate for discovery, direct links, search, corrections and downloads. */
    public static function released(ConnectionInterface $db)
    {
        return $db->table('ext_wiki_manuscripts as i')
            ->join('ext_wiki_catalogues as c', 'c.id', '=', 'i.catalogue_id')
            ->join('ext_wiki_editions as e', 'e.manuscript_id', '=', 'i.id')
            ->join('ext_document_exports as j', 'j.id', '=', 'e.id')
            ->whereColumn('e.catalogue_id', 'i.catalogue_id')
            ->whereNotNull('e.published_at')->whereNull('e.withdrawn_at')
            ->where('j.status', 'ready')->whereNotNull('e.pdf_hash')->whereNull('j.chapter_of')
            ->select(['e.id', 'e.design', 'e.manuscript_id', 'e.published_at', 'e.catalogue_id',
                'e.number', 'e.access_scope', 'e.chapter_files', 'i.current_id', 'i.issue_date', 'j.title']);
    }

    public static function presentation(object $row): array
    {
        $design = Input::decode($row->design);
        $scope = Input::decode($row->access_scope);
        $date = $design['issueDate'] ?? $row->issue_date;
        return ['manuscriptId' => (string) $row->manuscript_id, 'issueDate' => $date, 'issueLabel' => $design['issueLabel'] ?? '',
            'coverUrl' => isset($scope['cover']) ? resolve(\Flarum\Http\UrlGenerator::class)->to('api')->path('ext/wiki/releases/'.$row->id.'/cover?thumb=1') : null]
            + array_intersect_key($design, array_flip(['web', 'intro', 'featured', 'style', 'cover', 'replyCount']));
    }

    private static function summary(object $row): array
    {
        return self::presentation($row) + [
            'note'=>$row->note, 'publishedAt'=>Input::iso($row->published_at), 'id'=>$row->id,
            'catalogueId'=>(string)$row->catalogue_id, 'revisionId'=>(int)$row->revision_id,
            'number'=>(int)$row->number, 'title'=>$row->title, 'current'=>$row->current_id === $row->id,
            'status'=>$row->status, 'createdAt'=>Input::iso($row->created_at),
        ];
    }

    private function query()
    {
        return self::released($this->db)->addSelect(['e.note', 'e.revision_id', 'e.pdf_hash', 'j.status', 'j.created_at']);
    }

    /** All versions of a manuscript share a date. A second issue can reuse the same version number. */
    public function listing(User $actor, ?int $catalogue, ?string $before, bool $manage, ?int $manuscript = null): array
    {
        $rights = $catalogue ? $this->grants->access($actor, $catalogue) : [];
        $canEdit = !empty($rights['edit']) || !empty($rights['chapters']);
        $publish = !empty($rights['publish']);
        $canManage = $catalogue ? ($canEdit || $publish) : $this->grants->hasAny($actor);
        $query = $this->query()->when($catalogue, fn ($q)=>$q->where('e.catalogue_id', $catalogue))
            ->when(!$catalogue, fn ($q)=>$q->whereColumn('e.id','c.current_id'))
            ->when($manuscript, fn ($q)=>$q->where('i.id',$manuscript))
            ->orderByDesc('i.issue_date')->orderByDesc('i.id')->orderByDesc('e.number')->limit(25);
        $cursor = null;
        if ($before !== null) {
            if (!preg_match('/^[a-f0-9]{32}$/D', $before)) Input::bad('before');
            $cursor = $this->db->table('ext_wiki_editions as e')->join('ext_wiki_manuscripts as i','i.id','=','e.manuscript_id')
                ->whereNotNull('e.published_at')->where('e.id',$before)
                ->when($catalogue, fn ($q)=>$q->where('e.catalogue_id',$catalogue))
                ->when($manuscript, fn ($q)=>$q->where('i.id',$manuscript))
                ->first(['i.issue_date','e.manuscript_id','e.number']);
            if (!$cursor) Input::bad('before');
        }
        $items = [];
        $next = null;
        for ($batch = 0; $batch < 5; ++$batch) {
            $rows = (clone $query)->when($cursor, fn ($q)=>$q->where(fn ($q)=>$q
                ->where('i.issue_date','<',$cursor->issue_date)
                ->orWhere(fn ($q)=>$q->where('i.issue_date',$cursor->issue_date)->where('i.id','<',$cursor->manuscript_id))
                ->orWhere(fn ($q)=>$q->where('i.id',$cursor->manuscript_id)->where('e.number','<',$cursor->number))))->get();
            $allowed = $this->jobs->permitted($actor, $rows->mapWithKeys(static fn ($r) => [$r->id => Input::decode($r->access_scope)])->all());
            foreach ($rows as $row) {
                if (!isset($allowed[$row->id])) continue;
                if (count($items) === 20) {
                    $next = $items[19]['id'];
                    break 2;
                }
                $items[] = self::summary($row);
            }
            if ($rows->count() < 25) { $next = null; break; }
            $cursor = $rows->last();
            $next = $cursor->id;
        }
        if ($publish && $items) {
            $failed = $this->db->table('ext_document_exports')->whereIn('chapter_of', array_column($items, 'id'))
                ->where('status','failed')->get(['chapter_of','manifest','title'])->groupBy('chapter_of');
            foreach ($items as $i => $item) {
                $rows = $failed->get($item['id']);
                if ($rows) $items[$i]['failedChapters'] = $rows->map(static fn ($r)=>['id'=>Input::decode($r->manifest)['chapter'],'title'=>$r->title])->all();
            }
        }
        return compact('canManage','canEdit','publish','items','next');
    }

    public function load(User $actor, string $id): object
    {
        $row = $this->query()->addSelect(['e.outline','j.worker_token'])->where('e.id', $id)->first();
        if (!$row || !$this->jobs->permitted($actor, [Input::decode($row->access_scope)])) throw new ApiError('edition_unavailable', 404);
        return $row;
    }

    /** Keep comparison data private and out of every page response. */
    public static function contents(array $outline): array
    {
        foreach ($outline as $i => $chapter) {
            foreach ($chapter['items'] as $j => $item) {
                unset($outline[$i]['items'][$j]['digest'], $outline[$i]['items'][$j]['replyDigests']);
            }
        }
        return $outline;
    }

    public function read(User $actor, string $id, ?int $entry): array
    {
        $row = $this->load($actor, $id);
        $result = self::summary($row) + ['outline' => self::contents(Input::decode($row->outline))];
        $design = Input::decode($row->design);
        $result['hasIntroduction'] = ($design['introduction'] ?? '') !== '';
        if ($entry === null) {
            $result['introduction'] = $design['introduction'] ?? '';
            $result['introPage'] = $design['introPage'] ?? null;
            foreach ($result['outline'] as $chapter) {
                if ($chapter['items']) {
                    $entry = (int) $chapter['items'][0]['id'];
                    break;
                }
            }
        }
        if (!$entry) throw new ApiError('edition_unavailable',404);
        // A historical edition can still be public while the current edition is restricted.
        if (!$result['current'] && $row->current_id) {
            $current = $this->query()->where('e.id', $row->current_id)->where('i.id', $row->manuscript_id)
                ->whereColumn('i.current_id', 'e.id')->leftJoin('ext_wiki_edition_pages as p',
                    fn ($join) => $join->on('p.edition_id','=','e.id')->where('p.discussion_id',$entry))
                ->addSelect('p.discussion_id')->first();
            if ($current && $this->jobs->permitted($actor, [$current->id=>Input::decode($current->access_scope)])) {
                $result['currentEdition'] = ['id'=>$current->id, 'number'=>(int)$current->number,
                    'entry'=>$current->discussion_id ? (string)$entry : null];
            }
        }
        return $result + ['page'=>$this->page($actor,$id,$entry)];
    }

    /** Caller has checked either the published edition or the private proof. */
    public function page(User $actor,string $id,int $entry): array
    {
        $page = $this->db->table('ext_wiki_edition_pages as p')->leftJoin('ext_wiki_pdf_positions as loc',
            static fn ($q) => $q->on('p.edition_id', '=', 'loc.edition_id')->on('p.discussion_id', '=', 'loc.discussion_id'))
            ->where(['p.edition_id' => $id, 'p.discussion_id' => $entry])->first(['p.html', 'p.bylines', 'loc.positions']);
        if (!$page) throw new ApiError('edition_unavailable', 404);
        $discussion = \Local\Ext\Wiki\WikiPost::collaborativeDiscussions($actor)->whereKey($entry)->first();
        $collaborative = (bool) $discussion;
        $canSuggest = $discussion && !$actor->isGuest() && $discussion->firstPost && $actor->can('edit', $discussion->firstPost);
        return ['id' => (string) $entry, 'collaborative' => $collaborative, 'canSuggest' => $canSuggest, 'html' => $page->html, 'pdfPositions' => Input::decode($page->positions), 'bylines' => Input::decode($page->bylines)];
    }

    public function change(User $actor, string $id): array
    {
        return $this->db->transaction(function () use ($actor, $id): array {
            $book = $this->db->table('ext_wiki_editions')->where('id',$id)->value('catalogue_id');
            if (!$book) throw new ApiError('edition_unavailable',404);
            $this->db->table('ext_wiki_catalogues')->where('id',$book)->lockForUpdate()->first(['id']);
            $this->grants->requirePublish($actor, (int)$book, true);
            $row = $this->load($actor, $id);
            IssuePublication::restore($this->db, $row);
            return ['id'=>$id];
        }, 3);
    }

    public function open(User $actor, string $id): array
    {
        $row = $this->load($actor, $id);
        $label = Input::decode($row->design)['issueLabel'] ?? '';
        $title = $row->title.($label !== '' ? ' · '.$label : '').' · 第'.$row->number.'版';
        return $this->openVerified($id, $row->worker_token, $row->pdf_hash, $title);
    }

    public function openVerified(string $id, string $token, string $expectedHash, string $title): array
    {
        $path = $this->jobs->directory().'/'.$id.'-'.$token.'.pdf';
        $stream = @fopen($path, 'rb');
        if (!$stream) throw new ApiError('export_file_missing', 409);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (!hash_equals($expectedHash, hash_final($hash)) || !rewind($stream)) {
            fclose($stream);
            throw new ApiError('edition_file_invalid', 409);
        }
        return [$title, $stream];
    }
}

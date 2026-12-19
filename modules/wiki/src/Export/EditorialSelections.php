<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Short commands from a discussion, the search results, or the manuscript's shortlist. */
final readonly class EditorialSelections
{
    public const TABLE = 'ext_wiki_candidates';

    public function __construct(private ConnectionInterface $db, private IssuePlans $plans, private CatalogueGrants $grants,
        private EditorialRequests $requests, private IssueDesk $desk, private ExportPlan $sources) {}

    private function rights(User $actor, int $id, string $chapter, bool $lock = false): void
    {
        $access = $this->grants->access($actor,$id,$lock);
        if (!$access['edit'] && !in_array($chapter,$access['chapters'],true)) throw new ApiError('permission_denied',403);
    }

    public function candidates(User $actor, int $id, int $mid, string $chapter, ?int $before): array
    {
        $this->rights($actor, $id, $chapter);
        // Filter by both chapter and visibility before the cursor, including for the count.
        $query = $this->db->table(self::TABLE.' as c')
            ->joinSub($this->sources->printable($actor)->select(['discussions.id','discussions.title']),
                'source', 'source.id', '=', 'c.discussion_id')
            ->where(['c.manuscript_id'=>$mid, 'c.section_key'=>$chapter]);
        $rows = (clone $query)->when($before, fn ($q) => $q->where('c.id','<',$before))
            ->orderByDesc('c.id')->limit(51)->get(['c.id','c.discussion_id','source.title']);
        $more = count($rows) > 50;
        return [
            'items' => $rows->take(50)->map(static fn ($row) => [
                'id'=>(string)$row->discussion_id, 'chapter'=>$chapter, 'title'=>$row->title,
            ])->all(),
            'next' => $more ? (string)$rows[49]->id : null,
            'total' => $before ? null : ($more ? $query->count() : count($rows)),
        ];
    }

    private static function chapter(array $selection, string $key): int
    {
        $index = array_search($key,array_column($selection['chapters'],'id'),true);
        if ($index === false) throw new ApiError('issue_chapter_missing',409);
        return $index;
    }

    public function apply(User $actor, int $id, int $mid, array $body): array
    {
        Input::fields($body,['requestId','version','revisionId','chapter','entries','action','undoId'],['requestId','version','revisionId','chapter','action']);
        $action = Input::option($body['action'],'action',['add','suggest','undo','dismiss']);
        $chapter = Input::text($body['chapter'],'chapter',48);
        $this->rights($actor,$id,$chapter);
        $entries = array_values(array_unique(array_map(static fn ($v)=>Input::id($v,'entries'),Input::list($body['entries'] ?? [],'entries',150))));
        if (!$entries && $action !== 'undo') Input::bad('entries');
        return $this->requests->once($actor,'select:'.$mid,$body,function () use ($actor,$id,$mid,$chapter,$body,$action,$entries): array {
            $book = $this->plans->book($id,true);
            $row = $this->plans->issue($actor,$book,$mid,true,true);
            $this->rights($actor,$id,$chapter,true);
            IssueDesk::check($row,$body);
            if ($row->head_id !== $body['revisionId']) throw new ApiError('issue_conflict',409);
            $selection = Input::decode($row->draft)['selection'];
            $index = self::chapter($selection,$chapter);
            $quick = Manuscripts::quick($row);
            $version = $row->version;
            $revisionId = $row->head_id;
            $candidates = $this->db->table(self::TABLE)->where('manuscript_id',$mid);
            $added = [];
            $save = false;
            if ($action === 'undo') {
                $prior = $this->requests->lookup($actor,$body['undoId'] ?? null);
                if (($prior['mid'] ?? null) !== $mid || ($prior['chapter'] ?? null) !== $chapter ||
                    $prior['version'] !== $version || $prior['revisionId'] !== $revisionId) throw new ApiError('issue_conflict',409);
                if ($prior['action'] === 'suggest') {
                    $candidates->whereIn('id',$prior['candidateIds'])->where('user_id',$actor->id)->delete();
                } elseif ($prior['action'] === 'add' && $quick === 'add') {
                    $items = &$selection['chapters'][$index]['entries'];
                    $items = array_values(array_filter($items,static fn ($item)=>!in_array($item['id'],$prior['added'],true)));
                    $save = true;
                } else throw new ApiError('issue_conflict',409);
            } elseif ($action === 'dismiss') {
                $candidates->where('section_key',$chapter)->whereIn('discussion_id',$entries)->delete();
            } else {
                if (!$quick || $action === 'add' && $quick !== 'add') throw new ApiError('issue_locked',409);
                $added = array_values(array_diff($entries,BookOutline::ids($selection)));
                if (count($this->sources->visibleTitles($actor,$added)) !== count($added)) throw new ApiError('export_access_changed',403);
                if ($action === 'suggest') {
                    $added = array_values(array_diff($added,(clone $candidates)->whereIn('discussion_id',$added)->pluck('discussion_id')->all()));
                    $rows = [];
                    foreach ($added as $entry) {
                        $rows[] = ['manuscript_id'=>$mid,'section_key'=>$chapter,'user_id'=>$actor->id,
                            'discussion_id'=>$entry,'created_at'=>gmdate('Y-m-d H:i:s')];
                    }
                    if ($rows) $this->db->table(self::TABLE)->insert($rows);
                    $candidateIds = $candidates->whereIn('discussion_id',$added)->pluck('id')->all();
                } elseif ($added) {
                    foreach ($added as $entry) $selection['chapters'][$index]['entries'][] = ['id'=>$entry];
                    $save = true;
                }
            }
            if ($save) {
                $revisionId = $this->desk->commit($actor,$book,$row,$selection);
                ++$version;
            }
            return compact('mid','chapter','action','added','revisionId','version') + ['candidateIds'=>$candidateIds ?? []];
        });
    }

    public function move(User $actor, int $id, int $mid, array $body): array
    {
        Input::fields($body,['entry','version','target','targetVersion'],['entry','version','target','targetVersion']);
        $entry = Input::id($body['entry'],'entry');
        $target = (int) Input::id($body['target'],'target');
        if ($target === $mid) Input::bad('target');
        $this->db->transaction(function () use ($actor,$id,$mid,$body,$entry,$target): void {
            $book = $this->plans->book($id,true);
            $from = $this->plans->issue($actor,$book,$mid,true,true);
            $to = $this->plans->issue($actor,$book,$target,true,true);
            IssueDesk::check($from,$body);
            IssueDesk::check($to,['version'=>$body['targetVersion']]);
            if (Manuscripts::quick($from) !== 'add' || Manuscripts::quick($to) !== 'add') throw new ApiError('issue_locked',409);
            $source = Input::decode($from->draft)['selection'];
            $dest = Input::decode($to->draft)['selection'];
            foreach ($source['chapters'] as $i=>$section) {
                $pos = array_search($entry,array_column($section['entries'],'id'),true);
                if ($pos === false) continue;
                $this->rights($actor,$id,$section['id'],true);
                $j = self::chapter($dest,$section['id']);
                $dest['chapters'][$j]['entries'][] = array_splice($source['chapters'][$i]['entries'],$pos,1)[0];
                $this->desk->commit($actor,$book,$to,$dest);
                $this->desk->commit($actor,$book,$from,$source);
                return;
            }
            throw new ApiError('issue_conflict',409);
        },3);
        return $this->desk->read($actor,$id,$mid);
    }
}

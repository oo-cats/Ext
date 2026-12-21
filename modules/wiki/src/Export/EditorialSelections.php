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

    public function replies(User $actor, int $id, int $mid, int $discussion, array $params): array
    {
        $target = Input::text($params['chapter'] ?? null, 'chapter', 48);
        $this->rights($actor, $id, $target);
        $first = $this->sources->printable($actor)->where('discussions.id', $discussion)->value('discussions.first_post_id');
        if (!$first) throw new ApiError('export_access_changed', 403);
        $row = $this->plans->find($id, $mid, false, true) ?? throw new ApiError('manuscript_missing', 404);
        $draft = Input::decode($row->draft);
        $chapter = $this->sources->placements($actor, $row, $draft)->owners([$discussion])[$discussion] ?? null;
        $section = null;
        if ($chapter !== null) {
            $access = $this->grants->access($actor, $id);
            if (!$access['edit'] && !in_array($chapter, $access['chapters'], true)) throw new ApiError('issue_conflict', 409);
            $section = $draft['selection']['chapters'][self::chapter($draft['selection'], $chapter)];
        }
        return ReplyCandidates::page($actor, $discussion, (int) $first, $params) + [
            'chapter' => $chapter, 'chapterTitle' => $section['title'] ?? null,
            'selected' => $section['replies'][$discussion] ?? [],
        ];
    }

    private static function chapter(array $selection, string $key): int
    {
        $index = array_search($key,array_column($selection['chapters'],'id'),true);
        if ($index === false) throw new ApiError('issue_chapter_missing',409);
        return $index;
    }

    /** A shortcut can append content but cannot move or pin an existing automatic entry. */
    private function append(User $actor, SelectionResolver $resolver, array &$section, array $entries, array $replies): array
    {
        $ids = array_values(array_unique([...$entries, ...array_keys($replies)]));
        if (count($ids) > ExportPlan::MAX_ENTRIES) Input::bad('entries', 'export_scope_too_large');
        if (count($this->sources->visibleTitles($actor, $ids)) !== count($ids)) {
            throw new ApiError('export_access_changed', 403);
        }
        $owners = $resolver->owners($ids);
        $added = $addedReplies = [];
        foreach ($entries as $id) {
            if (isset($owners[$id])) continue;
            $owners[$id] = $section['id'];
            $section['entries'][] = ['id' => $id];
            $added[] = $id;
        }
        foreach ($replies as $id => $posts) {
            if (($owners[$id] ?? null) !== $section['id']) throw new ApiError('issue_conflict', 409);
            $prior = $section['replies'][$id] ?? [];
            $extra = array_values(array_diff($posts, $prior));
            if (!$extra) continue;
            $section['replies'][$id] = [...$prior, ...$extra];
            $addedReplies[$id] = $extra;
        }
        return [$added, $addedReplies];
    }

    private static function undoAppend(array &$section, array $prior): void
    {
        $section['entries'] = array_values(array_filter($section['entries'],
            static fn ($item) => !in_array($item['id'], $prior['added'], true)));
        foreach ($prior['addedReplies'] as $id => $posts) {
            $section['replies'][$id] = array_values(array_diff($section['replies'][$id], $posts));
        }
    }

    public function apply(User $actor, int $id, int $mid, array $body): array
    {
        Input::fields($body,['requestId','version','revisionId','chapter','entries','replies','action','undoId'],['requestId','version','revisionId','chapter','action']);
        $action = Input::option($body['action'],'action',['add','suggest','undo','dismiss']);
        $chapter = Input::text($body['chapter'],'chapter',48);
        $this->rights($actor,$id,$chapter);
        $entries = array_values(array_unique(array_map(static fn ($v)=>Input::id($v,'entries'),Input::list($body['entries'] ?? [],'entries',150))));
        $replies = BookOutline::replies($body['replies'] ?? []);
        if ($replies && $action !== 'add') Input::bad('replies');
        if (!$entries && !$replies && $action !== 'undo') Input::bad('entries');
        return $this->requests->once($actor,'select:'.$mid,$body,function () use ($actor,$id,$mid,$chapter,$body,$action,$entries,$replies): array {
            $book = $this->plans->book($id,true);
            $row = $this->plans->issue($actor,$book,$mid,true);
            $this->rights($actor,$id,$chapter,true);
            IssueDesk::check($row,$body);
            if ($row->head_id !== $body['revisionId']) throw new ApiError('issue_conflict',409);
            $draft = Input::decode($row->draft);
            $selection = $draft['selection'];
            $index = self::chapter($selection,$chapter);
            $quick = Manuscripts::quick($row);
            $version = $row->version;
            $revisionId = $row->head_id;
            $candidates = $this->db->table(self::TABLE)->where('manuscript_id',$mid);
            $added = $addedReplies = [];
            $save = false;
            if ($action === 'undo') {
                $prior = $this->requests->lookup($actor,$body['undoId'] ?? null);
                if (($prior['mid'] ?? null) !== $mid || ($prior['chapter'] ?? null) !== $chapter ||
                    $prior['version'] !== $version || $prior['revisionId'] !== $revisionId) throw new ApiError('issue_conflict',409);
                if ($prior['action'] === 'suggest') {
                    $candidates->whereIn('id',$prior['candidateIds'])->where('user_id',$actor->id)->delete();
                } elseif ($prior['action'] === 'add' && $quick === 'add') {
                    self::undoAppend($selection['chapters'][$index], $prior);
                    $save = $prior['added'] || $prior['addedReplies'];
                } else throw new ApiError('issue_conflict',409);
            } elseif ($action === 'dismiss') {
                $candidates->where('section_key',$chapter)->whereIn('discussion_id',$entries)->delete();
            } elseif ($action === 'suggest') {
                if (!$quick) throw new ApiError('issue_locked',409);
                $added = array_values(array_diff($entries,BookOutline::ids($selection)));
                if (count($this->sources->visibleTitles($actor,$added)) !== count($added)) throw new ApiError('export_access_changed',403);
                $added = array_values(array_diff($added,(clone $candidates)->whereIn('discussion_id',$added)->pluck('discussion_id')->all()));
                $rows = [];
                foreach ($added as $entry) {
                    $rows[] = ['manuscript_id'=>$mid,'section_key'=>$chapter,'user_id'=>$actor->id,
                        'discussion_id'=>$entry,'created_at'=>gmdate('Y-m-d H:i:s')];
                }
                if ($rows) $this->db->table(self::TABLE)->insert($rows);
                $candidateIds = $candidates->whereIn('discussion_id',$added)->pluck('id')->all();
            } else {
                if ($quick !== 'add') throw new ApiError('issue_locked',409);
                $resolver = $this->sources->placements($actor, $row, $draft);
                [$added, $addedReplies] = $this->append($actor, $resolver, $selection['chapters'][$index], $entries, $replies);
                $save = $added || $addedReplies;
            }
            if ($save) {
                $revisionId = $this->desk->commit($actor,$book,$row,$selection);
                ++$version;
            }
            return compact('mid','chapter','action','added','addedReplies','revisionId','version') + ['candidateIds'=>$candidateIds ?? []];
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
            $from = $this->plans->issue($actor,$book,$mid,true);
            $to = $this->plans->issue($actor,$book,$target,true);
            IssueDesk::check($from,$body);
            IssueDesk::check($to,['version'=>$body['targetVersion']]);
            if (Manuscripts::quick($from) !== 'add' || Manuscripts::quick($to) !== 'add') throw new ApiError('issue_locked',409);
            $source = Input::decode($from->draft)['selection'];
            $destination = Input::decode($to->draft);
            $dest = $destination['selection'];
            foreach ($source['chapters'] as $i=>$section) {
                $pos = array_search($entry,array_column($section['entries'],'id'),true);
                if ($pos === false) continue;
                $this->rights($actor,$id,$section['id'],true);
                $j = self::chapter($dest,$section['id']);
                $existing = $this->sources->placements($actor, $to, $destination)->owners([$entry]);
                if ($existing || isset($dest['chapters'][$j]['replies'][$entry])) throw new ApiError('issue_conflict', 409);
                if (isset($section['replies'][$entry])) {
                    $dest['chapters'][$j]['replies'][$entry] = $section['replies'][$entry];
                    unset($source['chapters'][$i]['replies'][$entry]);
                }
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

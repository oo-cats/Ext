<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

/** A working revision belongs to one manuscript, independently of its publication defaults. */
final readonly class IssueDesk
{
    public const KIND = 'wiki.manuscript';

    public function __construct(private ConnectionInterface $db, private IssuePlans $plans, private Catalogues $books,
        private CatalogueGrants $grants, private ExportPlan $sources, private CoverSources $covers,
        private RevisionHistory $history, private PdfTemplates $templates, private References $refs, private ExportJobs $jobs,
        private EditorialRequests $requests) {}

    /** Chapter grants never expose the contents of another chapter. */
    public static function restrict(array $selection, array $access): array
    {
        if ($access['edit'] || $access['publish']) return $selection;
        $sections = [];
        foreach ($selection['chapters'] as $section) {
            if (!in_array($section['id'],$access['chapters'],true)) continue;
            $section['parentId'] = null;
            $sections[] = $section;
        }
        return BookOutline::normalize(['title'=>$selection['title'],'chapters'=>$sections]);
    }

    /** Freeze membership without turning rule matches into permanent manual entries. */
    public static function lockedAuto(array $selection, array $chapters): array
    {
        $manual = array_fill_keys(BookOutline::ids($selection), true);
        $members = array_column($chapters, 'ids', 'id');
        $locked = [];
        foreach ($selection['chapters'] as $section) {
            if (($section['rule']['collect'] ?? '') !== 'auto') continue;
            $id = $section['id'];
            $locked[$id] = array_values(array_filter($members[$id] ?? [], static fn ($entry) => !isset($manual[$entry])));
        }
        return $locked;
    }

    public function read(User $actor, int $id, int $mid): array
    {
        $access = $this->grants->requireDraft($actor,$id);
        $full = $access['edit'] || $access['publish'];
        $issue = $this->plans->issue($actor,$this->plans->book($id),$mid,false,true);
        $draft = Input::decode($issue->draft);
        $selection = self::restrict($draft['selection'],$access);
        $result = $this->sources->editorSelection($actor, $draft, $issue, $access);
        $auto = [];
        foreach ($result['origins'] as $entry=>$chapter) {
            $auto[$chapter][] = ['id'=>(string)$entry,'title'=>$result['titles'][$entry] ?? '不可用'];
        }
        $zone = new \DateTimeZone(Input::decode($issue->schedule)['zone'] ?? 'UTC');
        $date = static fn ($value) => !$value ? '' : (new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
        $error = $issue->error;
        if (count($result['titles']) !== $result['total']) $error = 'export_access_changed';
        return ['id'=>(string)$mid,'catalogueId'=>(string)$id,'title'=>$selection['title'],'selection'=>$selection,
            'refreshPostIds' => $full ? ($draft['refreshPostIds'] ?? []) : [],
            'automaticEntries'=>$auto,'label'=>$issue->label,'issueDate'=>$issue->issue_date,
            'issued'=>$issue->last_number>0,'number'=>$issue->last_number+1,'planned'=>$issue->slot_key !== null, 'windowStart'=>$date($issue->starts_at),'windowEnd'=>$date($issue->cutoff_at),
            'version'=>(int)$issue->version,'revisionId'=>(int)$issue->head_id,
            'warnings'=>$full && $issue->proof_id ? ($draft['warnings'] ?? []) : [],
            'reviewReason' => $full && $issue->proof_id ? ($draft['reviewReason'] ?? null) : null,
            'state'=>$issue->state,'auto'=>(bool)$issue->automatic,'note'=>$full ? $issue->note : '','error'=>$error,
            'proofId'=>$full ? $issue->proof_id : null,'editionId'=>$issue->current_id,
            'cutoffAt'=>Input::iso($issue->cutoff_at),'releaseAt'=>Input::iso($issue->release_at),
            'lockedAt'=>Input::iso($issue->locked_at),'guest'=>$issue->guest === null ? null : (bool)$issue->guest,
            'access'=>$access,'zone'=>Input::decode($issue->schedule)['zone'] ?? 'UTC'] + $result;
    }

    public function preview(User $actor,int $id,int $mid,array $body): array
    {
        $rights = $this->grants->requireDraft($actor,$id);
        $issue = $this->plans->issue($actor,$this->plans->book($id),$mid);
        $draft = Input::decode($issue->draft);
        $result = $this->sources->editorSelection($actor, $draft, $issue, $rights);
        if ($result['overflow']) throw new ApiError('export_scope_too_large',422);
        if (!$rights['edit'] && !$rights['publish']) {
            $issue->current_id = null;
            // Keep the locked sources. Only the comparison with the full current edition is private.
        }
        return $this->books->preview($actor,$issue,$result['selection'],$body,
            fn () => $this->snapshot($actor,$issue,$result['selection'])[0]);
    }

    public static function check(object $issue,array $body): void
    {
        if ($issue->version !== ($body['version'] ?? null)) throw new ApiError('issue_conflict',409,meta:['version'=>$issue->version]);
    }

    public function discard(object $book, object $issue): void
    {
        if (!$issue->proof_id) return;
        $key = $issue->proof_id;
        $edition = $this->db->table('ext_wiki_editions')->where(['id'=>$key,'manuscript_id'=>$issue->id])->whereNull('published_at');
        $job = $this->db->table('ext_document_exports')->where('id',$key);
        if (!(clone $job)->lockForUpdate()->first() || !$edition->delete()) throw new ApiError('issue_conflict');
        $this->jobs->releaseImages($key);
        $job->delete();
        $issue->proof_id = null;
    }

    /** Caller holds publication and manuscript locks. Never accept a client-supplied byline. */
    public function commit(User $actor, object $book, object $issue, array $submitted, array $options = []): int
    {
        if ($issue->automatic || $issue->lease || in_array($issue->state,['rendering','scheduled'],true)) {
            throw new ApiError('issue_locked',409);
        }
        $oldDraft = Input::decode($issue->draft);
        $current = $oldDraft['selection'];
        $prior = [];
        foreach ($current['chapters'] as $chapter) foreach ($chapter['entries'] as $item) $prior[$item['id']] = $item;
        $selection = BookOutline::normalize($submitted);
        foreach ($selection['chapters'] as &$chapter) {
            foreach ($chapter['entries'] as &$item) {
                $old = $prior[$item['id']] ?? [];
                if ($item['credit'] && $item['recommendation'] !== '') {
                    $item['editorId'] = ($old['recommendation'] ?? '') === $item['recommendation']
                        ? ($old['editorId'] ?? $actor->id) : $actor->id;
                }
            }
            unset($item);
        }
        unset($chapter);
        $rights = $this->grants->access($actor,$book->id,true);
        if (!$rights['edit']) {
            if (!$rights['chapters'] || $options || $issue->state === 'published') throw new ApiError('permission_denied',403);
            $this->grants->checkChanges($actor,$book->id,$current,$selection);
        }
        $this->sources->titles($actor,self::restrict($selection,$rights));
        if ($rights['edit']) {
            ChapterRemoval::apply($this->db, $issue->id, $current['chapters'], $selection['chapters'],
                Input::list($options['removals'] ?? [], 'removals', ExportPlan::MAX_ENTRIES));
        }
        $template = Input::decode($issue->template);
        if ($template['key'] !== $selection['template']) $template = $this->templates->freeze($selection['template']);
        if ($rights['edit']) $this->covers->hold($actor,'issue:'.$issue->id,$selection['cover'] ?? null,$book->id);
        $this->discard($book,$issue);
        $note = Input::text($options['note'] ?? $issue->note,'note',500,true);
        $draft = ['selection'=>$selection];
        $meta = [];
        if (isset($options['label'])) $meta['label'] = trim(Input::text($options['label'],'label',150,true));
        if (!$issue->last_number && array_key_exists('issueDate',$options)) $meta['issue_date'] = Manuscripts::date($options['issueDate']);
        if (!$issue->slot_key && (array_key_exists('windowStart',$options) || array_key_exists('windowEnd',$options))) {
            $start = Manuscripts::date($options['windowStart'] ?? null);
            $end = Manuscripts::date($options['windowEnd'] ?? null);
            if (($start || $end) && (!$start || !$end || $start >= $end)) Input::bad('windowEnd');
            $meta += ['starts_at'=>$start,'cutoff_at'=>$end];
        }
        if (!empty($oldDraft['lockedAuto'])) {
            $oldSections = array_column($current['chapters'], null, 'id');
            $windowChanged = array_key_exists('starts_at', $meta) &&
                ((string)$meta['starts_at'] !== substr((string)$issue->starts_at,0,10)
                || (string)$meta['cutoff_at'] !== substr((string)$issue->cutoff_at,0,10));
            foreach ($selection['chapters'] as $section) {
                $id = $section['id'];
                $rule = $section['rule'] ?? [];
                if (!isset($oldDraft['lockedAuto'][$id]) || ($rule['collect'] ?? '') !== 'auto') continue;
                if ($windowChanged && $rule['window'] === 'period') continue;
                $previous = $oldSections[$id]['rule'] ?? [];
                unset($previous['exclude'], $rule['exclude']);
                if ($previous === $rule) $draft['lockedAuto'][$id] = $oldDraft['lockedAuto'][$id];
            }
        }
        $this->sources->validateChanges($actor, $issue, $oldDraft, $draft, $meta, $rights);
        $explicit = array_key_exists('refreshPostIds', $options);
        $refresh = $explicit ? Input::list($options['refreshPostIds'], 'refreshPostIds', ExportPlan::MAX_REFERENCES)
            : ($oldDraft['refreshPostIds'] ?? []);
        if ($refresh) {
            $scope = $rights['edit'] ? $rights : ['publish' => false] + $rights;
            $resolved = $this->sources->editorSelection($actor, $draft, (object) ($meta + (array) $issue), $scope);
            $keep = PostSources::refresh($resolved, $refresh, $explicit);
            if (!$rights['edit']) {
                // A chapter editor can prune removed sources, never another editor's pending refreshes.
                $previous = $this->sources->editorSelection($actor, $oldDraft, $issue, $scope);
                $local = PostSources::refresh($previous, $refresh, false);
                $keep = array_diff($refresh, array_diff($local, $keep));
            }
            $draft['refreshPostIds'] = array_values($keep);
        }
        $head = $this->history->publish(self::KIND,(string)$issue->id,$draft + compact('note') + $meta,$actor->id);
        $this->db->table(IssuePlans::TABLE)->where('id',$issue->id)->update($meta + [
            'version'=>$issue->version+1,'head_id'=>$head,'title'=>$selection['title'],'state'=>'editing','error'=>null,
            'note'=>$note,'approval'=>null,'approved_by'=>null,'approved_at'=>null,'proof_id'=>null,'guest'=>null,
            'draft'=>Input::json($draft),'template'=>Input::json($template),'attempts'=>0,'available_at'=>$issue->slot_key && $issue->plan_generation && !$issue->locked_at ? $issue->available_at : null,
        ]);
        Assignments::sync($this->db,$issue->id,$selection);
        $included = BookOutline::ids($selection);
        if ($included) $this->db->table(EditorialSelections::TABLE)->where('manuscript_id',$issue->id)
            ->whereIntegerInRaw('discussion_id',$included)->delete();
        return $head;
    }

    public function save(User $actor, int $id, int $mid, array $body): array
    {
        Input::fields($body,['version','revisionId','requestId','selection','note','refreshPostIds','issueDate','label','windowStart','windowEnd','removals'],
            ['version','revisionId','selection','requestId']);
        $rights = $this->grants->requireDraft($actor,$id);
        if (!$rights['edit'] && !$rights['chapters']) throw new ApiError('permission_denied',403);
        $this->requests->once($actor,'save:'.$mid,$body,function () use ($actor,$id,$mid,$body): array {
            $book = $this->plans->book($id,true);
            $issue = $this->plans->issue($actor,$book,$mid,true);
            $access = $this->grants->access($actor,$id,true);
            $current = Input::decode($issue->draft)['selection'];
            $expected = Input::integer($body['revisionId'],'revisionId',1,PHP_INT_MAX);
            $options = array_intersect_key($body,array_flip(['note','refreshPostIds','issueDate','label','windowStart','windowEnd','removals']));
            $candidate = BookOutline::normalize(Input::object($body['selection'],'selection'));
            $base = $current;
            if ($issue->head_id !== $expected) {
                if ($issue->state !== 'editing' || $issue->locked_at || $issue->proof_id || !empty($options['refreshPostIds'])) {
                    throw new ApiError('issue_conflict',409);
                }
                $base = $this->history->get(self::KIND,(string)$mid,$expected)['snapshot']['selection'];
                foreach (['note'=>'note','issueDate'=>'issue_date','label'=>'label','windowStart'=>'starts_at','windowEnd'=>'cutoff_at'] as $key=>$field) {
                    if (isset($options[$key]) && (string)$options[$key] !== substr((string)$issue->$field,0,str_starts_with($key,'window') ? 10 : null)) {
                        throw new ApiError('issue_conflict',409);
                    }
                }
            } else self::check($issue,$body);
            if (!$access['edit']) {
                $allowed = self::restrict($base,$access);
                $this->grants->checkChanges($actor,$id,$allowed,$candidate);
                $changed = array_column($candidate['chapters'],null,'id');
                $candidate = $base;
                foreach ($candidate['chapters'] as $i=>$section) {
                    if (isset($changed[$section['id']])) $candidate['chapters'][$i] = ['parentId'=>$section['parentId']] + $changed[$section['id']];
                }
                $options = [];
            }
            if ($issue->head_id !== $expected) {
                $candidate = CatalogueGrants::mergeChapters(BookOutline::normalize($base),BookOutline::normalize($candidate),BookOutline::normalize($current));
            }
            return ['revisionId'=>$this->commit($actor,$book,$issue,$candidate,$options)];
        });
        return $this->read($actor,$id,$mid);
    }

    /** Preview and print resolve the same pinned articles. Only explicit proof creation persists a snapshot. */
    private function snapshot(User $actor, object $issue, array $selection): array
    {
        $draft = Input::decode($issue->draft);
        $old = Input::decode($issue->frozen);
        $source = $selection;
        unset($source['cover']);
        $source['approvedTemplate'] = Input::decode($issue->template);
        $hash = hash('sha256',Input::json($source));
        if ($old && $issue->locked_at && !empty($draft['frozenHash']) &&
            $draft['frozenHash'] === $hash && empty($draft['refreshPostIds'])) {
            $manifest = $old;
        } else {
            $baseline = $issue->locked_at ? $old : [];
            $manifest = $this->db->transaction(fn () => $this->jobs->freeze(
                $actor, $source, $baseline, $draft['refreshPostIds'] ?? []
            ));
        }
        $this->jobs->authorizeManifest($actor,$manifest);
        $manifest['title'] = $selection['title'];
        $manifest['catalogueRevision'] = $issue->head_id;
        $manifest['issue'] = ['period'=>substr($issue->issue_date ?? '',0,7),'label'=>$issue->label,'revision'=>$issue->last_number+1];
        return [$manifest,$hash];
    }

    /** Persist source inputs even if the illustration is still rendering. A retry uses exactly these bytes. */
    public function freeze(User $actor,object $book,object $issue): array
    {
        $draft = Input::decode($issue->draft);
        $resolved = $this->sources->issueSelection($actor,$draft['selection'],$issue,$draft['lockedAuto'] ?? []);
        if (!$resolved['total']) throw new ApiError('issue_empty',422);
        if ($resolved['overflow']) throw new ApiError('export_scope_too_large',422);
        if ($resolved['needsWindow']) Input::bad('windowStart','selection_window_required');
        if ($issue->automatic) {
            $actual = $this->sources->issueScope($actor,$draft['selection']);
            if ($actual !== Input::decode($issue->schedule)['scope']) throw new ApiError('publication_review_required');
        }
        $selection = $resolved['selection'];
        [$manifest,$hash] = $this->snapshot($actor,$issue,$selection);
        $draft['lockedAuto'] = self::lockedAuto($draft['selection'], $manifest['chapters']);
        $draft['refreshPostIds'] = [];
        $draft['frozenHash'] = $hash;
        $this->db->transaction(function () use ($issue,$manifest,$draft): void {
            $this->verifyClaim($issue);
            $this->refs->replace('document.issue',(string)$issue->id,Kind::Image,array_keys($manifest['assets']),null);
            $this->db->table(IssuePlans::TABLE)->where('id',$issue->id)->update([
                'locked_at'=>$issue->locked_at ?? gmdate('Y-m-d H:i:s'),'draft'=>Input::json($draft),'frozen'=>Input::json($manifest),
            ]);
        });
        return [$manifest,$selection['cover'] ?? null];
    }

    public function verifyClaim(object $issue): object
    {
        $row = $this->plans->find($issue->catalogue_id,$issue->id,true);
        if (!$row || !$issue->lease || $row->lease !== $issue->lease || $row->version !== $issue->version) {
            throw new ApiError('issue_conflict');
        }
        return $row;
    }
}

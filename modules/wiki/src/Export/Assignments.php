<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;

/** Invitations have no effect on source permissions, ownership or publication. */
final readonly class Assignments
{
    public const TABLE = 'ext_wiki_assignments';

    public function __construct(private ConnectionInterface $db, private CatalogueGrants $grants,
        private Manuscripts $manuscripts, private ExportPlan $plan) {}

    /** Close only submissions accepted in their own chapter. Chapter removal is handled separately. */
    public static function sync(ConnectionInterface $db, int $id, array $selection): void
    {
        $included = [];
        foreach ($selection['chapters'] as $chapter) {
            foreach ($chapter['entries'] as $entry) $included[$entry['id']] = $chapter['id'];
        }
        if (!$included) return;
        $scope = $db->table(self::TABLE)->where(['manuscript_id'=>$id]);
        $rows = (clone $scope)->whereIn('discussion_id', array_keys($included))->lockForUpdate()
            ->get(['id', 'discussion_id', 'chapter_id']);
        $done = [];
        foreach ($rows as $row) {
            if ($included[$row->discussion_id] === $row->chapter_id) $done[] = $row->id;
        }
        if ($done) $scope->whereIn('id', $done)->delete();
    }

    private function editor(User $actor, int $book, string $chapter, bool $lock = false): void
    {
        $rights = $this->grants->access($actor, $book, $lock);
        if (!$rights['edit'] && !in_array($chapter, $rights['chapters'], true)) throw new ApiError('permission_denied', 403);
    }

    public function listing(User $actor, ?int $book, ?string $chapter, ?int $before): array
    {
        $query = $this->db->table(self::TABLE.' as a')->join('ext_wiki_catalogues as c', 'a.catalogue_id', '=', 'c.id');
        $query->join(IssuePlans::TABLE.' as i','i.id','=','a.manuscript_id');
        if ($book !== null) {
            $this->editor($actor,$this->manuscripts->parent($book),$chapter);
            $query->where(['a.manuscript_id'=>$book,'a.chapter_id'=>$chapter]);
        } else {
            $query->where('a.user_id', $actor->id);
        }
        $rows = $query->when($before, static fn ($q) => $q->where('a.id', '<', $before))
            ->orderByDesc('a.id')->limit(21)->get(['a.id','a.manuscript_id','i.label','i.cutoff_at','i.locked_at', 'a.user_id', 'a.title', 'a.revision', 'a.discussion_id', 'c.title as book']);
        $users = $book !== null && $rows->isNotEmpty() ? User::query()->whereVisibleTo($actor)
            ->whereIntegerInRaw('users.id', $rows->pluck('user_id')->all())->pluck('username', 'id')->all() : [];
        $ids = $rows->pluck('discussion_id')->filter()->unique()->values()->all();
        $sources = $ids ? ExportPlan::documents($actor)->whereIntegerInRaw('discussions.id', $ids)
            ->pluck('discussions.title', 'discussions.id')->all() : [];
        $items = [];
        foreach ($rows->take(20) as $row) {
            $source = $sources[$row->discussion_id] ?? null;
            $items[] = ['manuscriptId'=>(string)$row->manuscript_id,'issue'=>$row->label,'cutoffAt'=>Input::iso($row->cutoff_at),'locked'=>(bool)$row->locked_at,
                'id' => (string) $row->id, 'title' => $row->title, 'revision' => (int) $row->revision,
                'book' => $row->book, 'username' => $users[$row->user_id] ?? null,
                'submitted' => $row->discussion_id !== null,
                'source' => $source === null ? null : ['id' => (string) $row->discussion_id, 'title' => $source]];
        }
        return ['items' => $items, 'next' => $rows->count() > 20 ? (string) $rows[19]->id : null];
    }

    private function lock(int $id): object
    {
        return $this->db->table('ext_wiki_catalogues')->where('id', $id)->lockForUpdate()->first()
            ?? throw new ApiError('catalogue_missing', 404);
    }

    public function invite(User $actor, int $book, array $body): array
    {
        $keys = ['chapterId', 'revisionId', 'username', 'title'];
        Input::fields($body,$keys,$keys);
        $mid = $book;
        $book = $this->manuscripts->parent($mid);
        $chapter = Input::text($body['chapterId'], 'chapterId', 48);
        $revision = Input::integer($body['revisionId'], 'revisionId', 1, PHP_INT_MAX);
        $title = trim(Input::text($body['title'], 'title', 200));
        $name = trim(Input::text($body['username'], 'username', 100));
        return $this->db->transaction(function () use ($actor, $book, $chapter, $revision, $title, $name,$mid): array {
            $row = $this->lock($book);
            $this->editor($actor, $book, $chapter, true);
            $row = $this->db->table(IssuePlans::TABLE)->where('id',$mid)->lockForUpdate()->first();
            if (!Manuscripts::quick($row)) throw new ApiError('issue_locked',409);
            if ((int) $row->head_id !== $revision) throw new ApiError('catalogue_conflict', 409);
            $draft = Input::decode($row->draft)['selection'];
            if (!in_array($chapter, array_column($draft['chapters'], 'id'), true)) Input::bad('chapterId');
            $user = User::query()->whereVisibleTo($actor)->where('users.username', $name)->value('users.id');
            if (!$user) Input::bad('username', 'assignment_user_missing');
            $fields = ['manuscript_id'=>$mid,'catalogue_id' => $book, 'chapter_id' => $chapter, 'user_id' => $user, 'title' => $title];
            $table = $this->db->table(self::TABLE);
            if ((clone $table)->where($fields)->exists()) throw new ApiError('assignment_exists', 409);
            $id = $table->insertGetId($fields);
            MemberNotices::record($this->db,$user,IssueNotice::KIND,'invite-'.$id,[
                'title'=>'你收到一份刊物约稿','route'=>'ext.wiki.editions','routeParams'=>[],
            ]);
            return ['id'=>(string)$id];
        }, 3);
    }

    public function change(User $actor, int $id, bool $remove, array $body): array
    {
        $keys = $remove ? ['revision'] : ['revision', 'entryId'];
        Input::fields($body, $keys, $keys);
        $revision = Input::integer($body['revision'], 'revision');
        $entry = $remove ? null : Input::id($body['entryId'], 'entryId');
        $book = $this->db->table(self::TABLE)->where('id', $id)->value('catalogue_id');
        if (!$book) throw new ApiError('assignment_missing', 404);
        return $this->db->transaction(function () use ($actor, $id, $revision, $entry, $book): array {
            $this->lock((int) $book);
            $record = $this->db->table(self::TABLE)->where('id', $id);
            $row = (clone $record)->lockForUpdate()->first() ?? throw new ApiError('assignment_missing', 404);
            if ((int) $row->user_id !== (int) $actor->id) {
                if ($entry !== null) throw new ApiError('permission_denied', 403);
                $this->editor($actor, (int) $book, $row->chapter_id, true);
            }
            if ($revision !== (int) $row->revision) throw new ApiError('assignment_changed', 409);
            if ($entry === null) {
                $record->delete();
            } else {
                if (strlen($entry) > 10 || ($this->plan->find($actor, '#'.$entry)[0]['id'] ?? null) !== $entry) {
                    Input::bad('entryId', 'assignment_entry_missing');
                }
                if ($row->manuscript_id) {
                    $plan = $this->db->table(PublicationPlans::TABLE)->where('catalogue_id',$book)->first();
                    if ($plan) MemberNotices::record($this->db,$plan->publisher_id,IssueNotice::KIND,'submitted-'.$id,[
                        'title'=>'刊物约稿已提交','route'=>'ext.wiki.manuscript','routeParams'=>['publication'=>(string)$book,'manuscript'=>(string)$row->manuscript_id],
                    ]);
                }
                $record->update(['discussion_id' => $entry, 'revision' => $revision + 1]);
            }
            return ['id' => (string) $id];
        }, 3);
    }
}

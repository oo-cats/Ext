<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;

/** Manuscript identity and lock order are independent of the calendar. */
final readonly class IssuePlans
{
    public const TABLE = Manuscripts::TABLE;

    public function __construct(private ConnectionInterface $db) {}

    public function book(int $id, bool $lock = false): object
    {
        return $this->db->table('ext_wiki_catalogues')->where('id', $id)
            ->when($lock, static fn ($q) => $q->lockForUpdate())->first() ?? throw new ApiError('catalogue_missing', 404);
    }

    public function plan(int $id, bool $lock = false): ?object
    {
        return $this->db->table(PublicationPlans::TABLE)->where('catalogue_id', $id)
            ->when($lock, static fn ($q) => $q->lockForUpdate())->first();
    }

    public function find(int $id, int $manuscriptId, bool $lock = false, bool $summary = false): ?object
    {
        return $this->db->table(self::TABLE)->where(['catalogue_id' => $id, 'id' => $manuscriptId])
            ->when($summary, static fn ($q) => $q->select(['id','catalogue_id','title','label','issue_date','slot_key','head_id',
                'revision_id','draft','state','version','error','automatic','note','proof_id','last_number','plan_generation',
                'current_id','starts_at','cutoff_at','release_at','locked_at','guest','schedule','publisher_id','lease']))
            ->when($lock, static fn ($q) => $q->lockForUpdate())->first();
    }

    public function issue(User $actor, object $book, int $manuscriptId, bool $lock = false, bool $summary = false): object
    {
        return $this->find($book->id, $manuscriptId, $lock, $summary) ?? throw new ApiError('manuscript_missing', 404);
    }
}

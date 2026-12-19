<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Invitations and shared candidates can change without a new manuscript revision. */
final class ChapterRemoval
{
    public static function impact(ConnectionInterface $db, int $mid, array $chapters, bool $lock = false): array
    {
        $invitations = $db->table(Assignments::TABLE)->where('manuscript_id', $mid)->whereIn('chapter_id', $chapters)
            ->selectRaw('chapter_id, COUNT(*) AS total, COUNT(discussion_id) AS submitted, MAX(id) AS last_id, SUM(revision) AS revisions')
            ->groupBy('chapter_id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('chapter_id');
        $waiting = $db->table(EditorialSelections::TABLE)->where('manuscript_id', $mid)->whereIn('section_key', $chapters)
            ->selectRaw('section_key, COUNT(*) AS total, MAX(id) AS last_id')
            ->groupBy('section_key')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('section_key');
        $result = [];
        foreach ($chapters as $chapter) {
            $a = $invitations->get($chapter);
            $c = $waiting->get($chapter);
            // At a fixed manuscript revision, new rows have increasing ids and submissions bump revision.
            $result[$chapter] = [
                'chapter'=>$chapter, 'assignments'=>(int)($a->total ?? 0), 'submitted'=>(int)($a->submitted ?? 0),
                'candidates'=>(int)($c->total ?? 0),
                'stamp'=>hash('sha256', Input::json([$mid, $chapter, $a, $c])),
            ];
        }
        return $result;
    }

    /** Called under the catalogue and manuscript locks, before writing the new revision. */
    public static function apply(ConnectionInterface $db, int $mid, array $before, array $after, array $decisions): void
    {
        $retained = array_column($after, 'id');
        $removed = array_diff(array_column($before, 'id'), $retained);
        if (!$removed) return;
        $choices = [];
        foreach ($decisions as $choice) {
            $choice = Input::object($choice, 'removals');
            $fields = ['chapter','stamp','target'];
            Input::fields($choice, $fields, $fields);
            $key = Input::text($choice['chapter'], 'chapter', 48);
            if (isset($choices[$key]) || !in_array($key, $removed, true)) Input::bad('removals');
            $choices[$key] = $choice;
        }
        foreach (self::impact($db, $mid, $removed, true) as $impact) {
            if (!$impact['assignments'] && !$impact['candidates']) continue;
            $chapter = $impact['chapter'];
            $choice = $choices[$chapter] ?? null;
            if (($choice['stamp'] ?? null) !== $impact['stamp'] ||
                ($choice['target'] !== null && !in_array($choice['target'], $retained, true))) {
                throw new ApiError('chapter_impact_changed', 409, meta: $impact);
            }
            $assignments = $db->table(Assignments::TABLE)->where(['manuscript_id'=>$mid,'chapter_id'=>$chapter]);
            $candidates = $db->table(EditorialSelections::TABLE)->where(['manuscript_id'=>$mid,'section_key'=>$chapter]);
            $target = $choice['target'];
            if ($target === null) {
                if ($impact['assignments']) $assignments->delete();
                if ($impact['candidates']) $candidates->delete();
                continue;
            }
            try {
                if ($impact['assignments']) $assignments->increment('revision', 1, ['chapter_id'=>$target]);
            } catch (UniqueConstraintViolationException) {
                throw new ApiError('chapter_assignment_duplicate', 409, meta: $impact);
            }
            if ($impact['candidates']) $candidates->update(['section_key'=>$target]);
        }
    }
}

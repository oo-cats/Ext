<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** A chapter job holds a pointer to a retained edition. It never duplicates the source or its images. */
final readonly class ChapterFiles
{
    private const TABLE = 'ext_document_exports';

    public function __construct(private ConnectionInterface $db, private Editions $editions, private ExportJobs $jobs, private CatalogueGrants $grants) {}

    private static function key(string $edition, string $chapter): string
    {
        return hash('sha256', 'chapter-v1/'.$edition.'/'.$chapter);
    }

    /** Enqueue one lightweight pointer per non-empty chapter, in the signing transaction. */
    public static function enqueue(ConnectionInterface $db, string $edition, int $publisher): void
    {
        $row = $db->table('ext_wiki_editions')->where(['id'=>$edition, 'chapter_files'=>true])
            ->whereNotNull('published_at')->whereNull('withdrawn_at')->first(['outline']);
        if (!$row) return;
        $now = gmdate('Y-m-d H:i:s');
        $jobs = [];
        // Parent chapters also contain the articles of their descendants.
        $parents = [];
        $selected = [];
        $outline = Input::decode($row->outline);
        foreach ($outline as $i => $chapter) {
            $parents = array_slice($parents, 0, $chapter['depth']);
            $parents[] = $i;
            if ($chapter['items']) foreach ($parents as $n) $selected[$n] = true;
        }
        foreach (array_intersect_key($outline, $selected) as $chapter) {
            $key = self::key($edition, $chapter['id']);
            $jobs[] = [
                'id' => bin2hex(random_bytes(16)), 'chapter_of' => $edition, 'chapter_key' => $key,
                'request_hash' => $key, 'title' => mb_substr($chapter['title'], 0, 200),
                'manifest' => Input::json(['chapter' => $chapter['id']]),
                'owner_id' => $publisher, 'status' => 'queued', 'created_at' => $now,
            ];
        }
        foreach (array_chunk($jobs, 50) as $batch) $db->table(self::TABLE)->insertOrIgnore($batch);
    }

    public function ready(string $edition): array
    {
        $ids = [];
        foreach ($this->db->table(self::TABLE)->where(['chapter_of' => $edition, 'status' => 'ready'])
            ->pluck('manifest', 'chapter_key') as $key => $manifest) {
            $chapter = Input::decode($manifest)['chapter'];
            if (hash_equals(self::key($edition, $chapter), $key)) $ids[$chapter] = true;
        }
        return $ids;
    }

    public function retry(User $actor, string $id, string $chapter): array
    {
        $edition = $this->editions->load($actor, $id);
        return $this->db->transaction(function () use ($actor, $id, $chapter, $edition): array {
            $this->grants->requirePublish($actor, (int) $edition->catalogue_id, true);
            $active = $this->db->table('ext_wiki_editions')->where('id', $id)
                ->whereNotNull('published_at')->whereNull('withdrawn_at')->lockForUpdate()->value('chapter_files');
            if (!$active) throw new ApiError('edition_unavailable', 404);
            $changed = $this->db->table(self::TABLE)->where([
                'chapter_of' => $id, 'chapter_key' => self::key($id, $chapter), 'status' => 'failed',
            ])->update(['status' => 'queued', 'owner_id' => $actor->id, 'failure' => null, 'worker_token' => null]);
            if (!$changed) throw new ApiError('edition_retry_unavailable', 409);
            return ['status'=>'queued'];
        }, 3);
    }

    public function open(User $actor, string $id, string $chapter): array
    {
        $edition = $this->editions->load($actor, $id);
        if (!$edition->chapter_files) throw new ApiError('edition_unavailable', 404);
        $job = $this->db->table(self::TABLE)->where([
            'chapter_of' => $id, 'chapter_key' => self::key($id, $chapter), 'status' => 'ready',
        ])->first();
        if (!$job) throw new ApiError('export_not_ready', 409);
        return $this->editions->openVerified($job->id, $job->worker_token, $job->file_hash, $edition->title.' · '.$job->title);
    }

    /** Only the original immutable scope and the original image references are used. */
    public function source(object $job): array
    {
        $parent = $this->db->table(self::TABLE.' as j')->join('ext_wiki_editions as e', 'e.id', '=', 'j.id')
            ->where(['j.id' => $job->chapter_of, 'j.status' => 'ready', 'e.chapter_files' => true])
            ->whereNotNull('e.published_at')->whereNull('e.withdrawn_at')->first(['j.id','j.manifest']);
        if (!$parent) throw new ApiError('edition_unavailable', 404);
        $this->jobs->verifyEdition($parent);
        $manifest = Input::decode($parent->manifest);
        $chapter = Input::decode($job->manifest)['chapter'];
        if (!hash_equals(self::key($parent->id, $chapter), $job->chapter_key)) throw new ApiError('edition_manifest_invalid');
        $start = null;
        $included = $assets = [];
        foreach ($manifest['chapters'] as $c) {
            if ($c['id'] === $chapter) $start = $c['depth'];
            elseif ($start !== null && $c['depth'] <= $start) break;
            if ($start === null) continue;
            foreach ($c['ids'] as $entry) {
                $included[$entry] = true;
                $assets += array_flip($manifest['pages'][$entry]['assetIds']);
            }
        }
        if (!$included) throw new ApiError('edition_unavailable', 404);
        $manifest['assets'] = array_intersect_key($manifest['assets'], $assets);
        $manifest['excerpt'] = ['chapter' => $chapter, 'entries' => $included, 'edition' => $parent->id];
        return $manifest;
    }
}

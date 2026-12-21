<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Foundation\Paths;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\PostAccess;
use Local\Ext\Attachments\References;
use Local\Ext\Wiki\WikiImages;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class ExportJobs
{
    private const SCOPE = 'document.export';

    public function __construct(private ConnectionInterface $db, private ExportPlan $plans,
        private References $references, private Paths $paths, private CatalogueGrants $grants, private CoverSources $covers) {}

    public function directory(): string
    {
        $dir = $this->paths->storage.'/ext-document-exports';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new ApiError('export_storage_unavailable', 503);
        return $dir;
    }

    private function rows()
    {
        return $this->db->table('ext_document_exports');
    }

    private function assets(User $actor, array $ids, bool $batch = false): array
    {
        if (!$ids) return [];
        if (!$batch && count($ids) > 150) throw new ApiError('export_media_too_large', 422);
        $rows = $this->db->table('ext_attachments as a')->join('ext_file_blobs as b', 'b.id', '=', 'a.blob_id')
            ->whereIn('a.id', $ids)->where('a.kind', Kind::Image->value)->whereNull('a.trashed_at')->whereNull('a.restricted_at')
            ->get(['a.id', 'a.user_id', 'a.mime', 'a.bytes', 'b.sha256']);
        $permitted = $this->db->table('ext_attachment_refs')->whereIn('attachment_id', $ids)
            ->whereIn('scope', ['post', WikiImages::SCOPE])
            ->whereIn('post_id', PostAccess::visiblePosts($actor)->select('posts.id'))->pluck('attachment_id')->flip();
        $files = [];
        $bytes = 0;
        foreach ($rows as $row) {
            if ((int) $row->user_id !== (int) $actor->id && !$permitted->has($row->id) && !$this->references->allowed($actor, $row->id)) continue;
            $bytes += (int) $row->bytes;
            $files[$row->id] = ['sha256' => $row->sha256, 'mime' => $row->mime, 'bytes' => (int) $row->bytes];
        }
        if (!$batch && $bytes > 64 * 1024 * 1024) throw new ApiError('export_media_too_large', 422);
        ksort($files);
        return $files;
    }

    public function authorizeManifest(User $actor, array $manifest): void
    {
        if (!$this->permitted($actor, [self::scope($manifest)])) {
            throw new ApiError('export_access_changed', 403);
        }
    }

    public static function scope(array $manifest): array
    {
        $firstPosts = $replies = [];
        foreach ($manifest['pages'] as $discussion => $page) {
            $firstPosts[$discussion] = $page['post'];
            foreach ($page['replies'] as $reply) {
                if (isset($replies[$reply['post']])) throw new ApiError('export_access_changed', 403);
                $replies[$reply['post']] = $discussion;
            }
        }
        return compact('firstPosts', 'replies') + [
            'ids' => array_keys($manifest['pages'] + $manifest['titles']), 'tags' => $manifest['scopeTags'],
            'authors' => $manifest['authors'] ?? [], 'cover'=>$manifest['cover']['image'] ?? null, 'assets' => $manifest['assets']];
    }

    /** Check a catalogue page in batches, without fetching the frozen article HTML. */
    public function permitted(User $actor, array $scopes): array
    {
        if (!$scopes || !$actor->can('viewForum')) return [];
        $scopes = array_filter($scopes, static fn ($scope) => !empty($scope['firstPosts']) && isset($scope['replies']));
        if (!$scopes) return [];
        $collect = static fn ($key) => array_unique(array_merge(...array_column($scopes, $key)));
        $ids = $posts = $replyIds = [];
        foreach (array_chunk($collect('ids'), 2000) as $batch) {
            $ids += ExportPlan::documents($actor)->whereIntegerInRaw('discussions.id', $batch)
                ->pluck('discussions.first_post_id', 'discussions.id')->all();
        }
        foreach ($scopes as $scope) $replyIds += $scope['replies'];
        foreach (array_chunk(array_keys($replyIds), 2000) as $batch) {
            $posts += PostSources::visible($actor)->whereIntegerInRaw('posts.id', $batch)
                ->pluck('posts.discussion_id', 'posts.id')->all();
        }
        $tags = $collect('tags');
        if ($tags) $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $tags)->pluck('tags.id')->all();
        $authors = $collect('authors');
        if ($authors) $authors = User::query()->whereVisibleTo($actor)->whereIntegerInRaw('users.id', $authors)->pluck('users.id')->all();
        $files = $this->assets($actor, array_keys(array_replace(...array_column($scopes, 'assets'))), true);
        $visible = ['ids' => $ids, 'tags' => array_flip($tags), 'authors' => array_flip($authors)];
        $accepted = $this->covers->permitted(array_filter(array_column($scopes,'cover')));
        return array_filter($scopes, static function ($scope) use ($visible, $files, $accepted, $posts) {
            // The same post may occur in several editions on either side of a move.
            foreach ($scope['firstPosts'] as $discussion => $first) {
                if (($visible['ids'][$discussion] ?? null) !== $first) return false;
            }
            foreach ($scope['replies'] as $post => $discussion) {
                if (!isset($scope['firstPosts'][$discussion]) || $scope['firstPosts'][$discussion] === $post
                    || ($posts[$post] ?? null) !== $discussion) return false;
            }
            if (!empty($scope['cover']) && !isset($accepted[$scope['cover']['assetId']])) return false;
            foreach ($visible as $kind => $set) {
                foreach ($scope[$kind] as $id) if (!isset($set[$id])) return false;
            }
            foreach ($scope['assets'] as $id => $asset) {
                if (($files[$id] ?? null) !== $asset) return false;
            }
            return true;
        });
    }

    public function freeze(User $actor, array $request, array $baseline = [], array $refreshPostIds = []): array
    {
        $manifest = $this->plans->freeze($actor, $request, $baseline, $refreshPostIds);
        $manifest['assets'] = $this->assets($actor, $manifest['assetIds']);
        unset($manifest['assetIds']);
        foreach ($manifest['retainedAssets'] as $file => $_) {
            if (!isset($baseline['assets'][$file]) || ($manifest['assets'][$file] ?? null) !== $baseline['assets'][$file]) {
                throw new ApiError('export_access_changed', 403);
            }
        }
        unset($manifest['retainedAssets']);
        if (isset($request['cover'])) {
            $manifest['cover'] = $this->covers->freeze($actor, CoverSources::normalize($request['cover']), $request['catalogueId'] ?? null);
        }
        self::checkMedia($manifest);
        return $manifest;
    }

    public static function checkMedia(array $manifest): void
    {
        $files = $manifest['assets'];
        if ($image = $manifest['cover']['image'] ?? null) $files[$image['id']] = $image;
        $unique = array_column($files,'bytes','sha256');
        if (count($files) > 150 || array_sum($unique) > 64 * 1024 * 1024) throw new ApiError('export_media_too_large',422);
        $excess = strlen(Input::json($manifest)) - ExportPlan::MAX_SOURCE_BYTES;
        if ($excess > 0) self::reportOverflow($manifest['pages'], $excess);
    }

    /** Only on failure, peel off complete sources from the end to locate the one crossing the limit. */
    private static function reportOverflow(array $pages, int $excess): never
    {
        foreach (array_reverse($pages, true) as $id => $page) {
            $location = ['discussionId' => (string) $id];
            foreach (array_reverse($page['replies'], true) as $i => $reply) {
                $excess -= strlen(Input::json($reply)) + ($i ? 1 : 0);
                if ($excess <= 0) {
                    throw new ApiError('export_scope_too_large', 422, meta: $location + ['postId' => (string) $reply['post']]);
                }
            }
            $page['replies'] = [];
            $excess -= strlen(Input::json($page)) + strlen('"'.$id.'":') + ($id === array_key_first($pages) ? 0 : 1);
            if ($excess <= 0) {
                throw new ApiError('export_scope_too_large', 422, meta: $location + ['postId' => (string) $page['post']]);
            }
        }
        throw new ApiError('export_scope_too_large', 422);
    }

    /** Called with the target manuscript locked. Whole issues and their chapters share the queue. */
    public function enqueue(User $actor, string $id, string $hash, string $title, array $manifest): void
    {
        self::checkMedia($manifest);
        $assets = $manifest['assets'];
        if ($image = $manifest['cover']['image'] ?? null) {
            $this->covers->hold($actor,'export:'.$id,$manifest['cover'],$manifest['cover']['catalogueId'] ?? null);
            $assets[$image['id']] = $image;
        }
        $this->references->replace(self::SCOPE, $id, Kind::Image, array_keys($assets), null);
        $this->rows()->insert([
            'id' => $id, 'title' => $title, 'status' => 'queued', 'owner_id' => $actor->id,
            'request_hash' => $hash, 'manifest' => Input::json($manifest), 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function verifyEdition(object $job): void
    {
        $hash = $this->db->table('ext_wiki_editions')->where('id', $job->id)->value('manifest_hash');
        if (!$hash || !hash_equals($hash, hash('sha256', $job->manifest))) throw new ApiError('edition_manifest_invalid', 409);
    }

    public function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $now = gmdate('Y-m-d H:i:s');
            $job = $this->rows()->whereNull('expires_at')->where(static function ($q) use ($now) {
                $q->where('status', 'queued')->orWhere(static fn ($q) => $q->where('status', 'rendering')->where('lease_until', '<', $now));
            })->orderByRaw('chapter_of is not null')->orderBy('created_at')->orderBy('id')->lock('for update skip locked')->first();
            if (!$job) return null;
            $job->worker_token = bin2hex(random_bytes(16));
            $this->rows()->where('id', $job->id)->update(['status' => 'rendering', 'worker_token' => $job->worker_token,
                'lease_until' => gmdate('Y-m-d H:i:s', time() + 600), 'failure' => null]);
            return $job;
        }, 3);
    }

    public function finish(object $job, ?string $failure, array $warnings = [], array $positions = []): bool
    {
        // Hash outside all locks. A worker with a stale lease can never attach its file.
        $path = $this->directory().'/'.$job->id.'-'.$job->worker_token.'.pdf';
        $hash = $failure === null ? hash_file('sha256', $path) : null;
        if ($hash === false) throw new ApiError('export_file_missing', 409);
        $chapter = $job->chapter_of !== null;
        $extra = $chapter && !$failure ? ['file_hash' => $hash, 'file_bytes' => filesize($path)] : [];

        return $this->db->transaction(function () use ($job, $failure, $warnings, $chapter, $hash, $positions, $extra): bool {
            if (!$chapter) {
                $edition = $this->db->table('ext_wiki_editions')->find($job->id, ['catalogue_id','manuscript_id']);
                if (!$edition || !$edition->manuscript_id) return false;
                $this->db->table('ext_wiki_catalogues')->where('id', $edition->catalogue_id)->lockForUpdate()->first(['id']);
                $manuscript = $this->db->table('ext_wiki_manuscripts')->where([
                    'id' => $edition->manuscript_id, 'catalogue_id' => $edition->catalogue_id,
                    'proof_id' => $job->id, 'state' => 'rendering',
                ])->lockForUpdate()->first();
                if (!$manuscript) return false;
            }
            if (!$failure) {
                $owner = User::query()->find($job->owner_id);
                if (!$owner) throw new ApiError('export_access_changed', 403);
                if ($chapter) {
                    $scope = $this->db->table('ext_wiki_editions')->where('id', $job->chapter_of)
                        ->whereNotNull('published_at')->whereNull('withdrawn_at')->lockForUpdate()->value('access_scope');
                    if (!$scope || !$this->permitted($owner, [Input::decode($scope)])) throw new ApiError('export_access_changed', 403);
                } else {
                    $access = $this->grants->access($owner, $edition->catalogue_id, true);
                    if (!$access['edit'] && !$access['publish']) throw new ApiError('permission_denied', 403);
                    $this->verifyEdition($job);
                    $this->authorizeManifest($owner, Input::decode($job->manifest));
                }
            }
            $changed = $this->rows()->where(['id' => $job->id, 'status' => 'rendering', 'worker_token' => $job->worker_token])
                ->whereNull('expires_at')->update([
                    'status' => $failure === null ? 'ready' : 'failed', 'failure' => $failure,
                    'warnings' => $warnings ? Input::json($warnings) : null, 'lease_until' => null,
                ] + $extra);
            if (!$changed || $chapter) return (bool) $changed;
            if (!$failure) {
                $rows = [];
                $editionData = ['pdf_hash' => $hash];
                if (isset($positions['intro'])) {
                    $editionData['design->introPage'] = $positions['intro'];
                    unset($positions['intro']);
                }
                foreach ($positions as $entry => $targets) {
                    $rows[] = ['edition_id' => $job->id, 'discussion_id' => $entry, 'positions' => Input::json($targets)];
                }
                foreach (array_chunk($rows, 30) as $batch) $this->db->table('ext_wiki_pdf_positions')->insert($batch);
                $this->db->table('ext_wiki_editions')->where('id', $job->id)->update($editionData);
            }
            // Rendering only prepares a private proof. Only the signing transaction publishes.
            IssuePublication::rendered($this->db, $manuscript, $job, $failure);
            return true;
        }, 3);
    }

    public function releaseImages(string $id, bool $plan = false): void
    {
        $this->covers->release(($plan ? 'plan:' : 'export:').$id);
        $this->references->replace($plan ? 'document.plan' : self::SCOPE, $id, Kind::Image, [], null);
    }

    private function purge(object $job): void
    {
        if ($job->worker_token) {
            $path = $this->directory().'/'.$job->id.'-'.$job->worker_token.'.pdf';
            if (is_file($path) && !unlink($path)) throw new \RuntimeException('export_storage_unavailable');
        }
        $this->releaseImages($job->id);
        $this->rows()->where('id', $job->id)->delete();
    }

    public function clean(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach ($this->rows()->where('expires_at', '<=', $now)->where(static fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
            ->limit(50)->pluck('id') as $id) {
            $this->db->transaction(function () use ($id, $now): void {
                $job = $this->rows()->where('id', $id)->lockForUpdate()->first(['id', 'worker_token', 'lease_until', 'expires_at']);
                if ($job && (!$job->lease_until || $job->lease_until <= $now) && $job->expires_at !== null && $job->expires_at <= $now) {
                    $this->purge($job);
                }
            });
        }
    }

    /** Daily, separate from the minute worker. Check retained PDF paths with one query per batch. */
    public function cleanOrphans(): void
    {
        $batch = [];
        foreach (new \FilesystemIterator($this->directory()) as $item) {
            $name = $item->getFilename();
            if ($item->getMTime() > time() - 3600 || !preg_match('/^([a-f0-9]{32})-([a-f0-9]{32})\.(work|pdf)$/D', $name, $parts)) continue;
            if ($parts[3] === 'work') {
                PdfWorker::removeWork($item->getPathname());
            } else {
                $batch[$parts[1]][$parts[2]] = $item->getPathname();
                if (count($batch) >= 100) {
                    $this->removeOrphanBatch($batch);
                    $batch = [];
                }
            }
        }
        if ($batch) $this->removeOrphanBatch($batch);
    }

    private function removeOrphanBatch(array $batch): void
    {
        foreach ($this->rows()->whereIn('id', array_keys($batch))->get(['id', 'worker_token']) as $row) {
            unset($batch[$row->id][$row->worker_token]);
        }
        foreach ($batch as $paths) {
            foreach ($paths as $path) if (is_file($path)) unlink($path);
        }
    }
}

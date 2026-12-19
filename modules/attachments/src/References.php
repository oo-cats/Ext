<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Foundation\ValidationException;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

final class References
{
    /** @var array<string, class-string<ReferenceAccess>> */
    private array $readers = [];

    public function __construct(private readonly ConnectionInterface $db, private readonly Container $container) {}

    /** @param class-string<ReferenceAccess> $reader */
    public function register(string $scope, string $reader): void
    {
        if (isset($this->readers[$scope]) || !is_subclass_of($reader, ReferenceAccess::class)) {
            throw new InvalidArgumentException('Invalid or duplicate attachment reference scope.');
        }
        $this->readers[$scope] = $reader;
    }

    public function allowed(User $actor, string $attachment): bool
    {
        $references = $this->db->table('ext_attachment_refs')->where('attachment_id', $attachment);
        foreach ($this->readers as $scope => $reader) {
            if ($this->container->make($reader)->allows($actor, (clone $references)->where('scope', $scope))) {
                return true;
            }
        }

        return false;
    }

    public function inUse(array $ids): array
    {
        return $this->db->table('ext_attachment_refs')->whereIn('attachment_id', $ids)->distinct()->pluck('attachment_id')->all();
    }

    public function bySubject(string $scope, string $subject, Kind $kind): Builder
    {
        return $this->db->table('ext_attachment_refs')->where([
            'scope' => $scope, 'subject_id' => $subject, 'kind' => $kind->value,
        ]);
    }

    public function forSubjects(string $scope, array $subjects, bool $lock = false): array
    {
        if ($subjects === []) {
            return [];
        }

        return $this->db->table('ext_attachment_refs')->where('scope', $scope)->whereIn('subject_id', $subjects)
            ->when($lock, static fn (Builder $query) => $query->sharedLock())
            ->get(['kind', 'attachment_id'])->groupBy('kind')
            ->map(static fn ($rows) => $rows->pluck('attachment_id')->unique()->values()->all())->all();
    }

    public function visiblePostAttachments(User $actor, Kind $kind): Builder
    {
        return $this->db->table('ext_attachment_refs')->where(['scope' => 'post', 'kind' => $kind->value])
            ->whereIn('post_id', PostAccess::visiblePosts($actor)->select('posts.id'))->select('attachment_id');
    }

    public function postImages(string $scope, User $viewer, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $visible = Post::query()->whereVisibleTo($viewer)->whereNull('posts.hidden_at')
            ->whereRelation('discussion', 'discussions.hidden_at', null)
            ->whereIntegerInRaw('posts.id', $postIds)->select('posts.id');

        return $this->db->table('ext_attachment_refs as ref')
            ->join('ext_attachments as file', 'file.id', '=', 'ref.attachment_id')
            ->where('ref.scope', $scope)->where('ref.kind', Kind::Image->value)
            ->where('file.kind', Kind::Image->value)->whereNull('file.trashed_at')->whereNull('file.restricted_at')
            ->whereIn('ref.post_id', $visible)->pluck('file.id', 'ref.post_id')->all();
    }

    public function canUseImage(string $id, int $actorId, ?string $retainedId): bool
    {
        return $this->db->table('ext_attachments')->where('id', $id)
            ->where('kind', Kind::Image->value)->whereNull('trashed_at')->whereNull('restricted_at')
            ->when($id !== $retainedId, static fn (Builder $query) => $query->where('user_id', $actorId))
            ->exists();
    }

    /** @param list<string> $ids Unique attachment IDs */
    public function canUseImages(array $ids, int $actorId): bool
    {
        return $ids === [] || $this->db->table('ext_attachments')->whereIn('id', $ids)
            ->where('kind', Kind::Image->value)->whereNull('trashed_at')->whereNull('restricted_at')->where('user_id', $actorId)->count() === count($ids);
    }

    /**
     * Call within the subject's write transaction. A null owner is for a provider that validated
     * the right to use these attachments through its own domain rules.
     */
    public function replace(string $scope, string $subject, Kind $kind, array $ids, ?int $owner, bool $ignoreUnowned = false, ?int $sourcePostId = null,
        array $shared = []): void
    {
        if (!$this->db->transactionLevel() || !preg_match('/^[a-z][a-z0-9_.-]{0,47}$/D', $scope)
            || !preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/D', $subject)
            || ($scope === 'post' && !preg_match('/^[1-9][0-9]{0,9}$/D', $subject))) {
            throw new InvalidArgumentException('Attachment references require a valid subject and its write transaction.');
        }

        if ($scope === 'post') {
            $sourcePostId = (int) $subject;
        }
        if ($sourcePostId !== null && $sourcePostId < 1) {
            throw new InvalidArgumentException('Invalid attachment source post.');
        }
        $refs = $this->bySubject($scope, $subject, $kind);
        $stored = (clone $refs)->pluck('attachment_id')->all();
        $removed = array_diff($stored, $ids);
        $added = array_values(array_diff(array_unique($ids), $stored));
        if ($added !== []) {
            $files = $this->db->table('ext_attachments')->where('kind', $kind->value)->whereIn('id', $added);
            if ($owner !== null) {
                $files->where(static fn (Builder $query) => $query->where('user_id', $owner)->orWhereIn('id', $shared));
            }
            $rows = $files->orderBy('id')->lockForUpdate()->get(['id', 'trashed_at', 'restricted_at']);
            if ((!$ignoreUnowned && $rows->count() !== count($added)) || $rows->contains(static fn ($file) => $file->trashed_at !== null || $file->restricted_at !== null)) {
                throw new ValidationException(['content' => '请选择可用且有权引用的附件。']);
            }
            $this->db->table('ext_attachment_refs')->insert($rows->map(static fn ($file) => [
                'scope' => $scope, 'subject_id' => $subject, 'kind' => $kind->value,
                'attachment_id' => $file->id, 'post_id' => $sourcePostId,
            ])->all());
        }
        if ($removed !== []) {
            $refs->whereIn('attachment_id', $removed)->delete();
        }
    }
}

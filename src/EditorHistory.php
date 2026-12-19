<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;

/** Metadata pages and a single authorized snapshot for editors that restore into their working copy. */
final readonly class EditorHistory
{
    public function __construct(private RevisionTypes $types, private RevisionHistory $history) {}

    public function page(User $actor, string $kind, string $subject, ?int $before): array
    {
        $rows = $this->types->published($actor, $kind)->where('subject', $subject)
            ->when($before !== null, static fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(21)->get();
        $page = $rows->take(20);
        return [$page->map(RevisionHistory::metadata(...))->all(),
            ['nextCursor' => $rows->count() > 20 ? (string) $page->last()->id : null]];
    }

    public function read(User $actor, string $kind, string $subject, int $id): array
    {
        if (!$this->types->published($actor, $kind)->where(['id' => $id, 'subject' => $subject])->exists()) {
            throw new ApiError('revision_not_found', 404);
        }
        return $this->history->get($kind, $subject, $id) + ['headId' => $this->history->head($kind, $subject)];
    }
}

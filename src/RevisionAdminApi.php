<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;

/** Published history across modules. Candidate content is served by its owning proposal policy. */
final class RevisionAdminApi extends Api
{
    public function __construct(private readonly RevisionTypes $types, private readonly RevisionHistory $history,
        private readonly DomainRevisionRestore $restore) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertAdmin();
        Input::fields($query, ['kind', 'subject', 'before']);
        $kind = isset($query['kind']) ? Input::typeKey($query['kind']) : null;
        $subject = isset($query['subject']) ? Input::text($query['subject'], 'subject', 120) : null;
        $before = isset($query['before']) ? (int) Input::id($query['before'], 'before') : null;
        if (isset($route['id'])) {
            if ($kind === null || $subject === null) {
                Input::bad('subject');
            }
            $id = (int) Input::id($route['id'], 'id');
            if (!$this->types->published($actor, $kind)->where(compact('id', 'kind', 'subject'))->exists()) {
                throw new ApiError('revision_not_found', 404);
            }
            $commit = $this->history->get($kind, $subject, $id);
            $commit += compact('kind', 'subject');
            $commit['restore'] = $this->restore->availability($actor, $commit);
            if (($preview = $this->types->preview($actor, $commit)) !== null) {
                $commit['preview'] = $preview;
            }
            return $this->response($commit);
        }
        $rows = $this->types->published($actor, $kind)
            ->when($subject !== null, static fn ($q) => $q->where('subject', $subject))
            ->when($before !== null, static fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(31)->get(['id','parent_id','kind','subject','author_id','created_at']);
        $page = $rows->take(30)->values();
        $this->types->describe($actor, $page);
        $names = User::query()->whereIntegerInRaw('id', $page->pluck('author_id')->filter()->unique()->all())
            ->pluck('username', 'id');
        foreach ($page as $row) $row->authorName = $names[$row->author_id] ?? null;

        return $this->response($page->all(), meta: ['types' => $this->types->labels(), 'next' => $rows->count() > 30 ? (string) $page->last()->id : null]);
    }
}

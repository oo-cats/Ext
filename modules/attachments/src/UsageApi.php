<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionTypes;
use Local\Ext\Common\Tokens;
use Local\Ext\Style\StyleModeration;
use Local\Ext\Wiki\ProposalInbox;
use Local\Ext\Wiki\WikiRevisionMedia;

final class UsageApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Attachments $files,
        private readonly Tokens $tokens, private readonly StyleModeration $styles,
        private readonly RevisionTypes $revisions, private readonly ProposalInbox $proposals) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        Input::fields($query, ['cursor', 'limit']);
        $id = $route['id'];
        if (!$this->files->owned((int) $actor->id)->where('id', $id)->exists()) {
            throw new ApiError('attachment_not_found', 404);
        }

        // Filter first, since even a signed pagination cursor can disclose subject IDs.
        $all = $this->db->table('ext_attachment_refs')->where('attachment_id', $id);
        $visible = function (Builder $refs) use ($actor, $id): void {
            $refs->where(static fn (Builder $q) => $q->whereIn('scope', ['post', 'wiki.image'])
                ->whereNotNull('post_id')->whereIn('post_id', PostAccess::visiblePosts($actor)->select('posts.id')))
                ->orWhere(fn (Builder $q) => $q->where('scope', WikiRevisionMedia::PUBLISHED)
                    ->whereIn('subject_id', $this->revisions->published($actor, 'wiki')->select('id')))
                ->orWhere(fn (Builder $q) => $q->where('scope', WikiRevisionMedia::PENDING)
                    ->whereIn('subject_id', $this->proposals->visible($actor)->where('status', 'open')->select('id')))
                ->orWhere(static fn (Builder $q) => $q->whereIn('scope', ['profile', 'profile-draft', 'profile-showcase'])
                    ->where('subject_id', (string) $actor->id))
                ->orWhere(static fn (Builder $q) => $q->where(['scope' => 'music.track', 'subject_id' => $id]));
            if ($actor->hasPermission('local-ext.styles.design')) {
                $this->styles->allowOwnedReferences($refs, (int) $actor->id);
            }
        };
        $unavailable = !isset($query['cursor']) && (clone $all)->whereNot($visible)->exists();
        [$references, $cursor] = $this->tokens->page($all->where($visible), $query, 'file-usage:'.$actor->id.':'.$id,
            column: 'subject_id', time: 'scope');

        $postIds = $references->pluck('post_id')->filter()->all();
        $posts = $postIds === [] ? [] : PostAccess::visiblePosts($actor)->whereIntegerInRaw('posts.id', $postIds)
            ->with('discussion:id,title')->get(['posts.id', 'posts.discussion_id', 'posts.number'])->keyBy('id');
        $versions = $this->styles->designsForVersions($references->where('scope', 'style-version')->pluck('subject_id')->all(),
            (int) $actor->id);
        $pending = $references->where('scope', WikiRevisionMedia::PENDING)->whereNull('post_id')->pluck('subject_id');
        $titles = $pending->isEmpty() ? [] : $this->proposals->visible($actor)->where('status', 'open')
            ->whereIntegerInRaw('id', $pending->all())->pluck('title', 'id');
        $items = [];
        foreach ($references as $ref) {
            $item = ['id' => $ref->scope.':'.$ref->subject_id, 'scope' => $ref->scope, 'subjectId' => $ref->subject_id];
            if ($ref->post_id !== null) {
                $post = $posts[$ref->post_id] ?? null;
                if (!$post?->discussion) {
                    $unavailable = true;
                    continue;
                }
                $item += ['discussionId' => (string) $post->discussion_id, 'number' => (int) $post->number,
                    'title' => $post->discussion->title];
            } elseif ($ref->scope === WikiRevisionMedia::PENDING) {
                $item['title'] = $titles[$ref->subject_id] ?? null;
            } elseif ($ref->scope === 'style-version') {
                $item['designId'] = (string) $versions[$ref->subject_id];
            }
            $items[] = $item;
        }

        return $this->response($items, meta: ['nextCursor' => $cursor, 'unavailable' => $unavailable]);
    }
}

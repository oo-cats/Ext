<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;
use Local\Ext\Common\Tokens;

final class LibraryApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly WikiTags $tags,
        private readonly Tokens $tokens, private readonly ProposalInbox $inbox) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        if (!isset($route['id'])) {
            Input::fields($body, []);
            return $this->library($actor, $query);
        }
        Input::fields($query, []);
        $fields = $method === 'PATCH' ? ['revisionId'] : [];
        Input::fields($body, $fields, $fields);
        $id = Input::id($route['id'], 'id');
        if ($method === 'GET') return $this->context($actor, $id);
        $read = $method === 'PATCH' ? Input::id($body['revisionId'], 'revisionId') : null;

        return $this->response($this->db->transaction(function () use ($actor, $id, $method, $read): array {
            $entry = WikiPost::collaborativeDiscussions($actor)->whereKey($id)->sharedLock()
                ->firstOrFail(['discussions.id', 'discussions.ext_wiki_head_commit_id']);
            if ($entry->ext_wiki_head_commit_id === null) {
                throw new ApiError('wiki_revision_unavailable', 404);
            }
            $head = (string) $entry->ext_wiki_head_commit_id;
            $key = ['user_id' => $actor->id, 'discussion_id' => $id];
            $table = $this->db->table('ext_wiki_follows');
            if ($method === 'PUT') {
                $table->insertOrIgnore($key + ['read_commit_id' => $head]);
            }
            $follow = $table->where($key);
            if ($method === 'DELETE' || $method === 'PATCH') {
                if ($method === 'PATCH') {
                    if ($read !== $head) {
                        throw new ApiError('revision_changed');
                    }
                    if (!(clone $follow)->lockForUpdate()->first(['user_id'])) {
                        throw new ApiError('follow_not_found', 404);
                    }
                    (clone $follow)->update(['read_commit_id' => $read]);
                } else {
                    (clone $follow)->delete();
                }
                $notice = $this->db->table(MemberNotices::TABLE)->where(['user_id' => $actor->id,
                    'kind' => LibraryNotice::KIND, 'notice_key' => $id])->lockForUpdate()->first();
                if ($notice) {
                    MemberNotices::withdraw($this->db, $notice);
                }
            }

            return self::follow($head, $follow->value('read_commit_id'));
        }, 3));
    }

    private function context(User $actor, string $id): JsonResponse
    {
        $entry = $this->withReaderState($actor)->whereKey($id)->firstOrFail([
            'discussions.ext_document_type', 'discussions.ext_wiki_head_commit_id', 'f.read_commit_id',
            'discussions.ext_wiki_collection_mode', 'discussions.ext_wiki_fields->extra->episodes as episodes',
            'c.status', 'c.favorite', 'c.tracking', 'c.episode',
        ]);
        $head = $entry->ext_wiki_head_commit_id;
        $mode = $entry->ext_wiki_collection_mode;
        return $this->response([
            'follow' => $head === null ? null : self::follow((string) $head, $entry->read_commit_id),
            'summary' => $this->inbox->counts($actor, $id),
            'collection' => $entry->ext_document_type === WikiDocument::TYPE && $mode !== null
                ? Collection::view($entry, $mode, (int) $entry->episodes) : null,
        ]);
    }

    private function withReaderState(User $actor): \Illuminate\Database\Eloquent\Builder
    {
        return WikiPost::collaborativeDiscussions($actor)
            ->leftJoin('ext_wiki_follows as f', static fn ($join) => $join
                ->on('f.discussion_id', '=', 'discussions.id')->where('f.user_id', '=', $actor->id))
            ->leftJoin('ext_wiki_collections as c', static fn ($join) => $join
                ->on('c.discussion_id', '=', 'discussions.id')->where('c.user_id', '=', $actor->id));
    }

    private static function follow(string $head, mixed $read): array
    {
        return ['following' => $read !== null, 'revisionId' => $head, 'readRevisionId' => $read === null ? null : (string) $read,
            'unread' => $read !== null && $head !== (string) $read];
    }

    private function library(User $actor, array $query): JsonResponse
    {
        Input::fields($query, ['filter', 'categoryTagId', 'score', 'days', 'q', 'limit', 'cursor']);
        $filter = Input::option($query['filter'] ?? 'all', 'filter', ['all', 'rated', 'following', 'unread', ...Collection::SHOWCASE_SCOPES]);
        $mine = fn (string $table) => $this->db->table('ext_wiki_'.$table)->where('user_id', $actor->id)->select('discussion_id');
        $ids = match ($filter) {
            'following', 'unread' => $mine('follows'),
            'rated' => $mine('votes'),
            'all' => $mine('collections')->union($mine('votes'))->union($mine('follows')),
            default => $mine('collections'),
        };
        $entries = $this->withReaderState($actor)->whereIn('discussions.id', $ids)
            ->whereNotNull('discussions.ext_wiki_head_commit_id')
            ->join('posts as front', 'front.id', '=', 'discussions.first_post_id')
            ->leftJoin('ext_wiki_votes as v', static fn ($join) => $join
                ->on('v.discussion_id', '=', 'discussions.id')->where('v.user_id', '=', $actor->id));
        if (isset($query['score'])) {
            $score = Input::integer((int) Input::id($query['score'], 'score'), 'score', 1, 10);
            $entries->where('v.score', $score);
        }
        if (isset($query['categoryTagId'])) {
            $this->tags->filter($entries, $actor, Input::id($query['categoryTagId'], 'categoryTagId'));
        }
        if (isset($query['q'])) {
            $entries->where('discussions.title', 'like', '%'.addcslashes(trim(Input::text($query['q'], 'q', 200)), '\\%_').'%');
        }
        if ($filter === 'favorite') {
            $entries->where('c.favorite', true);
        } elseif (in_array($filter, Collection::STATUSES, true)) {
            $entries->where('c.status', $filter)->whereColumn('c.tracking', 'discussions.ext_wiki_collection_mode');
        } elseif ($filter === 'unread') {
            $entries->whereColumn('f.read_commit_id', '!=', 'discussions.ext_wiki_head_commit_id');
        }
        $grammar = $this->db->getQueryGrammar();
        $updated = $grammar->wrap('front.edited_at');
        $created = $grammar->wrap('front.created_at');
        if (isset($query['days'])) {
            $days = (int) Input::option($query['days'], 'days', ['7', '30', '365']);
            $entries->whereRaw("COALESCE($updated, $created) >= ?", [gmdate('Y-m-d H:i:s', time() - $days * 86400)]);
        }
        $entries->select('discussions.id', 'discussions.title', 'discussions.ext_document_type', 'discussions.ext_wiki_head_commit_id',
            'discussions.ext_wiki_collection_mode', 'discussions.ext_wiki_fields->extra->episodes as episodes',
            'c.status', 'c.favorite', 'c.tracking', 'c.episode', 'v.score', 'f.read_commit_id')
            ->selectRaw("COALESCE($updated, $created) AS updated");
        [$rows, $next] = $this->tokens->page($this->db->query()->fromSub($entries->toBase(), 'library'), $query,
            'wiki-library:'.$actor->id, true, 'id', 'updated');
        $categories = $this->tags->forEntries($actor, $rows->pluck('id')->all());
        $items = $rows->map(static fn ($row) => [
            'id' => (string) $row->id, 'title' => $row->title, 'type' => $row->ext_document_type,
            'category' => $categories[$row->id] ?? null, 'updated' => Input::iso($row->updated),
            'collection' => Collection::view($row, $row->ext_wiki_collection_mode, (int) $row->episodes),
            'score' => $row->score === null ? null : (int) $row->score,
        ] + self::follow((string) $row->ext_wiki_head_commit_id, $row->read_commit_id))->all();

        return $this->response($items, meta: ['nextCursor' => $next]);
    }
}

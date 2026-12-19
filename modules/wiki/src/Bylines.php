<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Bylines
{
    public function __construct(private ConnectionInterface $db, private Paragraphs $paragraphs, private Registry $registry) {}

    public function verify(\Flarum\Discussion\Discussion $entry, array $paragraphs): void
    {
        $post = $entry->firstPost->setRelation('discussion', $entry);
        $this->paragraphs->verify($post, $paragraphs);
    }

    private static function users(array $rows, ?User $actor = null): array
    {
        $ids = [];
        foreach ($rows as $row) foreach ($row['authors'] as $id) $ids[$id] = true;
        $names = [];
        if ($actor && isset($ids[$actor->id])) {
            $names[$actor->id] = (string) $actor->display_name;
            unset($ids[$actor->id]);
        }
        if (!$ids) return $names;
        $query = User::query()->whereIntegerInRaw('users.id', array_keys($ids));
        if ($actor) $query->whereVisibleTo($actor);
        foreach ($query->get() as $user) $names[$user->id] = (string) $user->display_name;
        return $names;
    }

    private static function names(array $row, array $users): array
    {
        if ($row['anonymous']) return ['匿名'];
        $names = [];
        foreach ($row['authors'] as $id) {
            if (isset($users[$id])) $names[] = $users[$id];
        }
        return $names;
    }

    public function describe(array $rows, bool $public = false, ?User $viewer = null): array
    {
        $options = array_merge(...array_column($rows, 'choices'));
        $users = self::users([...$rows, ...$options], $viewer);
        foreach ($rows as &$row) {
            $row['names'] = self::names($row, $users);
            if ($public) {
                unset($row['authors'], $row['choices']);
            } elseif (isset($row['choices'])) {
                $row['choices'] = array_map(static fn ($option) => $option + ['names' => self::names($option, $users)], $row['choices']);
            }
        }
        return $rows;
    }

    /** A reviewer never acquires authorship by merging or rebasing. */
    public function invite(int $commit, User $author, array $rows, array $base, string $reason): void
    {
        $previous = array_column($base, null, 'id');
        if ($reason === '') {
            // A new ID must not silently discard an existing byline, even when the caller supplies complete ranges.
            $current = array_column($rows, null, 'id');
            $created = array_diff_key($current, $previous);
            $merged = [];
            foreach ($rows as $row) foreach ($row['origins'] as $origin) $merged[$origin] = true;
            foreach (array_diff_key($previous, $current) as $id => $lost) {
                if (($created || isset($merged[$id])) && ($lost['authors'] || $lost['anonymous'])) {
                    Input::bad('bylineReason', 'wiki_byline_reason_required');
                }
            }
        }
        $names = self::users($rows, $author);
        $invitations = [];
        foreach ($rows as $row) {
            $old = $previous[$row['id']] ?? null;
            if ($old && (array_diff($old['authors'], $row['authors']) || ($old['anonymous'] && !$row['anonymous'])) && $reason === '') {
                Input::bad('bylineReason', 'wiki_byline_reason_required');
            }
            foreach ($row['authors'] as $id) {
                $existing = $old && in_array($id, $old['authors'], true);
                if ($existing && $old['hash'] === $row['hash']) continue;
                if (!isset($names[$id])) Input::bad('authors', 'wiki_byline_user_unavailable');
                if ($id === (string) $author->id) continue;
                $invitations[] = ['candidate_id' => $commit, 'paragraph_id' => $row['id'], 'user_id' => $id];
            }
        }
        foreach (array_chunk($invitations, 500) as $batch) $this->db->table('ext_wiki_byline_invites')->insert($batch);
    }

    public function pending(int $commit, ?int $only = null): array
    {
        return $this->db->table('ext_wiki_byline_invites')->where('candidate_id', $commit)->whereNull('confirmed_at')
            ->when($only !== null, fn ($q) => $q->where('user_id', $only))->get(['paragraph_id','user_id'])
            ->map(static fn ($row) => ['paragraphId' => $row->paragraph_id, 'userId' => (string) $row->user_id])->all();
    }

    public function assertConfirmed(int $commit): void
    {
        $missing = $this->db->table('ext_wiki_byline_invites as i')->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.candidate_id', $commit)->where(fn ($q) => $q->whereNull('confirmed_at')->orWhereNull('u.id'))->exists();
        if ($missing) throw new ApiError('wiki_byline_confirmation_required', 409);
    }

    public function confirm(int $commit, User $actor, array $ids): bool
    {
        if (!$ids) Input::bad('paragraphIds');
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^p-[0-9a-f]{16}$/D', $id)) Input::bad('paragraphIds');
        }
        $query = $this->db->table('ext_wiki_byline_invites')->where(['candidate_id' => $commit, 'user_id' => $actor->id])
            ->whereIn('paragraph_id', $ids);
        if ((clone $query)->count() !== count($ids)) throw new ApiError('permission_denied', 403);
        return $query->whereNull('confirmed_at')->update(['confirmed_at' => gmdate('Y-m-d H:i:s')]) > 0;
    }

    /** Internal use only. Caller checks current visibility. Never serialize users to the public API. */
    public function forEntries(array $discussionIdToHead, ?array &$bibliographies = null): array
    {
        $heads = array_filter($discussionIdToHead);
        if (!$heads) return [];
        $commits = $this->db->table('ext_revision_commits as c')->join('ext_revision_blobs as b', 'b.digest', '=', 'c.digest')
            ->where(['c.kind' => WikiRevisions::KIND, 'c.published' => true])->whereIntegerInRaw('c.id', array_values($heads))
            ->get(['c.id', 'c.subject', 'b.content'])->keyBy('id');
        $keys = $this->db->table('discussions')->whereIntegerInRaw('id', array_keys($heads))->get(['id', 'ext_wiki_history_key', 'ext_document_version'])->keyBy('id');
        $groups = [];
        foreach ($heads as $discussion => $head) {
            $commit = $commits[$head] ?? null;
            if (!$commit || !$keys->has($discussion) || ($keys[$discussion]->ext_wiki_history_key ?? 'discussion:'.$discussion) !== $commit->subject) {
                throw new ApiError('wiki_revision_unavailable', 409);
            }
            $snapshot = $this->paragraphs->complete(Input::decode($commit->content), (int) $head);
            if ($bibliographies !== null && (!empty($snapshot['bibliography']) || !empty($snapshot['fieldCitations']))) {
                $type = empty($snapshot['fieldCitations']) ? null :
                    ($this->registry->find('types', WikiDocument::TYPE, (int) $keys[$discussion]->ext_document_version)['definition'] ?? null);
                $bibliographies[$discussion] = Bibliography::published($snapshot, $type);
            }
            $groups[$discussion] = $snapshot['paragraphs'];
        }
        $users = self::users(array_merge(...array_values($groups)));
        $result = [];
        foreach ($groups as $discussion => $rows) {
            $result[$discussion] = [];
            foreach ($rows as $row) {
                $result[$discussion][$row['id']] = [
                    'names' => self::names($row, $users), 'source' => $row['source'],
                    'users' => array_map('intval', array_values(array_filter($row['authors'], static fn ($id) => isset($users[$id])))),
                    'kind' => $row['kind'], 'hash' => $row['renderHash'],
                ];
            }
        }
        return $result;
    }

    public static function decorate(string $html, array $bylines): string
    {
        if (!$bylines) return $html;
        [$body, $nodes] = Paragraphs::html($html);
        if (count($nodes) !== count($bylines)) throw new ApiError('wiki_paragraph_layout_changed', 409);
        $i = 0;
        foreach ($bylines as $id => $row) {
            $node = $nodes[$i++];
            if (!preg_match('/^p-[0-9a-f]{16}$/D', $id) || $node->tagName !== $row['kind']
                || !hash_equals($row['hash'], Paragraphs::fingerprint($node))
                || ($node->hasAttribute('id') && $node->getAttribute('id') !== $id)) {
                throw new ApiError('wiki_paragraph_layout_changed', 409);
            }
            $node->setAttribute('id', $id);
        }
        $output = '';
        foreach ($body->childNodes as $node) $output .= $body->ownerDocument->saveHTML($node);
        return $output;
    }
}

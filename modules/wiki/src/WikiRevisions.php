<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Posts\Documents\Rules;

final readonly class WikiRevisions
{
    public const KIND = 'wiki';

    public function __construct(private RevisionHistory $history, private SearchTerms $terms, private WikiRevisionIndex $index) {}

    public static function subject(Discussion $entry): string
    {
        return $entry->ext_wiki_history_key ?? 'discussion:'.$entry->id;
    }

    public static function tagIds(Discussion $entry): array
    {
        return Rules::tagIds($entry->getConnection()->table('discussion_tag')->where('discussion_id', $entry->id)
            ->pluck('tag_id')->map('strval')->all());
    }

    /** A restore supplies the text, never the identity of its destination. */
    public static function withType(array $snapshot, string $type, int $version): array
    {
        return ['documentType' => $type, 'documentVersion' => $version] + $snapshot;
    }

    public static function snapshot(Discussion $entry): array
    {
        return self::withType(['title' => $entry->title, 'content' => $entry->firstPost->content,
            'tagIds' => self::tagIds($entry)], $entry->ext_document_type, (int) $entry->ext_document_version);
    }

    public function commit(string $subject, ?int $parent, array $snapshot, ?int $author): int
    {
        $id = $this->history->commit(self::KIND, $subject, $parent, $snapshot, $author);
        $this->index->record($id, $snapshot);
        return $id;
    }

    /** Initial archive of an existing entry. Caller already holds the discussion row lock. */
    public function baseline(Discussion $entry, bool $index = true): int
    {
        $key = self::subject($entry);
        $head = $this->history->head(self::KIND, $key);
        if ($head !== null) {
            return $head;
        }
        $snapshot = self::snapshot($entry);
        $id = $this->history->commit(self::KIND, $key, null, $snapshot, $entry->firstPost->edited_user_id ?? $entry->user_id);
        if ($index) $this->index->record($id, $snapshot);
        $this->history->advance(self::KIND, $key, null, $id);
        $entry->ext_wiki_head_commit_id = $id;
        $entry->saveQuietly();

        return $id;
    }

    public function project(Discussion $entry, string $key, int $id): void
    {
        if ($entry->ext_wiki_head_commit_id !== null) {
            LibraryUpdates::enqueue($entry, $id);
        }
        $entry->ext_wiki_history_key = $key;
        $entry->ext_wiki_head_commit_id = $id;
        $entry->ext_wiki_revision = (int) $entry->ext_wiki_revision + 1;
        if (!WikiPost::isDiscussion($entry)) {
            $entry->saveQuietly();
            return;
        }
        $entry->ext_wiki_collection_mode = Collection::modeIn($entry->firstPost->parsed_content);
        $entry->saveQuietly();
        $fields = json_decode($entry->ext_wiki_fields ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $this->terms->replace((int) $entry->id, $entry->title, $fields['aliases'] ?? []);
    }

    public static function canRead(User $actor, array $snapshot): bool
    {
        $tags = $snapshot['tagIds'];
        return $tags === [] || Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $tags)->count() === count($tags);
    }

    public function published(Discussion $entry, User $actor, int $id): array
    {
        $revision = $this->history->get(self::KIND, self::subject($entry), $id);
        if (!$revision['published'] || !self::canRead($actor, $revision['snapshot'])) {
            throw new ApiError('wiki_revision_unavailable', 404);
        }
        return $revision;
    }
}

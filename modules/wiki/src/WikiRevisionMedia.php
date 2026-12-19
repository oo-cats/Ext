<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Formatter\Formatter;
use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\ReferenceAccess;
use Local\Ext\Attachments\References;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Posts\Documents\TemplateMedia;

/** Retained media inherit the permissions of the proposal or published revision using them. */
final readonly class WikiRevisionMedia implements ReferenceAccess
{
    public const PENDING = 'wiki.proposal';
    public const PUBLISHED = 'wiki.revision';

    public function __construct(private References $refs, private Formatter $formatter, private RevisionHistory $history) {}

    public function reusable(?Discussion $entry, ?string $proposal, ?int $revision, array $template): array
    {
        $groups = [$template];
        if ($entry !== null) {
            $groups[] = $this->refs->forSubjects('post', [(string) $entry->first_post_id]);
            $groups[] = $this->refs->forSubjects(WikiImages::SCOPE, [(string) $entry->first_post_id]);
        }
        if ($proposal !== null) {
            $groups[] = $this->pending($proposal);
        }
        if ($revision !== null) {
            $groups[] = $this->refs->forSubjects(self::PUBLISHED, [(string) $revision]);
        }
        $allowed = [];
        foreach (Kind::cases() as $kind) {
            $allowed[$kind->value] = array_unique(array_merge(...array_map(static fn ($g) => $g[$kind->value] ?? [], $groups)));
        }
        return $allowed;
    }

    public function hold(string $proposal, User $actor, ?Discussion $entry, array $snapshot, array $shared): void
    {
        $source = $snapshot['content'];
        $article = ArticleDocument::matches($snapshot);
        $body = $article ? $source : preg_replace(Metadata::BLOCK, '', $source, 1);
        $xml = $this->formatter->parse($body, $entry?->firstPost, $actor);
        $media = TemplateMedia::read($xml, $article ? null : Metadata::image(Metadata::read($source) ?? []));
        foreach (Kind::cases() as $kind) {
            $this->refs->replace(self::PENDING, $proposal, $kind, array_unique($media[$kind->value]), (int) $actor->id,
                ignoreUnowned: true, sourcePostId: $entry === null ? null : (int) $entry->first_post_id, shared: $shared[$kind->value] ?? []);
        }
    }

    public function pending(string $proposal): array
    {
        return $this->refs->forSubjects(self::PENDING, [$proposal]);
    }

    public function release(string $proposal): void
    {
        foreach (Kind::cases() as $kind) {
            $this->refs->replace(self::PENDING, $proposal, $kind, [], null);
        }
    }

    public static function archive(References $refs, Discussion $entry, int $revision): void
    {
        $subject = (string) $entry->first_post_id;
        $post = $refs->forSubjects('post', [$subject], true);
        $cover = $refs->forSubjects(WikiImages::SCOPE, [$subject], true);
        foreach (Kind::cases() as $kind) {
            $ids = array_values(array_unique([...($post[$kind->value] ?? []), ...($cover[$kind->value] ?? [])]));
            $refs->replace(self::PUBLISHED, (string) $revision, $kind, $ids, null, sourcePostId: (int) $subject);
        }
    }

    public function capture(Discussion $entry, int $revision): void
    {
        self::archive($this->refs, $entry, $revision);
    }

    public function allows(User $actor, Builder $references): bool
    {
        $visible = WikiPost::collaborativeDiscussions($actor)->select('discussions.first_post_id');
        $rows = $references->whereIn('post_id', $visible)->join('discussions as wiki_owner', 'wiki_owner.first_post_id', '=', 'ext_attachment_refs.post_id')
            ->select('ext_attachment_refs.subject_id', 'wiki_owner.id', 'wiki_owner.ext_wiki_history_key')
            ->orderBy('ext_attachment_refs.subject_id');
        $allowed = false;
        $rows->chunk(40, function ($batch) use ($actor, &$allowed): bool {
            foreach ($batch->groupBy(static fn ($r) => $r->ext_wiki_history_key ?? 'discussion:'.$r->id) as $key => $rows) {
                $commits = $this->history->getMany(WikiRevisions::KIND, $key, $rows->pluck('subject_id')->map(static fn ($id) => (int) $id)->all());
                foreach ($commits as $commit) {
                    if ($commit['published'] && WikiRevisions::canRead($actor, $commit['snapshot'])) {
                        $allowed = true;
                        return false;
                    }
                }
            }
            return true;
        });
        return $allowed;
    }
}

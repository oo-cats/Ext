<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Discussion\Discussion;
use Flarum\Formatter\Formatter;
use Flarum\Post\CommentPost;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Bounties\BountyDocument;
use Local\Ext\Bounties\TemplateLimits;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Templates
{
    public function __construct(private ConnectionInterface $db, private Rules $rules, private Types $types,
        private Formatter $formatter, private TemplateMedia $media, private TemplateHistory $history,
        private \Local\Ext\Common\EditorHistory $versions) {}

    public function effective(User $actor, array $tagIds): array
    {
        if ($tagIds === []) {
            $actor->assertCan('startDiscussion');

            return ['selection' => 'discussion', 'source' => $this->db->table('ext_post_templates')->where('tag_ids', '')->value('source') ?? ''];
        }
        if (!$this->rules->tagsEnabled()) {
            Input::bad('tagIds', 'document_tags_unavailable');
        }
        $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('id', $tagIds)->get();
        if ($tags->count() !== count($tagIds)) {
            throw new ApiError('permission_denied', 403);
        }
        foreach ($tags as $tag) {
            $actor->assertCan('startDiscussion', $tag);
        }

        $rules = $this->rules->snapshot()['rules'];
        $selection = self::selection($this->rules->resolve($tagIds, $rules));
        $matches = $this->matchingSource($tagIds, $rules, $selection);

        $source = $matches[0]->source ?? '';
        $result = compact('selection', 'source');
        if (str_starts_with($selection, 'wiki@') || str_starts_with($selection, 'article@')) {
            $result['templateDigest'] = $source === '' ? null
                : hash('sha256', $selection."\0".str_replace(["\r\n", "\r"], "\n", $source));
        }

        return $result;
    }

    public function mediaFor(array $tagIds, string $selection, bool $lock = false): array
    {
        if ($tagIds !== [] && !$this->rules->tagsEnabled()) {
            return [];
        }
        $rules = $this->rules->snapshot()['rules'];
        $matches = $this->matchingSource($tagIds, $rules, $selection, $lock);

        return $this->media->forRevisions(array_column($matches, 'revision'), $lock);
    }

    /** Keep empty groups: an explicitly uncapped, more specific template shadows its parent. */
    public function matchingLimits(array $tagIds, array $rules, array $type): iterable
    {
        foreach ($this->matching($tagIds, $rules, self::selection($type), ['bounty_limits']) as $row) {
            yield Input::decode($row->bounty_limits);
        }
    }

    private function matchingSource(array $tagIds, array $rules, string $selection, bool $lock = false): array
    {
        $matches = $this->matching($tagIds, $rules, $selection, ['source', 'revision'], $lock, sourceOnly: true);

        return count(array_unique(array_column($matches, 'source'), SORT_STRING)) === 1 ? $matches : [];
    }

    private function matching(array $tagIds, array $rules, string $selection, array $columns, bool $lock = false,
        bool $sourceOnly = false): array
    {
        $selected = array_fill_keys($tagIds, true);
        $query = $this->db->table('ext_post_templates');
        if ($sourceOnly && str_starts_with($selection, BountyDocument::TYPE.'@')) {
            // A policy-only template still allows a broader template to provide the starting text and media.
            $query->where(static fn ($query) => $query->where('source', '<>', '')
                ->orWhereRaw('COALESCE(JSON_LENGTH(bounty_limits), 0) = 0'));
        }
        $candidates = [];
        foreach ($query->pluck('tag_ids') as $key) {
            if ($key === '') continue;
            $ids = explode(',', $key);
            if (!self::contains($selected, $ids)) {
                continue;
            }
            [$type, $issue] = $this->resolve($ids, $rules);
            if ($issue === null && self::selection($type) === $selection) {
                $candidates[] = ['tagIds' => $ids, 'enabled' => true, 'typeKey' => $selection, 'key' => $key];
            }
        }
        $keys = array_column(Rules::matchingRules($candidates, $tagIds), 'key');
        if ($keys === [] && $selection === 'discussion') $keys = [''];
        if ($keys === []) {
            return [];
        }
        return $query->whereIn('tag_ids', $keys)->orderBy('tag_ids')
            ->when($lock, static fn ($query) => $query->sharedLock())->get($columns)->all();
    }

    public function configured(): array
    {
        $rows = $this->db->table('ext_post_templates')->orderBy('tag_ids')
            ->selectRaw('tag_ids, COALESCE(JSON_LENGTH(bounty_limits), 0) > 0 AS has_bounty_limits')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $groups = [];
        $allTags = [];
        foreach ($rows as $row) {
            $ids = $row->tag_ids === '' ? [] : explode(',', $row->tag_ids);
            $groups[] = [$ids, (bool) $row->has_bounty_limits];
            $allTags += array_fill_keys($ids, true);
        }
        $known = $this->knownTags(array_keys($allTags));
        $rules = $this->rules->snapshot()['rules'];
        $items = [];
        foreach ($groups as [$ids, $hasBountyLimits]) {
            [$type, $issue] = self::contains($known, $ids) ? $this->resolve($ids, $rules, managing: true) : [null, 'unknown_document_tag'];
            $items[] = self::describe($ids, $type, $issue)
                + (($type['typeKey'] ?? null) === BountyDocument::TYPE ? ['hasBountyLimits' => $hasBountyLimits] : []);
        }

        return $items;
    }

    public function read(array $tagIds): array
    {
        $row = $this->db->table('ext_post_templates')->where('tag_ids', implode(',', $tagIds))
            ->first(['source', 'revision', 'bounty_limits']);
        [$type, $issue] = self::contains($this->knownTags($tagIds), $tagIds)
            ? $this->resolve($tagIds, $this->rules->snapshot()['rules'], managing: true) : [null, 'unknown_document_tag'];
        if ($row === null && $issue !== null) {
            Input::bad('tagIds', $issue);
        }

        return self::describe($tagIds, $type, $issue) + [
            'source' => $row?->source, 'revision' => $row?->revision, 'historyHead' => $this->history->head($tagIds), 'example' => $type['defaultTemplate'] ?? null,
        ] + self::describeBountyLimits($type, $row?->bounty_limits);
    }

    public function save(User $actor, array $tagIds, ?string $expectedSelection, ?string $expectedRevision, ?string $source,
        ?array $bountyLimits = null, ?int $fromRevision = null, ?int $expectedHead = null): array
    {
        $items = [];
        if ($source !== null) {
            $type = $this->requireSelection($tagIds, $expectedSelection);
            [$xml, $cover] = $this->parse($actor, $type, $source);
            $items = TemplateMedia::read($xml, $cover);
        }

        return $this->db->transaction(function () use ($actor, $tagIds, $expectedSelection, $expectedRevision, $source, $items, $bountyLimits, $fromRevision, $expectedHead): array {
            $rules = $this->rules->snapshot(true)['rules'];
            $key = implode(',', $tagIds);
            $query = $this->db->table('ext_post_templates')->where('tag_ids', $key);
            $row = (clone $query)->lockForUpdate()->first(['source', 'revision', 'bounty_limits']);
            $head = $this->history->head($tagIds);
            if ($fromRevision !== null && ($expectedHead === null || $expectedHead !== $head)) {
                throw new ApiError('post_template_changed');
            }
            $shared = $fromRevision === null ? [] : $this->versions->read($actor, TemplateHistory::KIND,
                TemplateHistory::subject($tagIds), $fromRevision)['snapshot']['media'];
            if ($expectedRevision !== $row?->revision) {
                throw new ApiError('post_template_changed', meta: ['currentRevision' => $row?->revision]);
            }
            if ($row !== null && $head === null) {
                $this->history->record($tagIds, $row->source, $row->bounty_limits, $row->revision, null);
            }
            if ($source === null) {
                if ($bountyLimits !== null) {
                    Input::bad('bountyLimits');
                }
                if ($row !== null) $this->history->record($tagIds, null, null, null, (int) $actor->id);
                $query->delete();
                $this->media->replace($actor, $row?->revision, null, []);

                return ['tagIds' => $tagIds, 'source' => null, 'revision' => null];
            }

            $type = $this->requireSelection($tagIds, $expectedSelection, $rules);
            $limits = $row?->bounty_limits;
            if ($bountyLimits !== null) {
                if (($type['typeKey'] ?? null) !== BountyDocument::TYPE) {
                    Input::bad('bountyLimits', 'bounty_limits_unavailable');
                }
                $limits = Input::json(TemplateLimits::normalize($this->db, $bountyLimits));
            }
            $revision = bin2hex(random_bytes(16));
            $values = ['source' => $source, 'revision' => $revision];
            $stored = $values + ['bounty_limits' => $limits];
            if ($row === null) {
                $this->db->table('ext_post_templates')->insert(['tag_ids' => $key] + $stored);
            } else {
                $query->update($stored);
            }
            $this->media->replace($actor, $row?->revision, $revision, $items, $shared);
            $this->history->record($tagIds, $source, $limits, $revision, (int) $actor->id);

            return self::describe($tagIds, $type, null) + $values + self::describeBountyLimits($type, $limits);
        });
    }

    public function preview(User $actor, array $tagIds, string $expectedSelection, string $source): string
    {
        $type = $this->requireSelection($tagIds, $expectedSelection);
        [$xml] = $this->parse($actor, $type, $source);
        $discussion = new Discussion();
        $discussion->ext_document_type = $type['typeKey'] ?? null;
        $discussion->ext_document_version = $type['typeVersion'] ?? null;
        $post = new CommentPost();
        $post->number = 1;
        $post->setRelation('discussion', $discussion);

        return $this->formatter->render($xml, $post);
    }

    private function requireSelection(array $tagIds, ?string $expected, ?array $rules = null): ?array
    {
        if (!self::contains($this->knownTags($tagIds), $tagIds)) {
            Input::bad('tagIds', 'unknown_document_tag');
        }
        // Administrators can maintain the original template while creation is paused.
        $type = $this->rules->resolve($tagIds, $rules, retainedTagIds: $tagIds);
        $selection = self::selection($type);
        if ($selection !== $expected) {
            throw new ApiError('post_template_type_changed', meta: ['selection' => $selection]);
        }

        return $type;
    }

    /** @return array{?array, ?string} */
    private function resolve(array $tagIds, array $rules, bool $managing = false): array
    {
        try {
            return [$this->rules->resolve($tagIds, $rules, $managing ? $tagIds : []), null];
        } catch (ApiError $error) {
            return [null, $error->reason];
        }
    }

    private function knownTags(array $ids): array
    {
        if ($ids === [] || !$this->rules->tagsEnabled()) {
            return [];
        }

        return array_fill_keys(Tag::query()->whereIntegerInRaw('id', $ids)->pluck('id')->all(), true);
    }

    private static function contains(array $set, array $ids): bool
    {
        foreach ($ids as $id) {
            if (!isset($set[$id])) {
                return false;
            }
        }

        return true;
    }

    private static function selection(?array $type): string
    {
        return Types::token($type['typeKey'] ?? null, $type['typeVersion'] ?? null);
    }

    private static function describe(array $ids, ?array $type, ?string $issue): array
    {
        $selection = $issue === null ? self::selection($type) : null;

        return ['tagIds' => $ids, 'selection' => $selection, 'issue' => $issue];
    }

    private static function describeBountyLimits(?array $type, ?string $limits): array
    {
        if (($type['typeKey'] ?? null) !== BountyDocument::TYPE) {
            return [];
        }
        $caps = Input::decode($limits);

        return ['bountyLimits' => $caps, 'hasBountyLimits' => $caps !== []];
    }

    private function parse(User $actor, ?array $type, string $source): array
    {
        $provider = $type === null ? null : $this->types->provider($type);
        [$body, $cover] = $provider instanceof TemplateDocument ? $provider->templateContent($source, $type) : [$source, null];
        $xml = $this->formatter->parse($body, null, $actor);
        if ($provider instanceof TemplateDocument) {
            $provider->validateTemplateMarkup($xml, $type);
        }

        return [$xml, $cover];
    }
}

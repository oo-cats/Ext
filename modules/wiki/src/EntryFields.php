<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Local\Ext\Lua\Workflow;
use Local\Ext\Tasks\Rechecks;
use Local\Ext\Common\Input;

final readonly class EntryFields
{
    public function __construct(private ConnectionInterface $db, private Workflow $lua, private Rechecks $rechecks,
        private WikiImages $images, private SearchTerms $terms) {}

    public function read(Discussion $entry, ?User $editor = null, ?array $publicType = null): array
    {
        $fields = $entry->ext_wiki_fields === null ? [] : json_decode($entry->ext_wiki_fields, true, 16, JSON_THROW_ON_ERROR);
        $fields = ['summary' => '', 'aliases' => [], 'tags' => [], ...$fields];
        $image = $fields['image'] ?? null;
        unset($fields['image']);
        if ($editor !== null) {
            $fields['image'] = $image === null ? null : 'attachment:'.$image;
            $fields['related'] = $this->db->table('ext_wiki_links')->where('source_post_id', $entry->first_post_id)
                ->where('kind', 'manual')->whereIn('target_id', WikiPost::browsableDiscussions($editor)->select('id'))
                ->orderBy('target_id')->pluck('target_id')->map(static fn ($id) => (int) $id)->all();
        } elseif ($publicType !== null) {
            $fields['extra'] = array_intersect_key($fields['extra'] ?? [], array_flip($publicType['publicFields']));
        } else {
            unset($fields['extra']);
        }

        return $fields;
    }

    public function save(Discussion $entry, User $actor, array $input, ?array $event = null, ?string $binding = null,
        array $templateImages = []): array
    {
        $summary = self::summary($input);
        $aliases = self::strings($input, 'aliases');
        $tagItems = KeywordTags::read($input);
        $related = $input['related'] ?? [];
        if (!is_array($related) || !array_is_list($related) || count($related) > 100) {
            throw new ValidationException(['related' => '最多可选 100 个关联条目。']);
        }
        foreach ($related as $id) {
            if (!is_int($id) || $id < 1 || $id > 4294967295 || $id === (int) $entry->id) {
                throw new ValidationException(['related' => '关联条目标识无效。']);
            }
        }
        $related = array_values(array_unique($related));

        $image = Metadata::image($input);
        $extra = array_key_exists('extra', $input) ? Input::object($input['extra'], 'fields/extra') : null;
        return $this->db->transaction(function () use ($entry, $actor, $summary, $aliases, $tagItems, $related, $extra, $image, $event, $binding, $templateImages): array {
            $record = $this->db->table('discussions')->where('id', $entry->id);
            $locked = (clone $record)->lockForUpdate()->first(['ext_wiki_fields']);
            if ($locked === null) {
                throw (new ModelNotFoundException())->setModel(Discussion::class);
            }
            $links = $this->db->table('ext_wiki_links')->where('source_post_id', $entry->first_post_id)->where('kind', 'manual');
            $stored = array_map('intval', (clone $links)->pluck('target_id')->all());
            $added = array_diff($related, $stored);
            if ($added !== [] && WikiPost::browsableDiscussions($actor)->whereIntegerInRaw('id', $added)->count() !== count($added)) {
                throw new ValidationException(['related' => '有无法访问的关联条目。']);
            }
            $removed = array_diff($stored, $related);
            $fields = ['summary' => trim($summary), 'aliases' => $aliases, 'tags' => array_column($tagItems, 'label')];
            $previous = $locked->ext_wiki_fields === null ? [] : json_decode($locked->ext_wiki_fields, true, 16, JSON_THROW_ON_ERROR);
            $scope = 'wiki:'.$entry->id;
            $decision = $this->lua->decide('wiki.fields.before_save', $actor, (string) $actor->id, $scope, [
                'discussion_id' => (string) $entry->id,
                'summary_length' => mb_strlen($fields['summary']),
                'alias_count' => count($aliases),
                'tag_count' => count($tagItems),
                'related_count' => count($related),
                'fields' => $fields,
            ]);
            $verdict = $decision['verdict']['state'] ?? null;
            if ($decision !== null && $verdict !== 'met') {
                throw new ValidationException(['fields' => $verdict === 'unmet' ? '该修改未通过 Wiki 保存规则。' : '暂时无法确认 Wiki 保存规则，请稍后重试。']);
            }
            if (isset($decision['verdict']['patch'])) {
                $fields = array_replace($fields, $decision['verdict']['patch']);
                $tagItems = KeywordTags::read($fields);
                $fields = ['summary' => trim($fields['summary']), 'aliases' => self::strings($fields, 'aliases'),
                    'tags' => array_column($tagItems, 'label')];
            }
            $this->images->replace($entry, $actor, $image, $templateImages);
            if ($image !== null) {
                $fields['image'] = $image;
            }
            $fields['extra'] = $extra ?? ($previous['extra'] ?? []);
            $fieldsChanged = $fields !== ['summary' => $previous['summary'] ?? '', 'aliases' => $previous['aliases'] ?? [],
                'tags' => $previous['tags'] ?? [], ...(!empty($previous['image']) ? ['image' => $previous['image']] : []),
                'extra' => $previous['extra'] ?? []];

            $removedCount = $removed === [] ? 0 : (clone $links)->whereIntegerInRaw('target_id', $removed)
                ->whereIn('target_id', WikiPost::browsableDiscussions($actor)->select('id'))->delete();
            if ($added !== []) {
                $this->db->table('ext_wiki_links')->insert(array_map(static fn (int $id) => [
                    'source_post_id' => $entry->first_post_id, 'target_id' => $id, 'kind' => 'manual',
                ], array_values($added)));
            }
            $encoded = json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $record->update(['ext_wiki_fields' => $encoded]);
            $entry->ext_wiki_fields = $encoded;
            if ($fields['tags'] !== ($previous['tags'] ?? [])) {
                $this->terms->replaceTags((int) $entry->id, $tagItems);
            }

            if ($fieldsChanged || $removedCount > 0 || $added !== []) {
                $occurred = Carbon::now('UTC')->format('Y-m-d H:i:s');
                $version = $this->db->table('ext_lua_wiki_contributions')->insertGetId([
                    'discussion_id' => $entry->id,
                    'user_id' => $actor->id,
                    'occurred_at' => $occurred,
                ]);
                $this->rechecks->notify('wiki', (string) $entry->id, (string) $actor->id, Input::iso($occurred));
                $this->lua->emit('wiki.fields.updated', $actor, (string) $actor->id, $scope, [
                    'discussion_id' => (string) $entry->id,
                    'contribution_id' => (string) $version,
                    'fields_changed' => $fieldsChanged,
                    'related_added' => count($added),
                    'related_removed' => $removedCount,
                ], $event, $binding);
            }

            $keptRestricted = count($removed) !== $removedCount;
            $ids = $keptRestricted ? $links->orderBy('target_id')->pluck('target_id')->all() : $related;

            return [
                'fields' => array_replace($fields, ['image' => $image === null ? null : 'attachment:'.$image]) + ['relatedIds' => array_map('strval', $ids)],
                'rewrite' => isset($decision['verdict']['patch']) || $keptRestricted,
            ];
        });
    }

    public function snapshot(Discussion $entry, User $actor): array
    {
        $actor->assertCan('edit', $entry->firstPost);
        $fields = $this->read($entry, $actor);
        $fields['related'] = array_map('strval', $fields['related']);

        return ['fields' => $fields, 'revision' => hash('sha256', json_encode([(int) $entry->ext_wiki_revision, $fields], JSON_THROW_ON_ERROR))];
    }

    public static function summary(array $input): string
    {
        $summary = $input['summary'] ?? '';
        if (!is_string($summary) || mb_strlen($summary) > 12000) {
            throw new ValidationException(['summary' => '简介最多 12000 字。']);
        }

        return $summary;
    }

    public static function strings(array $input, string $key): array
    {
        $items = $input[$key] ?? [];
        if (!is_array($items) || !array_is_list($items) || count($items) > 32) {
            throw new ValidationException([$key => '最多可填写 32 项。']);
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_string($item) || mb_strlen($item) > 80 || str_contains($item, "\n") || str_contains($item, "\r")) {
                throw new ValidationException([$key => '每项需要一行且最多 80 字。']);
            }
            if (trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return array_values(array_unique($result));
    }
}

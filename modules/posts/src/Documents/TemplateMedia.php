<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Foundation\ValidationException;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\ReferenceAccess;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Input;
use s9e\TextFormatter\Utils;

final readonly class TemplateMedia implements ReferenceAccess
{
    public const SCOPE = 'post-template';

    public function __construct(private ConnectionInterface $db, private References $references, private Rules $rules) {}

    public static function read(string $xml, ?string $cover): array
    {
        return [
            Kind::Image->value => [...Utils::getAttributeValues($xml, 'IMG', 'extattachment'), ...($cover === null ? [] : [$cover])],
            Kind::Document->value => Utils::getAttributeValues($xml, 'URL', 'extattachment'),
            Kind::Audio->value => Utils::getAttributeValues($xml, 'EXTMUSIC', 'target'),
        ];
    }

    public function replace(User $editor, ?string $previous, ?string $revision, array $items, array $shared = []): void
    {
        if ($previous === null && array_filter($items) === []) {
            return;
        }

        $retained = $previous === null ? [] : $this->references->forSubjects(self::SCOPE, [$previous]);
        foreach (Kind::cases() as $kind) {
            $ids = array_values(array_unique($items[$kind->value] ?? []));
            if (count($ids) > 100) {
                Input::bad('source', 'template_media_limit');
            }
            try {
                if ($revision !== null && $ids !== []) {
                    $this->references->replace(self::SCOPE, $revision, $kind, $ids, (int) $editor->id,
                        shared: array_merge($retained[$kind->value] ?? [], $shared[$kind->value] ?? []));
                }
                if ($previous !== null && isset($retained[$kind->value])) {
                    $this->references->replace(self::SCOPE, $previous, $kind, [], null);
                }
            } catch (ValidationException) {
                Input::bad('source', 'template_media_unavailable');
            }
        }
    }

    public function forRevisions(array $revisions, bool $lock): array
    {
        return $this->references->forSubjects(self::SCOPE, $revisions, $lock);
    }

    public function allows(User $actor, Builder $references): bool
    {
        if ($actor->isGuest() || !$actor->can('viewForum')) {
            return false;
        }
        $revisions = $references->pluck('subject_id')->all();
        if ($revisions === []) {
            return false;
        }
        $groups = $this->db->table('ext_post_templates')->whereIn('revision', $revisions)->pluck('tag_ids')->all();
        if ($groups === []) {
            return false;
        }
        if ($actor->hasPermission('local-ext.posts.types.manage')) {
            return true;
        }
        if (in_array('', $groups, true) && $actor->can('startDiscussion')) return true;
        if (!$this->rules->tagsEnabled()) return false;
        $groups = array_map(static fn ($group) => explode(',', $group), $groups);
        $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('id', array_unique(array_merge(...$groups)))
            ->get()->keyBy('id');
        foreach ($groups as $group) {
            foreach ($group as $id) {
                if (!isset($tags[$id]) || !$actor->can('startDiscussion', $tags[$id])) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}

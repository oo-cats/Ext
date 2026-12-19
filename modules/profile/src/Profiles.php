<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\Event\Deleted;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Attachments;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RestorableDraft;
use Local\Ext\Style\Styles;

final readonly class Profiles implements RestorableDraft
{
    public function __construct(private ConnectionInterface $db, private References $references,
        private Showcases $showcases, private Styles $styles, private ShowcaseTemplates $templates,
        private ShowcaseContent $content, private ShowcaseStorage $storage, private Attachments $files, private ProfileHistory $history) {}

    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array
    {
        if ((string) $actor->id !== $subject) {
            throw new ApiError('revision_owner_required', 403);
        }
        if ($lock) {
            $this->lockAccount((int) $subject);
        }
        $profile = $this->row((int) $subject);
        $row = ($lock ? $profile->lockForUpdate() : $profile)->first(['revision'])
            ?? throw new ApiError('revision_not_found', 404);
        $storage = $this->db->table('ext_showcase_storage')->where('user_id', $subject)
            ->orderBy('card_id')->orderBy('template_key')->orderBy('template_version');
        $versions = ($lock ? $storage->lockForUpdate() : $storage)->get(['card_id', 'template_key', 'template_version', 'revision']);
        return ['draftRevision' => (int) $row->revision, 'storageToken' => hash('sha256', Input::json($versions->all()))];
    }

    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int
    {
        $id = (int) $subject;
        $document = $snapshot['document'];
        $savedStorage = [];
        foreach ($document['cards'] as &$card) {
            $savedStorage[$card['id']] = $card['storage'] ?? [];
            unset($card['storage']);
        }
        unset($card);
        $document = ProfileDocument::normalize($document);
        $saved = $this->save($id, $expected['draftRevision'], $document);
        $cards = $saved['profile']['cards'];
        $targets = $this->storageTargets($cards, $id);
        $states = $this->storage->drafts($id, $cards, $targets);
        foreach ($cards as $index => $card) {
            $desired = $savedStorage[$card['id']];
            $definition = $targets[$index] ?? [];
            if (ShowcaseStorage::published($desired, $definition) !== $desired) {
                throw new ApiError('showcase_storage_unavailable', 409);
            }
            if ($definition !== []) {
                $state = $states[$card['id']];
                $public = ShowcaseStorage::published($state['values'], $definition);
                $this->storage->write($id, $card, $definition, $state['revision'], $desired, array_keys(array_diff_key($public, $desired)));
            }
        }
        return $saved['revision'];
    }

    public function read(User $viewer, int $id, ?string $tabId = null): ?array
    {
        $publication = $this->publication($viewer, $id);
        $profile = ProfileDocument::visible($publication, (int) $viewer->id === $id);
        $page = $profile === null ? null : ProfileDocument::page($profile, $tabId);
        if ($tabId !== null && $page === null) {
            throw new ApiError('profile_tab_unavailable', 404);
        }

        if ($page !== null && !$viewer->isGuest() && (int) $viewer->id !== $id && isset($publication['published'])) {
            $page['reportVersion'] = ProfileModeration::version('profile', $publication);
            if ($tabId !== null) {
                $page['tab']['reportVersion'] = ProfileModeration::version('tab', $page['tab']);
            }
            foreach ($page['cards'] as $index => $card) {
                $page['cards'][$index]['reportVersion'] = ProfileModeration::version('card', $card);
            }
        }
        unset($page['published']);
        return $this->project($page, $viewer, $id);
    }

    /** Styles selected on published cards across all tabs the viewer can see. */
    public function visibleStyleIds(User $viewer, int $id): array
    {
        $profile = ProfileDocument::visible($this->publication($viewer, $id), (int) $viewer->id === $id);

        return array_values(array_unique(array_filter(array_column($profile['cards'] ?? [], 'styleVersionId'))));
    }

    public function appearance(User $viewer, int $id): ?array
    {
        $profile = $this->publication($viewer, $id);
        $owner = (int) $viewer->id === $id;
        if ($profile['visibility'] !== 'public' && !$owner) {
            return null;
        }

        $appearance = array_intersect_key(ProfileDocument::renderedFrame($profile), array_flip(['frame', 'palette', 'customPalette', 'appearance']));
        $appearance['navigation'] = ProfileDocument::navigation($profile, $owner);
        $tabs = ProfileDocument::tabSummaries($profile, $owner);

        return $tabs === [] ? $appearance : $appearance + ['tabs' => $tabs];
    }

    public function assertTabVisible(User $viewer, int $id, string $tabId): void
    {
        $appearance = $this->appearance($viewer, $id);
        if (!in_array($tabId, array_column($appearance['tabs'] ?? [], 'id'), true)) {
            throw new ApiError('profile_tab_unavailable', 404);
        }
    }

    public function validateBackground(User $owner, array $profile): void
    {
        $id = $profile['appearance']['background']['imageId'] ?? null;
        if ($id !== null && !$this->files->owned((int) $owner->id, Kind::Image)->where('id', $id)
            ->whereNull('trashed_at')->whereNull('restricted_at')->where('mime', 'image/jpeg')
            ->where('bytes', '<=', ProfileDocument::BACKGROUND_MAX_BYTES)->exists()) {
            Input::bad('appearance/background/imageId', 'profile_background_unavailable');
        }
    }

    private function publication(User $viewer, int $id): array
    {
        User::query()->whereVisibleTo($viewer)->findOrFail($id);
        $row = $this->row($id)->first(['publication', 'moderation']);
        $publication = ProfileModeration::publication($row);

        return $row?->publication === null ? $publication : $publication + ['published' => true];
    }

    public function draft(int $id): array
    {
        $owner = User::findOrFail($id);
        $snapshot = $this->snapshot($this->row($id)->first(), $owner);
        return $snapshot + ['templates' => array_values($this->availableTemplates($snapshot['profile']['cards']))];
    }

    public function showcaseCatalog(User $owner): array
    {
        $styleChoices = $this->styles->options($owner, limit: null);
        $ownedTemplates = [];
        foreach ($styleChoices as $style) {
            $ownedTemplates[$style['targetKey'].'@'.$style['targetVersion']] = true;
        }
        $templates = array_values(array_filter($this->templates->activeVersions(),
            static fn (array $target) => ($target['availability'] === 'direct' && !$target['archived'])
                || isset($ownedTemplates[$target['key'].'@'.$target['version']])));

        return ['templates' => $templates, 'styleChoices' => $styleChoices];
    }

    public function save(int $id, int $version, array $profile): array
    {
        return $this->db->transaction(function () use ($id, $version, $profile) {
            $owner = $this->lockAccount($id);
            $row = $this->row($id)->lockForUpdate()->first();
            if ((int) ($row?->revision ?? 0) !== $version) {
                throw new ApiError('profile_revision_conflict');
            }
            $this->validateBackground($owner, $profile);
            $profile['cards'] = $this->bindLegacyTemplates($profile['cards']);
            $this->checkChoices($owner, $profile, Input::decode($row?->draft ?? null));

            $this->references->replace('profile-draft', (string) $id, Kind::Image,
                array_unique([...ProfileDocument::images($profile), ...ShowcaseContent::imageIds($profile)]), $id);
            $this->db->table('ext_profiles')->upsert([[
                'user_id' => $id, 'revision' => $version + 1, 'draft' => Input::json($profile),
            ]], ['user_id'], ['revision', 'draft']);
            $this->storage->prune($id, [...$profile['cards'], ...ProfileDocument::stored($row?->publication)['cards']]);

            return $this->snapshot($this->row($id)->first(), $owner);
        }, 3);
    }

    public function publish(int $id, int $version): array
    {
        return $this->db->transaction(function () use ($id, $version) {
            $owner = $this->lockAccount($id);
            $row = $this->row($id)->lockForUpdate()->first();
            if ($row === null || (int) $row->revision !== $version) {
                throw new ApiError('profile_revision_conflict');
            }
            $draft = ProfileDocument::stored($row->draft);
            $this->validateBackground($owner, $draft);
            $draft['cards'] = $this->bindLegacyTemplates($draft['cards']);
            [$profile, $pending] = $this->stageStorage($draft, $row->publication, $id);
            $sameProfile = (int) $row->published_revision === $version;
            if ($sameProfile && $pending === []) {
                return $this->snapshot($row, $owner, []);
            }

            $public = ProfileDocument::visible($profile, false);
            if (!$sameProfile) {
                $this->references->replace('profile', (string) $id, Kind::Image,
                    ProfileDocument::images($public === null ? null : ProfileDocument::renderedFrame($public)), $id);
                $this->references->replace('profile-showcase', (string) $id, Kind::Image, ShowcaseContent::imageIds($public), $id);
            }
            $this->row($id)->update(['publication' => Input::json($profile), 'published_revision' => $version, 'is_public' => $public !== null]);
            $this->history->record($id, $version, $profile);
            $this->storage->prune($id, $draft['cards']);

            return $this->snapshot($this->row($id)->first(), $owner, []);
        }, 3);
    }

    public function project(?array $profile, User $viewer, int $id, bool $previewStorage = false): ?array
    {
        if ($profile === null) {
            return null;
        }

        $profile['cards'] = $this->showcases->project($this->bindLegacyTemplates($profile['cards']), $viewer, $id);
        $available = $this->availableStyles($id, $profile['cards']);
        $templates = $this->availableTemplates($profile['cards']);
        $used = $targets = [];
        foreach ($profile['cards'] as $index => &$card) {
            $target = self::directTemplate($card, $templates);
            $options = [];
            if ($target !== null) {
                foreach ($target['optionsSchema']['properties'] ?? [] as $name => $property) {
                    if (array_key_exists('default', $property)) {
                        $options[$name] = $property['default'];
                    }
                }
            }
            $version = $available[$card['styleVersionId'] ?? ''] ?? null;
            $styleTarget = $version === null ? null : Templates::styleTarget($version, $card);
            if ($styleTarget !== null) {
                $card['appliedStyleId'] = $version['id'];
                $used[$version['id']] = $version;
                if ($styleTarget['key'] !== Templates::FRAME) {
                    $target = $styleTarget;
                    $options = $version['templateOptions'] ?? [];
                }
            } elseif ((int) $viewer->id !== $id) {
                unset($card['styleAppearance']);
            }
            $card['templateKey'] = $target['key'] ?? Templates::defaultKey($card['type']);
            unset($card['templateVersion']);
            if (isset($target['assetUrl'])) {
                $targets[$index] = $target;
                $card['templateVersion'] = $target['version'];
                $card['showcaseTemplate'] = array_intersect_key($target,
                    array_flip(['key', 'version', 'type', 'name', 'assetUrl', 'releaseId', 'customHeader']));
                if (($target['storageKeys'] ?? []) !== []) {
                    $card['showcaseTemplate']['storageKeys'] = (object) $target['storageKeys'];
                }
                $card['templateOptions'] = (object) $options;
            }
            if ((int) $viewer->id !== $id) {
                unset($card['styleVersionId'], $card['config']['ids']);
                if ($card['type'] === Templates::ANIME_GRID) {
                    $card['config']['slots'] = array_map(static fn (array $slot): array => ['label' => $slot['label'] ?? null], $card['config']['slots']);
                }
            }
        }
        unset($card);
        $content = $this->content->project($profile['cards'], $targets, $viewer, $id);
        $preview = $previewStorage ? $this->storage->drafts($id, $profile['cards'], $targets) : [];
        foreach ($profile['cards'] as $index => &$card) {
            $values = $previewStorage ? ($preview[$card['id']]['values'] ?? []) : ($card['storage'] ?? []);
            $published = ShowcaseStorage::published($values, $targets[$index] ?? []);
            unset($card['storage']);
            if ($published !== []) {
                $card['storage'] = (object) $published;
            }
            unset($card['content']);
            if (isset($content[$index])) {
                $card['content'] = (object) $content[$index];
            }
        }
        unset($card);

        return $used === [] ? $profile : $profile + ['styles' => $used];
    }

    /** Resolve an owner's saved card using the same template and entitlement rules as the profile. */
    public function storageCard(User $owner, string $id, string $identity, bool $lock): array
    {
        $query = $this->row((int) $owner->id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['draft', 'publication']);
        $draft = array_column($this->bindLegacyTemplates(ProfileDocument::stored($row?->draft)['cards']), null, 'id');
        $card = $draft[$id] ?? null;
        if ($card === null || Templates::identity($card) !== $identity) {
            throw new ApiError('showcase_storage_unavailable', 404);
        }
        $target = $this->storageTargets([$card], (int) $owner->id)[0] ?? null;
        if ($target === null) {
            throw new ApiError('showcase_storage_unavailable', 404);
        }
        $publication = array_column(ProfileDocument::stored($row?->publication)['cards'], null, 'id');

        return [$card, $target, self::publishedStorage($card, $publication)];
    }

    private function storageTargets(array $cards, int $owner): array
    {
        $cards = array_filter($cards, static fn (array $card): bool => Templates::template($card) !== Templates::defaultKey($card['type']));
        $definitions = $this->availableTemplates($cards);
        $styles = $this->availableStyles($owner, $cards, includeCss: false);
        $targets = [];
        foreach ($cards as $index => $card) {
            $style = $styles[$card['styleVersionId'] ?? ''] ?? null;
            $target = $style === null ? null : Templates::styleTarget($style, $card);
            if ($target === null || $target['key'] === Templates::FRAME) {
                $target = self::directTemplate($card, $definitions);
            }
            if (isset($target['assetUrl']) && ($target['storageKeys'] ?? []) !== []) {
                $targets[$index] = $target;
            }
        }

        return $targets;
    }

    private function stageStorage(array $profile, ?string $published, int $owner): array
    {
        $targets = $this->storageTargets($profile['cards'], $owner);
        $values = $this->storage->drafts($owner, $profile['cards'], $targets);
        $publication = array_column(ProfileDocument::stored($published)['cards'], null, 'id');
        $pending = [];
        foreach ($profile['cards'] as $index => &$card) {
            $previous = self::publishedStorage($card, $publication);
            $snapshot = isset($targets[$index])
                ? ShowcaseStorage::published($values[$card['id']]['values'] ?? [], $targets[$index])
                : $previous;
            if ($snapshot !== $previous) {
                $pending[] = $card['id'];
            }
            if ($snapshot !== []) {
                $card['storage'] = $snapshot;
            }
        }
        unset($card);

        return [$profile, $pending];
    }

    private static function publishedStorage(array $card, array $publication): array
    {
        $previous = $publication[$card['id']] ?? null;
        $values = isset($previous['storage']) && Templates::identity($previous) === Templates::identity($card) ? $previous['storage'] : [];
        ksort($values);

        return $values;
    }

    public function allowsShowcaseImage(User $viewer, Builder $references): bool
    {
        // The attachment has one owner. The reference locates the publication, whose cards grant access.
        $reference = $references->first(['subject_id', 'attachment_id']);
        if ($reference === null) {
            return false;
        }
        $owner = (int) $reference->subject_id;
        $publication = $this->row($owner)->where('is_public', true)
            ->whereIn('user_id', User::query()->whereVisibleTo($viewer)->select('users.id'))->first(['publication', 'moderation']);
        if ($publication?->publication === null) {
            return false;
        }
        $visible = ProfileDocument::visible(ProfileModeration::publication($publication), false);
        $cards = array_filter($visible['cards'] ?? [], static fn ($card) =>
            in_array($reference->attachment_id, ShowcaseContent::imageIds(['cards' => [$card]]), true));
        $targets = $this->availableTemplates($cards);
        $licensed = [];
        foreach ($cards as $card) {
            $target = $targets[Templates::identity($card)] ?? null;
            if ($target === null || $target['type'] !== $card['type']) {
                continue;
            }
            foreach ($target['contentFields'] ?? [] as $key => $field) {
                if ($field['type'] !== 'images'
                    || !in_array($reference->attachment_id, array_column($card['content'][$key] ?? [], 'id'), true)) {
                    continue;
                }
                if ($target['availability'] === 'direct') {
                    return true;
                }
                $licensed[] = $card;
                break;
            }
        }
        $styles = $this->availableStyles($owner, $licensed, includeCss: false);
        foreach ($licensed as $card) {
            $style = $styles[$card['styleVersionId'] ?? ''] ?? null;
            if ($style !== null && $style['targetKey'] !== Templates::FRAME && Templates::styleTarget($style, $card) !== null) {
                return true;
            }
        }

        return false;
    }

    public function deleted(Deleted $event): void
    {
        $id = (string) $event->user->id;
        $this->db->transaction(function () use ($id): void {
            $this->history->forget((int) $id);
            foreach (['profile-draft', 'profile', 'profile-showcase'] as $scope) {
                $this->references->replace($scope, $id, Kind::Image, [], null);
            }
        }, 3);
    }

    private function availableStyles(int $owner, array $cards, bool $includeCss = true): array
    {
        $ids = array_unique(array_filter(array_column($cards, 'styleVersionId')));
        return $ids === [] ? [] : $this->styles->usable(User::findOrFail($owner), $ids, $includeCss);
    }

    private function bindLegacyTemplates(array $cards): array
    {
        $legacy = array_filter($cards, static fn ($card) => isset($card['styleVersionId'])
            && Templates::template($card) === Templates::defaultKey($card['type']));
        $bindings = $this->styles->showcaseBindings(array_unique(array_column($legacy, 'styleVersionId')));
        foreach ($legacy as $index => $card) {
            if (isset($bindings[$card['styleVersionId']])) {
                $cards[$index] = array_replace($card, $bindings[$card['styleVersionId']]);
            }
        }

        return $cards;
    }

    private function checkChoices(User $owner, array $profile, array $previous): void
    {
        $cards = $profile['cards'];
        $old = array_column($this->bindLegacyTemplates($previous['cards'] ?? []), null, 'id');
        $templates = $this->availableTemplates($cards, lock: true);
        $ids = array_unique(array_filter(array_column($cards, 'styleVersionId')));
        $styles = $this->styles->usable($owner, $ids, includeCss: false);
        $targets = [];
        foreach ($cards as $index => $card) {
            $before = $old[$card['id']] ?? null;
            $changedTemplate = $before === null || $before['type'] !== $card['type']
                || Templates::identity($before) !== Templates::identity($card);
            $style = $styles[$card['styleVersionId']] ?? null;
            $styleTarget = $style === null ? null : Templates::styleTarget($style, $card);
            $definition = $templates[Templates::identity($card)] ?? null;
            if (isset($styleTarget['assetUrl'])) {
                $styleTarget = $definition;
            }
            $direct = self::directTemplate($card, $templates);
            if ($changedTemplate && !empty($direct['archived'])) {
                $direct = null;
            }
            $target = $styleTarget !== null && $styleTarget['key'] !== Templates::FRAME ? $styleTarget : $direct;
            $targets[$index] = $target ?? $definition;
            $changedStyle = $changedTemplate || ($before['styleVersionId'] ?? null) !== $card['styleVersionId']
                || (isset($card['styleAppearance']) && $card['styleAppearance'] != ($before['styleAppearance'] ?? null));
            if ($changedStyle && $card['styleVersionId'] !== null && $styleTarget === null) {
                Input::bad('cards/'.$index.'/styleVersionId', 'style_unavailable');
            }
            if (($changedTemplate || $changedStyle) && $target === null
                && Templates::template($card) !== Templates::defaultKey($card['type'])) {
                Input::bad('cards/'.$index.'/templateKey', 'showcase_template_unavailable');
            }
            if (!$changedStyle) {
                continue;
            }
            if (isset($card['styleAppearance'])) {
                $path = 'cards/'.$index.'/styleAppearance';
                $options = array_column($style['colorOptions'] ?? [], null, 'id');
                if (isset($card['styleAppearance']['scheme']) && !in_array(true, array_column($options, 'followHome'), true)) {
                    Input::bad($path.'/scheme', 'style_color_unavailable');
                }
                foreach (array_keys($card['styleAppearance']['colors'] ?? []) as $id) {
                    if (!($options[$id]['editable'] ?? false)) {
                        Input::bad($path.'/colors/'.$id, 'style_color_unavailable');
                    }
                }
            }
        }
        $this->content->check($owner, $cards, $targets, $old);
    }

    private function availableTemplates(array $cards, bool $lock = false): array
    {
        $references = [];
        foreach ($cards as $card) {
            $key = Templates::template($card);
            if ($key !== Templates::defaultKey($card['type'])) {
                $references[] = ['targetKey' => $key, 'targetVersion' => $card['templateVersion'] ?? Templates::VERSION];
            }
        }

        return $references === [] ? [] : $this->templates->forVersions($references, $lock);
    }

    private static function directTemplate(array $card, array $targets): ?array
    {
        $target = $targets[Templates::identity($card)] ?? null;

        return $target !== null && $target['type'] === $card['type'] && $target['availability'] === 'direct' ? $target : null;
    }

    private function row(int $id): Builder
    {
        return $this->db->table('ext_profiles')->where('user_id', $id);
    }

    private function lockAccount(int $id): User
    {
        return User::query()->lockForUpdate()->findOrFail($id);
    }

    private function snapshot(?object $row, User $owner, ?array $pending = null): array
    {
        $profile = ProfileDocument::stored($row?->draft);
        $profile['navigation'] = ProfileDocument::navigation($profile, true);
        $profile['cards'] = $this->bindLegacyTemplates($profile['cards']);
        if ($pending === null) {
            [, $pending] = $this->stageStorage($profile, $row?->publication, (int) $owner->id);
        }
        return ['revision' => (int) ($row?->revision ?? 0),
            'publishedRevision' => $row?->published_revision === null ? null : (int) $row->published_revision,
            'storagePending' => $pending,
            'profile' => $profile, 'contentChoices' => $this->content->choices($owner, $profile['cards'])];
    }
}

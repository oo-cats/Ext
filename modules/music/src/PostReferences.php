<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Audio;
use Local\Ext\Attachments\Kind;
use Local\Ext\Posts\PostReferenceHandler;
use s9e\TextFormatter\Utils;

final readonly class PostReferences implements PostReferenceHandler
{
    public function __construct(private ConnectionInterface $db, private Audio $audio, private Playlist $playlists) {}

    public static function hasReference(string $content, bool $parsed): bool
    {
        return str_contains($content, '<EXTMUSIC ') || str_contains($content, '<EXTMUSICPLAYLIST ')
            || (!$parsed && str_contains($content, '[[music:'));
    }

    public function sync(Post $saved, array $templateMedia = []): void
    {
        $post = (int) $saved->id;
        $owner = (int) ($saved->edited_user_id ?? $saved->user_id);
        $wanted = ['track' => [], 'playlist' => []];
        $xml = $saved->parsed_content ?? '';
        if (Playlist::isMusicDocument($saved)) {
            $xml = Tracklist::withoutList($xml);
        }
        Utils::replaceAttributes($xml, 'EXTMUSIC', static function (array $attributes) use (&$wanted): array {
            if (($attributes['kind'] ?? null) === 'track') {
                $wanted['track'][$attributes['target']] = true;
            }

            return $attributes;
        });
        Utils::replaceAttributes($xml, 'EXTMUSICPLAYLIST', static function (array $attributes) use (&$wanted): array {
            $wanted['playlist'][$attributes['target']] = true;

            return $attributes;
        });
        $refs = $this->db->table('ext_music_references')->where('post_id', $post);
        $stored = (clone $refs)->get(['kind', 'target_id'])->groupBy('kind');
        foreach ($wanted as $kind => $ids) {
            $known = $stored->get($kind, collect())->pluck('target_id')->all();
            $removed = array_diff($known, array_keys($ids));
            if ($removed !== []) {
                (clone $refs)->where('kind', $kind)->whereIn('target_id', $removed)->delete();
            }
            $new = array_diff(array_keys($ids), $known);
            $added = [];
            if ($new !== []) {
                // The link carries no audio permissions. Readers' access is resolved against the target discussion.
                $added = $kind === 'playlist' ? $new : $this->audio->reusable($owner, $templateMedia[Kind::Audio->value] ?? [])
                    ->whereIn('id', $new)->pluck('id')->all();
                $this->db->table('ext_music_references')->insert(array_map(static fn (string $id) => [
                    'post_id' => $post, 'kind' => $kind, 'target_id' => $id,
                ], $added));
            }
            if ($kind === 'track') {
                $tracks = [...array_intersect($known, array_keys($ids)), ...$added];
            }
        }
        if (Playlist::isFirstPost($saved)) {
            $tracks = [...$tracks, ...$this->playlists->trackIds((int) $saved->discussion_id)];
        }

        $this->audio->syncPost($post, array_values(array_unique($tracks)));
    }
}

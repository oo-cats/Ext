<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Database\Query\Builder;

final readonly class Audio
{
    public function __construct(private Attachments $files, private References $references, private UrlGenerator $url) {}

    public function upload(mixed $file, int $owner, string $folder = FolderTree::ROOT): array
    {
        return $this->files->upload($file, $owner, Kind::Audio, $folder);
    }

    public function streamUrl(string $id): string
    {
        return $this->url->to('api')->route('ext.attachments.audio.show', ['id' => $id]);
    }

    public function ownedBy(int $owner): Builder
    {
        return $this->files->owned($owner, Kind::Audio)->whereNull('trashed_at')->whereNull('restricted_at')->select('id');
    }

    public function reusable(int $owner, array $shared): Builder
    {
        return $this->files->reusable($owner, Kind::Audio, $shared)->select('id');
    }

    public function usedInPost(int $post): Builder
    {
        return $this->references->bySubject('post', (string) $post, Kind::Audio)->select('attachment_id');
    }

    public function syncPost(int $post, array $ids): void
    {
        $this->references->replace('post', (string) $post, Kind::Audio, $ids, null);
    }

    /** @return array{string, int, resource} */
    public function open(string $id, User $actor): array
    {
        [$audio, $stream] = $this->files->open(Kind::Audio, $id, $actor);

        return [$audio->mime, (int) $audio->bytes, $stream];
    }
}

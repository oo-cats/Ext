<?php

declare(strict_types=1);

namespace Local\Ext\Music;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\Post\Post;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class PlaylistWrites
{
    public function __construct(private ConnectionInterface $db, private Container $container, private PlaylistHistory $history) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(fn (Context $context) => $context->model instanceof Discussion
            ? $this->rename($context, $native) : $this->edit($context, $native));
    }

    private function edit(Context $context, Endpoint $native): Post
    {
        $post = $context->model;
        $attributes = $context->body()['data']['attributes'] ?? [];
        $fromFolder = array_key_exists('extMusicSourceFolderId', $attributes);
        if (($fromFolder || array_key_exists('extMusicTitle', $attributes)) && !array_key_exists('content', $attributes)) {
            Input::bad('content', 'required_field');
        }
        if (!array_key_exists('content', $attributes)) {
            return $native->process($context);
        }
        if (!Playlist::isFirstPost($post)) {
            if (array_key_exists('extMusicExpectedRevision', $attributes) || array_key_exists('extMusicTitle', $attributes)) {
                throw new ApiError('document_type_changed');
            }
            if ($fromFolder) {
                Input::bad('extMusicSourceFolderId');
            }

            return $native->process($context);
        }

        return $this->db->transaction(function () use ($post, $attributes, $fromFolder, $native, $context): Post {
            $actor = $context->getActor();
            $folders = $fromFolder ? $this->container->make(FolderPlaylists::class) : null;
            if ($folders) {
                if ((int) $post->discussion->user_id !== (int) $actor->id) {
                    throw new PermissionDeniedException();
                }
                // Folder deletion also takes the owner lock before changing a discussion's folder link.
                $folders->lockOwner($actor);
            }
            $discussion = Discussion::query()->lockForUpdate()->findOrFail($post->discussion_id);
            $current = $discussion->firstPost;
            $current->setRelation('discussion', $discussion);
            $actor->assertCan('edit', $current);
            $expected = $this->expected($discussion, $attributes);
            $original = $current->parsed_content;
            if ($folders) {
                $folder = Input::id($attributes['extMusicSourceFolderId'], 'extMusicSourceFolderId');
                $folders->bind($discussion, $actor, $folder);
            }
            $updated = $native->process($context->withModel($current));
            $ids = Tracklist::ids($updated->parsed_content);
            $owner = (int) $discussion->user_id;
            $playlists = $this->container->make(Playlist::class);
            $previous = $playlists->trackIds((int) $discussion->id);
            if ($expected === 0 || $ids !== $previous) {
                if ($owner !== (int) $actor->id) {
                    throw new PermissionDeniedException();
                }
                $playlists->prepareTracks($owner, $ids, $previous);
                $playlists->replace($discussion, $ids);
            }
            if (isset($attributes['extMusicTitle']) && $attributes['extMusicTitle'] !== $discussion->title) {
                // Rename through the native endpoint after the post and order are saved. Its history entry
                // already contains the new body; a failed rename rolls the whole transaction back.
                $actor->assertCan('rename', $discussion);
                if ($discussion->isDirty('ext_music_folder_id')) $discussion->saveQuietly();
                $response = $this->container->make(\Flarum\Api\Client::class)->withoutErrorHandling()->withActor($actor)
                    ->withBody(['data' => ['type' => 'discussions', 'id' => (string) $discussion->id,
                        'attributes' => ['title' => $attributes['extMusicTitle'], 'extMusicExpectedRevision' => $expected]]])
                    ->send('PATCH', '/discussions/'.$discussion->id);
                if ($response->getStatusCode() >= 300) {
                    throw new ApiError('playlist_title_invalid', $response->getStatusCode());
                }
                $discussion->refresh();
            }
            if ((int) $discussion->ext_music_playlist_revision === $expected
                && ($expected === 0 || $ids !== $previous || $original !== $updated->parsed_content)) {
                $this->history->publish($discussion, $updated, $ids, (int) $actor->id);
            } elseif ($discussion->isDirty('ext_music_folder_id')) {
                $discussion->saveQuietly();
            }
            $updated->setRelation('discussion', $discussion);

            return $updated;
        }, 3);
    }

    private function rename(Context $context, Endpoint $native): Discussion
    {
        $discussion = $context->model;
        $attributes = $context->body()['data']['attributes'] ?? [];
        if (!array_key_exists('title', $attributes)) {
            return $native->process($context);
        }
        if ($discussion->ext_document_type !== Playlist::TYPE || $discussion->ext_music_playlist_revision === null) {
            if (array_key_exists('extMusicExpectedRevision', $attributes)) {
                throw new ApiError('document_type_changed');
            }

            return $native->process($context);
        }

        return $this->db->transaction(function () use ($context, $native, $discussion, $attributes): Discussion {
            $current = Discussion::query()->lockForUpdate()->findOrFail($discussion->id);
            $actor = $context->getActor();
            $actor->assertCan('rename', $current);
            $expected = $this->expected($current, $attributes);
            $title = $current->title;
            $updated = $native->process($context->withModel($current));
            if ($expected > 0 && $updated->title !== $title) {
                $post = $updated->firstPost;
                $ids = Tracklist::ids($post->parsed_content);
                $this->history->publish($updated, $post, $ids, (int) $actor->id);
            }

            return $updated;
        }, 3);
    }

    private function expected(Discussion $discussion, array $attributes): int
    {
        if ($discussion->ext_document_type !== Playlist::TYPE || $discussion->ext_music_playlist_revision === null) {
            throw new ApiError('document_type_changed');
        }
        $expected = $attributes['extMusicExpectedRevision'] ?? null;
        if (!is_int($expected) || $expected < 0) {
            throw new ValidationException(['extMusicExpectedRevision' => '请重新打开歌单编辑器。']);
        }
        if ($expected !== (int) $discussion->ext_music_playlist_revision) {
            throw new ApiError('playlist_changed', 409, meta: ['currentRevision' => (int) $discussion->ext_music_playlist_revision]);
        }

        return $expected;
    }
}

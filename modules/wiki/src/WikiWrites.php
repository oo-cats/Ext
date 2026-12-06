<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Api\Client;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class WikiWrites
{
    private bool $managed = false;

    public function __construct(private readonly ConnectionInterface $db, private readonly EntryFields $fields,
        private readonly WikiTypes $types, private readonly WikiRevisions $revisions, private readonly Container $container) {}

    public function initialize(Discussion $entry, User $actor, array $fields, array $templateImages = []): void
    {
        $this->saveMetadata($entry, $actor, $fields === [] ? null : $fields, templateImages: $templateImages);
        $this->revisions->record($entry, $actor);
    }

    public function wrap(Endpoint $endpoint, string $mode): Endpoint
    {
        $original = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($mode, $original) {
            $body = $context->body()['data'] ?? [];
            $actor = $context->getActor();
            if ($this->managed) {
                return $original->process($context);
            }
            $model = $context->model;
            $entry = null;
            if ($mode === 'post' && $model instanceof Post && WikiPost::isWikiPost($model)
                && array_key_exists('content', $body['attributes'] ?? [])) {
                $entry = $model->discussion;
            }
            if ($mode === 'post' && $entry === null && array_key_exists('extWikiExpectedRevision', $body['attributes'] ?? [])) {
                throw new ApiError('document_type_changed');
            }
            $renaming = isset($body['attributes']['title']);
            if ($mode === 'discussion' && $model instanceof Discussion
                && (isset($body['relationships']['tags']) || ($renaming && WikiPost::isDiscussion($model)))) {
                $entry = $model;
            }
            if (!$entry) {
                return $original->process($context);
            }

            return $this->db->transaction(function () use ($entry, $model, $original, $context, $actor, $body, $renaming): mixed {
                $locked = Discussion::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
                if ($model instanceof Discussion && (!$renaming || !WikiPost::isDiscussion($locked))) {
                    return $original->process($context->withModel($locked));
                }
                if (!WikiPost::isDiscussion($locked)) {
                    throw new ApiError('document_type_changed');
                }
                $header = $context->request->getHeaderLine('X-Ext-Wiki-Revision');
                if ($header !== '' && !preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $header)) {
                    Input::bad('expectedRevision');
                }
                $expected = $header === '' ? (int) $entry->ext_wiki_revision : Input::integer((int) $header, 'expectedRevision', 0);
                if ($model instanceof Post && array_key_exists('extWikiExpectedRevision', $body['attributes'] ?? [])) {
                    $expected = Input::integer($body['attributes']['extWikiExpectedRevision'], 'expectedRevision', 0);
                }
                $this->requireRevision($locked, $expected);
                $actor->assertCan('edit', $locked->firstPost);
                $view = $original->process($context->withModel($model instanceof Discussion ? $locked : $model->refresh()));
                $current = $locked->refresh();
                if ($view instanceof Post) {
                    $current->setRelation('firstPost', $view);
                    $this->saveMetadata($current, $actor);
                }
                $this->revisions->record($current, $actor);
                if ($view instanceof Post) {
                    $view->setRelation('discussion', $current);
                }

                return $view instanceof Discussion ? $current : $view;
            }, 3);
        });
    }

    public function edit(User $actor, string $id, array $body): array
    {
        Api::authorize($actor);
        Input::fields($body, ['expectedRevision', 'title', 'content', 'fields', 'tagIds'], ['expectedRevision']);
        if (count($body) === 1) {
            Input::bad('fields');
        }

        return $this->db->transaction(function () use ($actor, $id, $body): array {
            $entry = WikiPost::browsableDiscussions($actor)->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->requireRevision($entry, Input::integer($body['expectedRevision'], 'expectedRevision', 0));
            $first = $entry->firstPost;
            $actor->assertCan('edit', $first);
            $this->managed = true;
            try {
                $client = $this->container->make(Client::class)->withoutErrorHandling()->withActor($actor);
                if (array_key_exists('content', $body)) {
                    $content = Input::text($body['content'], 'content', 63000);
                    $client->withBody(['data' => ['type' => 'posts', 'id' => (string) $first->id,
                        'attributes' => ['content' => $content]]])->patch('/posts/'.$first->id);
                }
                if (array_key_exists('title', $body) || array_key_exists('tagIds', $body)) {
                    $data = ['type' => 'discussions', 'id' => $id];
                    if (array_key_exists('title', $body)) {
                        $actor->assertCan('rename', $entry);
                        $data['attributes'] = ['title' => Input::text($body['title'], 'title', 200)];
                    }
                    if (array_key_exists('tagIds', $body)) {
                        $tagIds = array_map(static fn ($tag) => Input::id($tag, 'tagIds'), Input::list($body['tagIds'], 'tagIds', 30));
                        $data['relationships']['tags']['data'] = array_map(static fn ($tag) => ['type' => 'tags', 'id' => $tag], array_values(array_unique($tagIds)));
                    }
                    $client->withBody(['data' => $data])->patch('/discussions/'.$id);
                }
            } finally {
                $this->managed = false;
            }
            $entry->refresh();
            if (array_key_exists('content', $body) || array_key_exists('fields', $body)) {
                $patch = array_key_exists('fields', $body) ? Input::object($body['fields'], 'fields') : null;
                $this->saveMetadata($entry, $actor, $patch);
            }
            $this->revisions->record($entry, $actor);

            return ['id' => $id, 'firstPostId' => (string) $entry->first_post_id, 'typeKey' => WikiDocument::TYPE,
                'revision' => (int) $entry->ext_wiki_revision, 'url' => '/d/'.$id];
        }, 3);
    }

    public function patchFields(Discussion $entry, User $actor, array $patch, string $revision, ?array $event, ?string $binding): ?array
    {
        return $this->db->transaction(function () use ($entry, $actor, $patch, $revision, $event, $binding): ?array {
            $current = WikiPost::browsableDiscussions($actor)->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $before = $this->fields->snapshot($current, $actor);
            if (!hash_equals($before['revision'], $revision)) {
                return null;
            }
            if (array_key_exists('related', $patch)) {
                $patch['relatedIds'] = $patch['related'];
                unset($patch['related']);
            }
            $this->saveMetadata($current, $actor, $patch, $event, $binding);
            $this->revisions->record($current, $actor);

            return $this->fields->snapshot($current, $actor);
        });
    }

    private function saveMetadata(Discussion $entry, User $actor, ?array $patch = null, ?array $event = null, ?string $binding = null,
        array $templateImages = []): void
    {
        $post = $entry->firstPost;
        $source = $post->content ?? '';
        $metadata = Metadata::read($source);
        $input = $metadata ?? [];
        Input::fields($input, Metadata::FIELDS);
        if ($patch !== null) {
            Input::fields($patch, Metadata::FIELDS);
            if ($metadata === null) {
                $input = $this->fields->read($entry, $actor);
                $input['relatedIds'] = $input['related'];
                unset($input['related']);
            }
            if (array_key_exists('extra', $patch)) {
                $patch['extra'] = array_replace(Input::object($input['extra'] ?? [], 'fields/extra'),
                    Input::object($patch['extra'], 'fields/extra'));
            }
            $input = array_replace($input, $patch);
        }

        $input['related'] = Metadata::related($input);
        $type = $this->types->definition($entry);
        if (!$type) {
            throw new ApiError('provider_unavailable');
        }
        $input['extra'] = Metadata::extra($input, $type['fieldSchema']);
        $saved = $this->fields->save($entry, $actor, $input, $event, $binding, $templateImages);
        $updated = $patch !== null || $saved['rewrite'] ? Metadata::replace($source, $saved['fields']) : $source;

        if ($updated !== $source || ($metadata !== null && !str_contains($post->parsed_content ?? '', '<EXTWIKIMETA>'))) {
            $post->setRelation('discussion', $entry);
            $post->setContentAttribute(Input::text($updated, 'content', 63000), $actor);
            $post->saveQuietly();
        }
    }

    private function requireRevision(Discussion $entry, int $expected): void
    {
        if ((int) $entry->ext_wiki_revision !== $expected) {
            throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $entry->ext_wiki_revision]);
        }
    }
}

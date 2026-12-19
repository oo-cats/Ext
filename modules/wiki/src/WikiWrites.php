<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Api\Client;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Posts\IndexPostReferences;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class WikiWrites
{
    private bool $managed = false;
    private array $approvedMedia = [];
    private ?array $approvedWrite = null;

    public function __construct(private readonly ConnectionInterface $db, private readonly EntryFields $fields,
        private readonly WikiTypes $types, private readonly Rules $rules, private readonly Container $container) {}

    public function initialize(Discussion $entry, User $actor, array $templateImages = []): void
    {
        if (!$this->managed) {
            throw new ApiError('wiki_proposal_required', 409);
        }
        $this->saveMetadata($entry, $actor, templateImages: array_merge($templateImages, $this->approvedMedia['image'] ?? []));
    }

    public function publishing(): bool
    {
        return $this->managed;
    }

    public function assertCreating(): void
    {
        if (!$this->managed) {
            throw new ApiError('wiki_proposal_required', 409);
        }
    }

    public function wrap(Endpoint $endpoint, string $mode): Endpoint
    {
        $native = clone $endpoint;
        return $endpoint->action(function (Context $context) use ($native, $mode) {
            $data = $context->body()['data'] ?? [];
            $model = $context->model;
            if (!$this->managed) {
                $protected = $mode === 'post' && $model instanceof Post && WikiPost::isCollaborativePost($model)
                    && array_key_exists('content', $data['attributes'] ?? []);
                if ($mode === 'discussion' && $model instanceof Discussion) {
                    $tags = $data['relationships']['tags']['data'] ?? null;
                    $protected = WikiPost::isCollaborative($model) && (isset($data['attributes']['title']) || $tags !== null);
                    if (!$protected && is_array($tags)) {
                        $type = $this->rules->resolve(Rules::tagIds(array_column($tags, 'id')));
                        $protected = in_array($type['typeKey'] ?? null, WikiPost::COLLABORATIVE_TYPES, true);
                    }
                }
                if ($protected) {
                    throw new ApiError('wiki_proposal_required', 409);
                }
            }

            return $native->process($context);
        });
    }

    /** Identifies the single synchronous core write issued from an authorized merge. */
    public function isApprovedWrite(ServerRequestInterface $request): bool
    {
        $write = $this->approvedWrite;
        return $write !== null && RequestUtil::isInternal($request)
            && in_array($request->getAttribute('routeName'), ['discussions.create', 'posts.update'], true)
            && (int) RequestUtil::getActor($request)->id === $write['actor']
            && $request->getMethod() === $write['method'] && $request->getUri()->getPath() === $write['path']
            && ($request->getParsedBody()['data'] ?? null) === $write['data'];
    }

    private function nativeWrite(User $actor, string $method, string $path, array $data): ResponseInterface
    {
        $this->approvedWrite = ['actor' => (int) $actor->id, 'method' => $method, 'path' => $path, 'data' => $data];
        try {
            $response = $this->container->make(Client::class)->withoutErrorHandling()->withActor($actor)
                ->withBody(['data' => $data])->send($method, $path);
        } finally {
            $this->approvedWrite = null;
        }
        $status = $response->getStatusCode();
        if ($status >= 300) {
            $document = json_decode((string) $response->getBody(), true);
            $error = $document['errors'][0] ?? [];
            $retry = $response->getHeaderLine('Retry-After');
            $meta = ctype_digit($retry) && (int) $retry > 0 ? ['retryAfter' => (int) $retry] : [];
            throw new ApiError($error['code'] ?? 'wiki_publication_failed', $status, $error['source']['pointer'] ?? null, $meta);
        }
        return $response;
    }

    /** Called only by the proposal merge transaction following authorization. */
    public function publish(?Discussion $entry, User $author, User $reviewer, array $snapshot, array $media): Discussion
    {
        $tags = array_map(static fn ($id) => ['type' => 'tags', 'id' => (string) $id], $snapshot['tagIds']);
        $this->managed = true;
        $this->approvedMedia = $media;
        try {
            if ($entry === null) {
                // The native create path rechecks this exact candidate against the live rules.
                $expected = $snapshot['documentType'];
                $response = $this->nativeWrite($author, 'POST', '/discussions', ['type' => 'discussions', 'attributes' => [
                    'title' => $snapshot['title'], 'content' => $snapshot['content'],
                    'extDocumentSelection' => Types::token($expected, $snapshot['documentVersion']),
                ], 'relationships' => ['tags' => ['data' => $tags]]]);
                $resource = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

                $created = Discussion::query()->where('ext_document_type', $expected)->with('firstPost')->findOrFail($resource['data']['id']);
                $this->container->make(IndexPostReferences::class)->adoptTemplateMedia($created->firstPost->setRelation('discussion', $created), $media);
                return $created;
            }
            $first = $entry->firstPost;
            if ($first->content !== $snapshot['content']) {
                $this->nativeWrite($author, 'PATCH', '/posts/'.$first->id, ['type' => 'posts', 'id' => (string) $first->id,
                    'attributes' => ['content' => $snapshot['content']]]);
            }
            $before = WikiRevisions::snapshot($entry->refresh());
            $data = [];
            if ($before['title'] !== $snapshot['title']) {
                $data['attributes']['title'] = $snapshot['title'];
            }
            if ($before['tagIds'] !== $snapshot['tagIds']) {
                $data['relationships']['tags']['data'] = $tags;
            }
            if ($data) {
                $this->nativeWrite($reviewer, 'PATCH', '/discussions/'.$entry->id, ['type' => 'discussions', 'id' => (string) $entry->id] + $data);
            }
            $entry->refresh();
            $this->container->make(IndexPostReferences::class)->adoptTemplateMedia($entry->firstPost->setRelation('discussion', $entry), $media);
            if (WikiPost::isDiscussion($entry)) {
                $this->saveMetadata($entry, $author, templateImages: $media['image'] ?? []);
            }

            return $entry->refresh();
        } finally {
            $this->managed = false;
            $this->approvedMedia = [];
        }
    }

    private function saveMetadata(Discussion $entry, User $actor, array $templateImages = []): void
    {
        $post = $entry->firstPost;
        $source = $post->content ?? '';
        $metadata = Metadata::read($source);
        $input = $metadata ?? [];
        Input::fields($input, Metadata::FIELDS);
        $input['related'] = Metadata::related($input);
        $type = $this->types->definition($entry);
        if (!$type) {
            throw new ApiError('provider_unavailable');
        }
        $input['extra'] = Metadata::extra($input, $type['fieldSchema']);
        $saved = $this->fields->save($entry, $actor, $input, null, null, $templateImages);
        $updated = $saved['rewrite'] ? Metadata::replaceDraft($source, $saved['fields']) : $source;

        if ($updated !== $source || ($metadata !== null && !str_contains($post->parsed_content ?? '', '<EXTWIKIMETA>'))) {
            $post->setRelation('discussion', $entry);
            $post->setContentAttribute(Input::text($updated, 'content', 63000), $actor);
            $post->saveQuietly();
        }
    }

}

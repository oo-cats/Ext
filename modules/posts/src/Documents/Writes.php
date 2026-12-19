<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\IndexPostReferences;

final readonly class Writes
{
    public function __construct(private ConnectionInterface $db, private Rules $rules, private Types $types,
        private Templates $templates, private IndexPostReferences $references) {}

    public function assign(Saving $event): void
    {
        $tags = $event->data['relationships']['tags']['data'] ?? [];
        if ($event->discussion->exists) {
            return;
        }
        if (is_array($tags) && $tags !== []) {
            $type = $this->rules->resolve(Rules::tagIds(array_column($tags, 'id')));
            if ($type && is_subclass_of($type['provider'], TransactionalDocument::class)
                && !isset($event->data['attributes']['extDocumentSelection'])) {
                Input::bad('extDocumentSelection', 'document_selection_required');
            }
            $this->prepare($event->discussion, $type);
        }
        $this->expect($event->discussion, $event->data['attributes']['extDocumentSelection'] ?? null);
    }

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            $body = $context->body()['data'] ?? [];
            $attributes = $body['attributes'] ?? [];
            $tags = $body['relationships']['tags']['data'] ?? [];
            if (!$tags && !isset($attributes['extDocumentFields']) && !isset($attributes['extDocumentSelection'])) {
                return $native->process($context);
            }

            return $this->db->transaction(function () use ($native, $context, $attributes, $tags) {
                $fields = Input::object($attributes['extDocumentFields'] ?? [], 'extDocumentFields');
                $selection = $attributes['extDocumentSelection'] ?? null;
                if (is_string($selection) && preg_match('/^([a-z][a-z0-9_.-]*)@([1-9][0-9]{0,9})$/D', $selection, $match)
                    && ($selected = $this->types->type($match[1], (int) $match[2]))
                    && is_subclass_of($selected['provider'], TransactionalDocument::class)) {
                    $provider = $this->types->provider($selected);
                    $created = false;
                    return $provider->create($context, $fields,
                        function () use ($native, $context, $selection, $tags, $attributes, &$created): Discussion {
                            if ($created) throw new ApiError('document_publication_failed');
                            $created = true;
                            $discussion = $native->process($context);
                            if (!$discussion instanceof Discussion) {
                                throw new ApiError('document_publication_failed');
                            }
                            $this->expect($discussion, $selection);
                            $this->adopt($discussion, $this->templateMedia($discussion, $tags, $attributes));

                            return $discussion;
                        });
                }
                $discussion = $native->process($context);
                if (!$discussion instanceof Discussion) {
                    return $discussion;
                }
                $this->expect($discussion, $attributes['extDocumentSelection'] ?? null);
                $type = $this->storedType($discussion);
                $media = $this->templateMedia($discussion, $tags, $attributes);
                $this->save($discussion, $context->getActor(), $type, $fields, $media);
                $this->adopt($discussion, $media);

                return $discussion;
            }, 3);
        });
    }

    private function expect(Discussion $discussion, ?string $expected): void
    {
        $current = Types::selection($discussion);
        if ($expected !== null && $expected !== $current) {
            throw new ApiError('document_type_changed', meta: ['selection' => $current]);
        }
    }

    private function storedType(Discussion $discussion): ?array
    {
        return $discussion->ext_document_type === null ? null : ($this->types->type($discussion->ext_document_type, (int) $discussion->ext_document_version)
            ?? throw new ApiError('document_type_unavailable', 422));
    }

    private function prepare(Discussion $discussion, ?array $type): void
    {
        $discussion->ext_document_type = $type['typeKey'] ?? null;
        $discussion->ext_document_version = $type['typeVersion'] ?? null;
        if ($type !== null && is_subclass_of($type['provider'], GuardsCreation::class)) {
            $this->types->provider($type)->assertCreating();
        }
    }

    private function templateMedia(Discussion $discussion, array $tags, array $attributes): array
    {
        $content = $attributes['content'] ?? '';
        if ($tags === [] || !is_string($content)
            || (stripos($content, 'attachment:') === false && stripos($content, '[[music:track:') === false)) {
            return [];
        }

        return $this->templates->mediaFor(Rules::tagIds(array_column($tags, 'id')), Types::selection($discussion), lock: true);
    }

    private function adopt(Discussion $discussion, array $media): void
    {
        if ($media !== [] && $discussion->firstPost !== null) {
            $this->references->adoptTemplateMedia($discussion->firstPost->setRelation('discussion', $discussion), $media);
        }
    }

    private function save(Discussion $discussion, User $actor, ?array $type, array $fields, array $templateMedia): void
    {
        if ($type !== null) {
            $provider = $this->types->provider($type);
            if (!$provider instanceof Document) Input::bad('extDocumentSelection', 'document_selection_required');
            $provider->save($discussion, $actor, $fields, $type, $templateMedia);
        } elseif ($fields !== []) {
            Input::bad('extDocumentFields');
        }
    }
}

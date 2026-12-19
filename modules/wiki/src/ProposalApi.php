<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Cache\RateLimiter;
use Local\Ext\Common\ApiError;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class ProposalApi extends Api
{
    public function __construct(private readonly WikiProposals $proposals, private readonly RateLimiter $rate,
        private readonly ProposalInbox $inbox) {}

    private function revision(User $actor, array $revision, array $query): JsonResponse
    {
        Input::fields($query, ['view']);
        if (isset($query['view'])) {
            Input::option($query['view'], 'view', ['read']);
            $revision['reading'] = resolve(RevisionReading::class)->render($actor, $revision['snapshot']);
        }
        return $this->response($revision);
    }

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        if ($method !== 'GET' && !$actor->isGuest() && !$actor->can('postWithoutThrottle')) {
            $preview = ($route['bylines'] ?? null) === 'preview';
            $key = ($preview ? 'ext:wiki:byline-preview:' : 'ext:wiki:proposal-writes:').$actor->id;
            if ($this->rate->tooManyAttempts($key, $preview ? 120 : 30)) {
                throw new ApiError('wiki_proposal_rate_limited', 429, meta: ['retryAfter' => max(1, $this->rate->availableIn($key))]);
            }
            $this->rate->hit($key, 60);
        }
        if (isset($route['bylines'])) {
            self::authorize($actor);
            Input::fields($query, []);
            if ($route['bylines'] === 'preview') {
                Input::fields($body, ['entryId','proposalId','baseRevisionId','expectedCandidateId','fromRevision','content','paragraphs','tagIds', ...AutoByline::FIELDS], ['content']);
                return $this->response($this->proposals->preview($actor, $body));
            }
            Input::fields($body, ['expectedCandidateId','paragraphIds'], ['expectedCandidateId','paragraphIds']);
            return $this->response($this->proposals->change($actor, Input::id($route['proposalId'], 'proposalId'), 'confirm-byline',
                Input::integer($body['expectedCandidateId'], 'expectedCandidateId', 1, PHP_INT_MAX), $body));
        }
        if (isset($route['entryId'])) {
            $id = Input::id($route['entryId'], 'entryId');
            if ($method === 'POST') {
                Input::fields($query, []);
                Input::fields($body, ['revisionId', 'baseRevisionId'], ['revisionId', 'baseRevisionId']);
                if (isset($route['undo'])) {
                    return $this->response($this->proposals->revert($actor, $id,
                        Input::integer($body['revisionId'], 'revisionId', 1, PHP_INT_MAX),
                        WikiProposals::idOrNull($body['baseRevisionId'], 'baseRevisionId')), 201);
                }
                return $this->response($this->proposals->restore($actor, $id,
                    Input::integer($body['revisionId'], 'revisionId', 1, PHP_INT_MAX),
                    WikiProposals::idOrNull($body['baseRevisionId'], 'baseRevisionId')), 201);
            }
            if (isset($route['revisionId'])) {
                $version = $this->proposals->version($actor, $id, (int) Input::id($route['revisionId'], 'revisionId'));
                return $this->revision($actor, $version, $query);
            }
            Input::fields($query, ['before']);
            [$data, $cursor, $meta] = $this->proposals->log($actor, $id, isset($query['before']) ? Input::id($query['before'], 'before') : null);
            return $this->response($data, meta: $meta + ['nextCursor' => $cursor]);
        }
        self::authorize($actor);
        if (isset($route['joint'])) {
            Input::fields($query, []);
            Input::fields($body, ['members'], ['members']);
            return $this->response($this->proposals->mergeTogether($actor, Input::list($body['members'], 'members', 12)));
        }
        if (!isset($route['proposalId'])) {
            if ($method === 'GET') {
                $entry = isset($query['entryId']) ? Input::id($query['entryId'], 'entryId') : null;
                if (isset($route['summary'])) {
                    Input::fields($query, ['entryId']);
                    return $this->response($this->inbox->counts($actor, $entry));
                }
                Input::fields($query, ['entryId', 'before', 'box', 'status']);
                $meta = $entry ? $this->proposals->entryMeta($actor, $entry) : [];
                [$data, $cursor] = $this->inbox->page($actor, $entry,
                    isset($query['before']) ? Input::text($query['before'], 'before', 39) : null,
                    Input::text($query['box'] ?? 'visible', 'box', 12),
                    isset($query['status']) ? Input::text($query['status'], 'status', 10) : null);
                if (!isset($query['before'])) {
                    $meta['summary'] = $this->inbox->counts($actor, $entry);
                }
                return $this->response($data, meta: $meta + ['nextCursor' => $cursor]);
            }
            Input::fields($query, []);
            $keys = ['entryId', 'baseRevisionId', 'title', 'tagIds', 'content'];
            if (!isset($body['entryId'])) $keys[] = 'expectedSelection';
            Input::fields($body, [...$keys, ...Bibliography::FIELDS, ...AutoByline::FIELDS,
                'fromRevision', 'paragraphs', 'bylineReason', 'summary'], $keys);
            return $this->response($this->proposals->open($actor,
                $body['entryId'] === null ? null : Input::id($body['entryId'], 'entryId'),
                WikiProposals::idOrNull($body['baseRevisionId'], 'baseRevisionId'), ProposalContent::snapshot($body),
                isset($body['fromRevision']) ? Input::integer($body['fromRevision'], 'fromRevision', 1, PHP_INT_MAX) : null,
                isset($body['paragraphs']) ? Input::list($body['paragraphs'], 'paragraphs', 4096) : null,
                trim(Input::text($body['bylineReason'] ?? '', 'bylineReason', 1000, true)), summary: trim(Input::text($body['summary'] ?? '', 'summary', 160, true)),
                bylineOptions: array_intersect_key($body, array_flip(AutoByline::FIELDS)),
                expectedSelection: $body['entryId'] === null ? Input::text($body['expectedSelection'], 'expectedSelection', 107) : null), 201);
        }
        $id = Input::id($route['proposalId'], 'proposalId');
        if (isset($route['activity'])) {
            Input::fields($query, ['before']);
            [$rows, $next] = $this->proposals->activity($actor, $id, isset($query['before']) ? Input::id($query['before'], 'before') : null);
            return $this->response($rows, meta: ['nextCursor' => $next]);
        }
        if (isset($route['candidateId'])) {
            $version = $this->proposals->candidate($actor, $id, (int) Input::id($route['candidateId'], 'candidateId'));
            return $this->revision($actor, $version, $query);
        }
        Input::fields($query, []);
        if ($method === 'GET') {
            return $this->response($this->proposals->show($actor, $id));
        }
        if (isset($route['assignee'])) {
            $fields = ['expectedCandidateId', 'expectedAssigneeId'];
            if ($method === 'PUT') $fields[] = 'assigneeId';
            Input::fields($body, $fields, $fields);
            return $this->response($this->proposals->change($actor, $id, $method === 'PUT' ? 'assigned' : 'released',
                Input::integer($body['expectedCandidateId'], 'expectedCandidateId', 1, PHP_INT_MAX), $body));
        }
        $action = $route['action'] ?? 'update';
        $required = $action === 'update' ? ['expectedCandidateId', 'title', 'content', 'tagIds'] : ['expectedCandidateId'];
        if (in_array($action, ['comment', 'request-changes'], true)) {
            $required[] = 'note';
        }
        Input::fields($body, match ($action) {
            'update' => [...$required, ...Bibliography::FIELDS, ...AutoByline::FIELDS, 'expectedSelection', 'baseRevisionId', 'paragraphs', 'bylineReason', 'summary'],
            'merge' => [...$required, 'baseRevisionId', 'expectedReviewEventId'],
            'comment', 'request-changes' => [...$required, 'paragraphId', 'replyTo'],
            'approve', 'request-review', 'close' => [...$required, 'note'],
            default => $required,
        }, $required);
        return $this->response($this->proposals->change($actor, $id, $action,
            Input::integer($body['expectedCandidateId'], 'expectedCandidateId', 1, PHP_INT_MAX), $body));
    }
}

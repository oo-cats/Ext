<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Http\RequestUtil;
use Flarum\Settings\Event\Saving as SettingsSaving;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class DraftController implements RequestHandlerInterface
{
    public const SCENES = ['discussion', 'reply', 'short', 'wiki', 'playlist', 'edit'];
    public const LIMIT_SETTING = 'local-ext.draftLimit';
    public const DEFAULT_LIMIT = 100;

    public function __construct(
        private ConnectionInterface $db,
        private Tokens $tokens,
        private DraftTargets $targets,
        private SettingsRepositoryInterface $settings,
    ) {}

    public static function validateLimit(SettingsSaving $event): void
    {
        if (array_key_exists(self::LIMIT_SETTING, $event->settings)) {
            $limit = $event->settings[self::LIMIT_SETTING];
            if (is_string($limit) && ctype_digit($limit)) {
                $limit = (int) $limit;
            }
            $event->settings[self::LIMIT_SETTING] = (string) Input::integer($limit, self::LIMIT_SETTING, 0);
        }
    }

    public function handle(ServerRequestInterface $request): JsonResponse
    {
        $actor = RequestUtil::getActor($request);
        Api::authorize($actor);
        $id = ($request->getAttribute('routeParameters') ?? [])['id'] ?? null;
        $owned = $this->db->table('ext_post_drafts')->where('user_id', $actor->id);
        $query = $request->getQueryParams();
        unset($query['id']);
        if ($id === null) {
            return $this->list($actor, $owned, $query);
        }

        Input::fields($query, []);
        $item = (clone $owned)->where('id', $id);
        $method = $request->getMethod();

        if ($method === 'GET') {
            $row = $item->first() ?? throw new ApiError('draft_not_found', 404);

            return $this->response($this->view($row, $this->targets->views($actor, collect([$row]), checkParents: true)[$id])
                + ['draft' => Input::decode($row->payload)]);
        }

        $body = Input::object($request->getParsedBody() ?? [], '/');
        if ($method === 'PUT' && $request->getHeaderLine('If-None-Match') === '*'
            && !$request->hasHeader('If-Match')) {
            Input::fields($body, ['scene', 'discussionId', 'postId', 'draft'], ['scene', 'draft']);
            $scene = Input::option($body['scene'], 'scene', self::SCENES);
            $discussion = self::contextId($body['discussionId'] ?? null, 'discussionId');
            $post = self::contextId($body['postId'] ?? null, 'postId');
            if ($scene === 'discussion' ? $discussion !== null || $post !== null
                : $discussion === null || ($scene !== 'reply' && $post === null)) {
                Input::bad('discussionId', 'invalid_draft_target');
            }
            $draft = $this->payload($scene, $body['draft']);
            $this->create($actor, $owned, $this->values($draft) + ['id' => $id, 'user_id' => $actor->id,
                'scene' => $scene, 'discussion_id' => $discussion, 'post_id' => $post, 'revision' => 1]);

            return $this->response(['id' => $id, 'revision' => 1], 201);
        }

        if (!preg_match('/^"([1-9][0-9]{0,9})"$/D', $request->getHeaderLine('If-Match'), $parts)
            || $request->hasHeader('If-None-Match') || (int) $parts[1] > 4294967294) {
            self::changed();
        }
        $revision = (int) $parts[1];
        $item->where('revision', $revision);
        if ($method === 'DELETE') {
            Input::fields($body, []);
            if ($item->delete() !== 1) {
                self::changed();
            }

            return $this->response(null);
        }

        $row = $item->first() ?? self::changed();
        if ($method === 'PATCH') {
            Input::fields($body, []);
            $this->targets->assertCanConvert($actor, $row);
            $draft = Input::decode($row->payload);
            if (preg_match('/^@"(?:[^"\\\\]|\\\\.)*"#p([1-9][0-9]{0,9})(?![0-9])[ \t]*/', $draft['content'], $mention)
                && $mention[1] === (string) $row->post_id) {
                $draft['content'] = substr($draft['content'], strlen($mention[0]));
            }
            $context = ['post_id' => null, 'scene' => 'reply'];
        } else {
            Input::fields($body, ['draft'], ['draft']);
            $draft = $this->payload($row->scene, $body['draft']);
            $context = [];
        }
        if ($item->update($this->values($draft) + $context + ['revision' => $revision + 1]) !== 1) {
            self::changed();
        }

        return $this->response(['id' => $id, 'revision' => $revision + 1]);
    }

    private function create(User $actor, Builder $owned, array $row): void
    {
        $this->db->transaction(function () use ($actor, $owned, $row): void {
            // Serialize new drafts for this account before reading its current slots.
            $this->db->table('users')->where('id', $actor->id)->lockForUpdate()->first(['id'])
                ?? throw new ApiError('authentication_required', 401);
            $limit = max(0, (int) $this->settings->get(self::LIMIT_SETTING, self::DEFAULT_LIMIT));
            $full = $limit === 0 || (clone $owned)->orderBy('updated_at')->orderBy('id')
                ->offset($limit - 1)->first(['id']) !== null;

            if ($full) {
                if ((clone $owned)->where('id', $row['id'])->exists()) {
                    self::changed();
                }
                throw new ApiError('draft_limit_reached', meta: ['limit' => $limit]);
            }
            if ($owned->insertOrIgnore($row) !== 1) {
                self::changed();
            }
        }, 3);
    }

    private function list(User $actor, Builder $owned, array $query): JsonResponse
    {
        Input::fields($query, ['scene', 'discussionId', 'postId', 'entryId', 'proposalId', 'limit', 'cursor']);
        if (isset($query['scene'])) {
            $owned->where('scene', Input::option($query['scene'], 'scene', self::SCENES));
        }
        foreach (['discussionId' => 'discussion_id', 'postId' => 'post_id'] as $key => $column) {
            if (isset($query[$key])) {
                $owned->where($column, $query[$key] === '0' ? null : self::contextId($query[$key], $key));
            }
        }

        if (isset($query['entryId'])) {
            $owned->where('payload->wikiProposal->entryId', (string) Input::id($query['entryId'], 'entryId'));
            if (!isset($query['proposalId'])) {
                $owned->whereNull('payload->wikiProposal->id');
            }
        }
        if (isset($query['proposalId'])) {
            $owned->where('payload->wikiProposal->id', (string) Input::id($query['proposalId'], 'proposalId'));
        }

        [$rows, $next] = $this->tokens->page($owned->select(['id', 'scene', 'discussion_id', 'post_id', 'summary', 'revision', 'updated_at']),
            $query, 'drafts:'.$actor->id, descending: true, time: 'updated_at');
        $targets = $this->targets->views($actor, $rows);

        return new JsonResponse(['data' => $rows->map(fn ($row) => $this->view($row, $targets[$row->id]))->values()->all(),
            'meta' => ['nextCursor' => $next]], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function view(object $row, array $target): array
    {
        return ['id' => $row->id, 'scene' => $row->scene, 'summary' => $row->summary, 'revision' => (int) $row->revision,
            'discussionId' => $row->discussion_id === null ? null : (string) $row->discussion_id,
            'postId' => $row->post_id === null ? null : (string) $row->post_id,
            'updatedAt' => Input::iso($row->updated_at), 'target' => $target];
    }

    private function payload(string $scene, mixed $value): array
    {
        $input = Input::object($value, 'draft');
        $payload = ['content' => Input::text($input['content'] ?? '', 'content', 63000, true)];
        $fields = ['content'];
        if ($scene === 'edit' && isset($input['baseHash'])) {
            $fields[] = 'baseHash';
            $hash = Input::text($input['baseHash'], 'baseHash', 64);
            if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) Input::bad('baseHash');
            $payload['baseHash'] = $hash;
        }
        if (in_array($scene, ['wiki', 'discussion'], true)) {
            $fields[] = 'wikiProposal';
            if (isset($input['wikiProposal'])) {
                $context = Input::object($input['wikiProposal'], 'wikiProposal');
                Input::fields($context, ['entryId', 'baseRevisionId', 'id', 'expectedCandidateId', 'fromRevision'], ['entryId', 'baseRevisionId']);
                $payload['wikiProposal'] = [
                    'entryId' => isset($context['entryId']) ? Input::id($context['entryId'], 'entryId') : null,
                    'baseRevisionId' => isset($context['baseRevisionId']) ? Input::integer($context['baseRevisionId'], 'baseRevisionId', 1, PHP_INT_MAX) : null,
                ];
                if (isset($context['fromRevision'])) {
                    $payload['wikiProposal']['fromRevision'] = Input::integer($context['fromRevision'], 'fromRevision', 1, PHP_INT_MAX);
                }
                if (isset($context['id'])) {
                    $payload['wikiProposal']['id'] = Input::id($context['id'], 'id');
                    $payload['wikiProposal']['expectedCandidateId'] = Input::integer($context['expectedCandidateId'] ?? null, 'expectedCandidateId', 1, PHP_INT_MAX);
                }
            }
        }
        if ($scene === 'discussion') {
            $fields = [...$fields, 'title', 'tagIds', 'musicFolderId', 'bounty'];
            // A resume hint only. Publication always checks the rules or the stored target.
            if (array_key_exists('selection', $input)) {
                $fields[] = 'selection';
                $selection = Input::text($input['selection'], 'selection', 112);
                if ($selection !== 'discussion') {
                    if (!preg_match('/^([^@]+)@([1-9][0-9]{0,9})$/D', $selection, $parts) || $parts[1] === 'discussion') {
                        Input::bad('selection');
                    }
                    Input::typeKey($parts[1], 'selection');
                    Input::integer((int) $parts[2], 'selection');
                }
                $payload['selection'] = $selection;
            }
            $payload['title'] = Input::text($input['title'] ?? '', 'title', 200, true);
            $payload['tagIds'] = array_values(array_unique(array_map(
                static fn ($id) => Input::id($id, 'tagIds'), Input::list($input['tagIds'] ?? [], 'tagIds', 100))));
            if (array_key_exists('bounty', $input)) {
                $bounty = Input::object($input['bounty'], 'bounty');
                Input::fields($bounty, ['currencyId', 'amount', 'expiresAt', 'criteria']);
                $currency = $bounty['currencyId'] ?? '';
                $expiresAt = $bounty['expiresAt'] ?? null;
                $payload['bounty'] = [
                    'currencyId' => $currency === '' ? '' : Input::id($currency, 'bounty.currencyId'),
                    'amount' => Input::text($bounty['amount'] ?? '', 'bounty.amount', 28, true),
                    'expiresAt' => $expiresAt === '' ? '' : Input::time($expiresAt, 'bounty.expiresAt'),
                    'criteria' => Input::text($bounty['criteria'] ?? '', 'bounty.criteria', 300, true),
                ];
            }
        }
        if ($scene === 'playlist') {
            $fields = [...$fields, 'musicRevision', 'musicFolderId', 'musicTitle'];
            if (isset($input['musicTitle'])) $payload['musicTitle'] = Input::text($input['musicTitle'], 'musicTitle', 80, true);
            $payload['musicRevision'] = Input::integer($input['musicRevision'] ?? null, 'musicRevision', 0, 4294967295);
        }
        if ($scene === 'wiki') {
            $fields = [...$fields, 'wikiRevision', 'wikiBaseRevisionId'];
            if (isset($input['wikiBaseRevisionId'])) {
                $payload['wikiBaseRevisionId'] = Input::integer($input['wikiBaseRevisionId'], 'wikiBaseRevisionId', 1, PHP_INT_MAX);
            }
            if (isset($input['wikiRevision'])) {
                $payload['wikiRevision'] = Input::integer($input['wikiRevision'], 'wikiRevision', 0, 4294967295);
            }
        }
        if (in_array($scene, ['wiki', 'discussion'], true)) {
            $fields = [...$fields, 'reviewSummary', ...\Local\Ext\Wiki\Bibliography::FIELDS];
            if (isset($input['reviewSummary'])) $payload['reviewSummary'] = Input::text($input['reviewSummary'], 'reviewSummary', 160, true);
            $payload += \Local\Ext\Wiki\Bibliography::read($input);
        }
        if (in_array($scene, ['wiki', 'discussion'], true) && isset($input['wikiBylines'])) {
            $fields[] = 'wikiBylines';
            $payload['wikiBylines'] = self::bylines($input['wikiBylines']);
        }
        Input::fields($input, $fields);
        if (array_key_exists('musicFolderId', $input)) {
            $payload['musicFolderId'] = Input::id($input['musicFolderId'], 'musicFolderId');
        }

        return $payload;
    }

    // Keep edits against their previous text ranges. Wiki reconciles them with the new text on preview and submission.
    private static function bylines(mixed $value): array
    {
        $data = Input::object($value, 'wikiBylines');
        Input::fields($data, ['paragraphs', 'bylineReason', 'autoByline', 'templateDigest', 'conflictDraft'], ['paragraphs']);
        foreach (['autoByline', 'conflictDraft'] as $field) {
            if (array_key_exists($field, $data)) Input::flag($data[$field], $field);
        }
        if (isset($data['templateDigest']) && !preg_match('/^[a-f0-9]{64}$/D', Input::text($data['templateDigest'], 'templateDigest', 64))) {
            Input::bad('templateDigest');
        }
        if (isset($data['bylineReason'])) Input::text($data['bylineReason'], 'bylineReason', 1000, true);
        $key = static function (mixed $id): void {
            if (!is_string($id) || !preg_match('/^p-[a-f0-9]{16}$/D', $id)) Input::bad('paragraphs/id');
        };
        foreach (Input::list($data['paragraphs'], 'paragraphs', 4096) as $row) {
            $row = Input::object($row, 'paragraphs');
            $required = ['start', 'end', 'hash', 'authors', 'anonymous', 'source'];
            Input::fields($row, [...$required, 'id', 'origins', 'skipAuto'], $required);
            if (array_key_exists('skipAuto', $row)) Input::flag($row['skipAuto'], 'skipAuto');
            if (isset($row['id'])) $key($row['id']);
            $start = Input::integer($row['start'], 'start', 0, 126000);
            Input::integer($row['end'], 'end', $start, 126000);
            if (!preg_match('/^[a-f0-9]{64}$/D', Input::text($row['hash'], 'hash', 64))) Input::bad('hash');
            Input::flag($row['anonymous'], 'anonymous');
            Input::text($row['source'], 'source', 500, true);
            foreach (Input::list($row['authors'], 'authors', 12) as $userId) Input::id($userId, 'authors');
            foreach (Input::list($row['origins'] ?? [], 'origins', 4096) as $origin) $key($origin);
        }

        return $data;
    }

    private function values(array $draft): array
    {
        return ['payload' => Input::json($draft), 'summary' => self::summary($draft),
            'updated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u')];
    }

    private static function summary(array $draft): string
    {
        $title = trim($draft['title'] ?? '');
        $preview = $title === '' ? trim($draft['content'] ?? '') : $title;

        return trim(preg_replace('/\s+/u', ' ', mb_substr($preview, 0, 160)));
    }

    private static function contextId(mixed $value, string $field): ?int
    {
        return $value === null ? null : Input::integer((int) Input::id($value, $field), $field, 1, 4294967295);
    }

    private static function changed(): never
    {
        throw new ApiError('draft_changed', 412);
    }

    private function response(?array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}

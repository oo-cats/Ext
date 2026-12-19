<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;

final class OperationsApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Tokens $tokens,
        private readonly ReportCases $cases, private readonly ModerationTargets $targets) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $area = $route['area'] ?? null;
        $id = $route['id'] ?? null;
        if ($id !== null && $area !== 'attachments') $id = Input::id($id, 'id');
        if ($method === 'POST') {
            Input::fields($query, []);
            $direct = null;
            if ($area === 'attachments' || $area === 'styles') {
                $fields = ['hidden', 'reason', 'requestId', 'version'];
                Input::fields($body, $fields, $fields);
                $body['hidden'] = Input::flag($body['hidden'], 'hidden');
                $direct = [$area === 'attachments' ? 'attachment' : 'style', $id];
                $id = null;
            } elseif (!$id) {
                Input::fields($body, ['target', 'version', 'requestId', 'reason'], ['requestId', 'target', 'reason']);
            } else {
                Input::fields($body, ['reason', 'requestId', 'action', 'expectedRevision'], ['requestId', 'expectedRevision']);
            }
            $caseId = $this->cases->submit($actor, $id, $area !== null, $body, $direct);
            return $this->response(['id' => $caseId], !$id && !$direct ? 201 : 200);
        }
        if ($area === 'history') return $this->history($actor, $query);
        if ($area === 'attachments' && !$id) return $this->files($actor, $query);
        if ($area === 'reports' && !$id) {
            [$cases, $next] = $this->cases->queue($actor, $query);
            return $this->response($cases, meta: ['nextCursor' => $next]);
        }
        Input::fields($query, []);
        if ($area === 'attachments' || $area === 'styles') {
            $target = $this->targets->read($actor, $area === 'attachments' ? 'attachment' : 'style', $id, true);
            if ($area === 'styles') $target['usage'] = $this->targets->styleUsage($id);
            return $this->response($target);
        }
        return $this->response($this->cases->detail($actor, $id, $area === 'reports'));
    }

    private function history(User $actor, array $query): JsonResponse
    {
        self::authorize($actor, 'history.view');
        Input::fields($query, ['actorId', 'userId', 'target', 'targetId', 'action', 'result', 'from', 'until', 'limit', 'cursor']);
        $rows = $this->db->table('ext_operations')->whereIn('permission', Operations::historyScope($actor, Operations::permissions($actor)));
        if (!$actor->hasPermission('local-ext.reports.review')) $rows->where('target', '!=', 'report');
        foreach (['actorId' => 'actor_id', 'userId' => 'user_id'] as $key => $column) {
            if (isset($query[$key])) $rows->where($column, Input::id($query[$key], $key));
        }
        foreach (['target' => 'target', 'targetId' => 'target_id', 'result' => 'result', 'action' => 'action'] as $key => $column) {
            if (isset($query[$key])) $rows->where($column, Input::text($query[$key], $key, 96));
        }
        Operations::filterPeriod($rows, 'created_at', $query);
        [$page, $next] = $this->tokens->page($rows, $query, 'operations:'.$actor->id, true, 'id', 'created_at');
        return $this->response($page->map(static fn ($r) => ['id' => (string) $r->id, 'actorId' => (string) $r->actor_id,
            'action' => $r->action, 'target' => $r->target, 'targetId' => $r->target_id, 'result' => $r->result,
            'userId' => $r->user_id ? (string) $r->user_id : null, 'reference' => $r->reference,
            'createdAt' => Input::iso($r->created_at)]), meta: ['nextCursor' => $next]);
    }

    private function files(User $actor, array $query): JsonResponse
    {
        self::authorize($actor, 'attachments.restrict');
        Input::fields($query, ['userId', 'kind', 'restricted', 'id', 'limit', 'cursor']);
        $rows = $this->db->table('ext_attachments')->whereNull('trashed_at');
        if (isset($query['id'])) $rows->where('id', Input::text($query['id'], 'id', 32));
        if (isset($query['userId'])) $rows->where('user_id', Input::id($query['userId'], 'userId'));
        if (isset($query['kind'])) $rows->where('kind', Input::option($query['kind'], 'kind', ['image', 'audio', 'document']));
        if (isset($query['restricted'])) {
            $rows->whereNull('restricted_at', 'and', Input::option($query['restricted'], 'restricted', ['true', 'false']) === 'true');
        }
        [$page, $next] = $this->tokens->page($rows, $query, 'managed-files:'.$actor->id, true, 'id', 'uploaded_at');
        return $this->response($page->map(static fn ($r) => ['id' => $r->id, 'userId' => (string) $r->user_id, 'name' => $r->filename,
            'kind' => $r->kind, 'bytes' => (string) $r->bytes, 'restricted' => $r->restricted_at !== null,
            'uploadedAt' => Input::iso($r->uploaded_at)]), meta: ['nextCursor' => $next]);
    }
}

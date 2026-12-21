<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class ManuscriptApi extends Api
{
    public function __construct(private readonly IssueDesk $desk, private readonly IssuePlans $rows,
        private readonly IssuePublication $publication, private readonly PublicationPlans $plans,
        private readonly Manuscripts $manuscripts, private readonly EditorialSelections $selections,
        private readonly EditorialRequests $requests, private readonly CatalogueGrants $grants,
        private readonly ExportPlan $sources, private readonly Publications $publications,
        private readonly ConnectionInterface $db) {}

    private function open(User $actor, int $id, array $body): array
    {
        Input::fields($body,['label','issueDate','scheduled','requestId'],['requestId']);
        if (!$this->grants->access($actor,$id)['edit']) throw new ApiError('permission_denied',403);
        return $this->requests->once($actor,'open:'.$id,$body,function () use ($actor,$id,$body): array {
            $book = $this->rows->book($id,true);
            if (!$this->grants->access($actor,$id,true)['edit']) throw new ApiError('permission_denied',403);
            if (Input::flag($body['scheduled'] ?? false,'scheduled')) {
                $plan = $this->rows->plan($id,true) ?? throw new ApiError('publication_plan_changed',409);
                $row = $this->plans->openNext($actor,$book,$plan,true);
            } else {
                $label = trim(Input::text($body['label'] ?? '','label',150,true));
                $row = $this->manuscripts->create($actor,$book,['label'=>$label,'issue_date'=>Manuscripts::date($body['issueDate'] ?? null)]);
            }
            return ['id'=>(string)$id,'manuscriptId'=>(string)$row->id];
        });
    }

    private function search(User $actor, array $query): array
    {
        Input::fields($query,['q','tagIds','children','type','before']);
        $tags = isset($query['tagIds']) ? explode(',',Input::text($query['tagIds'],'tagIds',1000)) : [];
        $tags = array_map(static fn ($v)=>Input::id($v,'tagIds'),Input::list($tags,'tagIds',50));
        $type = Input::option($query['type'] ?? 'all','type',['all','wiki','article','collaborative','playlist','post']);
        return $this->sources->search($actor,trim(Input::text($query['q'] ?? '','q',200,true)),
            $tags,($query['children'] ?? '') === '1',$type,isset($query['before']) ? (int)Input::id($query['before'],'before') : null);
    }

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        if ($method === 'GET') Input::fields($body,[]);
        else Input::fields($query,[]);
        $action = $route['work'] ?? null;
        if (isset($route['edition'])) return $this->response($this->publication->withdraw($actor,$route['edition']));
        $before = isset($query['before']) ? (int)Input::id($query['before'],'before') : null;
        if (isset($route['catalogue'])) {
            $id = (int)Input::id($route['catalogue'],'catalogue');
            if ($action === 'subscription') {
                $choice = Input::flag($body['subscribed'] ?? null,'subscribed');
                $key = ['user_id'=>$actor->id,'catalogue_id'=>$id];
                $table = $this->db->table('ext_wiki_subscriptions');
                if ($choice) {
                    if (!$this->publications->listing($actor,['view'=>'books','catalogueId'=>(string)$id])['items']) throw new ApiError('edition_unavailable',404);
                    $table->insertOrIgnore($key+['created_at'=>gmdate('Y-m-d H:i:s')]);
                } else $table->where($key)->delete();
                return $this->response(['subscribed'=>$choice]);
            }
            if ($method === 'GET') return $this->response($this->manuscripts->listing($actor,$id,$before));
            return $this->response($this->open($actor,$id,$body),201);
        }
        if (!isset($route['manuscript']) && $method === 'GET') {
            return $this->response($this->manuscripts->search($actor,$query));
        }
        $mid = (int) Input::id($route['manuscript'],'manuscript');
        $id = $this->manuscripts->parent($mid);
        $access = $this->grants->requireDraft($actor,$id);
        if ($method === 'GET') {
            if (isset($route['discussion'])) {
                $discussion = (int) Input::id($route['discussion'], 'discussion');
                return $this->response($this->selections->replies($actor, $id, $mid, $discussion, $query));
            }
            if (isset($route['proof'])) {
                $entry = isset($query['entry']) ? (int)Input::id($query['entry'],'entry') : null;
                return $this->response($this->publication->sample($actor,$id,$mid,$route['proof'],$entry));
            }
            if ($action === 'candidates' || $action === 'chapter-impact') {
                Input::fields($query, $action === 'candidates' ? ['chapter','before'] : ['chapter'], ['chapter']);
                $chapter = Input::text($query['chapter'], 'chapter', 48);
                if ($action === 'candidates') {
                    return $this->response($this->selections->candidates($actor,$id,$mid,$chapter,$before));
                }
                if (!$access['edit']) throw new ApiError('permission_denied',403);
                return $this->response(ChapterRemoval::impact($this->db, $mid, [$chapter])[$chapter]);
            }
            return $this->response(match ($action) {
                'sources' => $this->search($actor,$query),
                default => $this->desk->read($actor,$id,$mid),
            });
        }
        if ($action === 'proofs' || in_array($action,['approve','cancel','skip'],true)) {
            if ($action === 'proofs') $this->publication->request($actor,$id,$mid,$body);
            else $this->publication->act($actor,$id,$mid,$action,['proofId'=>$route['proof'] ?? null]+$body);
            return $this->response($this->desk->read($actor,$id,$mid));
        }
        return $this->response(match ($action) {
            'related' => $this->sources->preview($actor,$body),
            'preview' => $this->desk->preview($actor,$id,$mid,$body),
            'selections' => $this->selections->apply($actor,$id,$mid,$body),
            'move' => $this->selections->move($actor,$id,$mid,$body),
            'revisions' => $this->desk->save($actor,$id,$mid,$body),
        });
    }
}

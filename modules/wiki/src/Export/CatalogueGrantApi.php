<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** An administrator grants or revokes one member at a time against a saved directory. */
final class CatalogueGrantApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Catalogues $catalogues) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        if (!$actor->isAdmin()) throw new ApiError('permission_denied', 403);
        Input::fields($query, []);
        $fields = match ($method) {
            'PUT' => ['revisionId', 'version', 'edit', 'publish', 'chapters'],
            'DELETE' => ['revisionId', 'version'],
            default => [],
        };
        Input::fields($body, $fields, $fields);
        $id = (int) Input::id($route['catalogue'], 'catalogue');
        $member = isset($route['member']) ? (int) Input::id($route['member'], 'member') : null;
        $result = $this->db->transaction(function () use ($actor, $id, $method, $member, $body): array {
            $row = $this->db->table('ext_wiki_catalogues')->where('id', $id)
                ->when($member, static fn ($q) => $q->lockForUpdate())->first();
            if (!$row) throw new ApiError('catalogue_missing', 404);
            $revision = (int) $row->head_id;
            $draft = $this->catalogues->selection($actor, $row);
            $chapters = [];
            foreach ($draft['chapters'] as $chapter) {
                if (isset($chapter['id'])) $chapters[] = ['id' => $chapter['id'], 'title' => $chapter['title']];
            }

            if ($member !== null) {
                if ($revision !== Input::integer($body['revisionId'], 'revisionId', 1, PHP_INT_MAX)) {
                    throw new ApiError('catalogue_conflict', 409);
                }
                $this->change($id, $member, $method, $body, array_column($chapters, 'id'));
            }

            $items = $this->db->table(CatalogueGrants::TABLE.' as g')->join('users as u', 'u.id', '=', 'g.user_id')
                ->where('g.catalogue_id', $id)->orderBy('u.username')
                ->get(['g.user_id', 'u.username', 'g.version', 'g.can_edit', 'g.can_publish', 'g.chapters'])
                ->map(static fn ($r) => [
                    'id' => (string) $r->user_id, 'username' => $r->username, 'version' => $r->version,
                    'edit' => (bool) $r->can_edit, 'publish' => (bool) $r->can_publish, 'chapters' => Input::decode($r->chapters),
                ])->all();
            return ['revisionId' => $revision, 'chapters' => $chapters, 'items' => $items];
        }, 3);
        return $this->response($result);
    }

    private function change(int $catalogue, int $member, string $method, array $body, array $available): void
    {
        $key = ['catalogue_id' => $catalogue, 'user_id' => $member];
        $table = $this->db->table(CatalogueGrants::TABLE);
        $grant = (clone $table)->where($key);
        $version = (clone $grant)->lockForUpdate()->value('version');
        if ($version !== $body['version'] || ($method === 'DELETE' && $version === null)) {
            throw new ApiError('grant_conflict', 409);
        }
        if ($method === 'DELETE') {
            $grant->delete();
            return;
        }

        $edit = Input::flag($body['edit'], 'edit');
        $publish = Input::flag($body['publish'], 'publish');
        $chapters = Input::list($body['chapters'], 'chapters', count($available));
        $allowed = array_fill_keys($available, true);
        foreach ($chapters as $chapter) {
            if (!is_string($chapter) || !isset($allowed[$chapter])) Input::bad('chapters');
            unset($allowed[$chapter]);
        }
        if (($edit && $chapters) || (!$edit && !$publish && !$chapters)) Input::bad('chapters');
        $user = User::query()->whereKey($member)->sharedLock()->first();
        if (!$user || $user->isAdmin()) Input::bad('member', 'grant_member_invalid');
        $values = ['can_edit' => $edit, 'can_publish' => $publish, 'chapters' => Input::json($chapters),
            'version' => bin2hex(random_bytes(16))];
        if ($version === null) $table->insert($key + $values);
        else $grant->update($values);
    }
}

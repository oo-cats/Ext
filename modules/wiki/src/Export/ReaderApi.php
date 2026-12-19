<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class ReaderApi extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Editions $editions,
        private readonly Corrections $corrections) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if ($method === 'PATCH') {
            self::authorize($actor);
            Input::fields($query, []);
            return $this->response($this->corrections->review($actor, Input::id($route['correction'], 'correction'), $body));
        }
        $edition = $this->editions->load($actor, $route['edition']);
        if ($route['panel'] === 'corrections') {
            self::authorize($actor);
            if ($method === 'POST') {
                Input::fields($query, []);
                return $this->response($this->corrections->create($actor, $edition, $body), 201);
            }
            Input::fields($body, []);
            Input::fields($query, ['after']);
            return $this->response($this->corrections->listing($actor, $edition, self::after($query)));
        }

        Input::fields($body, []);
        Input::fields($query, ['after', 'entry', 'anchor'], ['entry']);
        $entry = Input::id($query['entry'], 'entry');
        $rows = $this->db->table('ext_wiki_read_links')->where('target_entry', $entry);
        if (isset($query['anchor'])) {
            $anchor = Input::text($query['anchor'], 'anchor', 128);
            $rows->where('target', str_starts_with($anchor, 'doc-'.$entry.'-') ? $anchor : 'doc-'.$entry.'-s-'.$anchor);
        }
        $results = $rows->where('edition_id', $edition->id)->where('id', '>', self::after($query))
            ->orderBy('id')->limit(21)->get();
        $items = [];
        foreach ($results->take(20) as $r) {
            $items[] = ['entry' => (string) $r->entry_id, 'text' => $r->context,
                'anchor' => 'doc-'.$r->entry_id.'-r-'.$r->ordinal];
        }
        return $this->response(['items' => $items, 'next' => $results->count() > 20 ? (string) $results[19]->id : null]);
    }

    private static function after(array $query): int
    {
        return isset($query['after']) ? (int) Input::id($query['after'], 'after') : 0;
    }
}

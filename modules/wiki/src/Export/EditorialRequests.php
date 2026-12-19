<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** The caller checks current access before every attempt, including a replay. */
final readonly class EditorialRequests
{
    private const TABLE = 'ext_wiki_editorial_requests';

    public function __construct(private ConnectionInterface $db) {}

    private static function key(User $actor, mixed $id): array
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) Input::bad('requestId');
        return ['user_id'=>$actor->id,'request_id'=>$id];
    }

    public function lookup(User $actor, mixed $id): array
    {
        return Input::decode($this->db->table(self::TABLE)->where(self::key($actor,$id))->value('result'));
    }

    public function once(User $actor, string $intent, array $body, callable $write): array
    {
        $key = self::key($actor,$body['requestId'] ?? null);
        $digest = hash('sha256',Input::json([$intent,$body]));
        return $this->db->transaction(function () use ($key,$digest,$write): array {
            $table = $this->db->table(self::TABLE);
            $new = $table->insertOrIgnore($key + ['digest'=>$digest,'created_at'=>gmdate('Y-m-d H:i:s')]);
            $record = $table->where($key);
            if (!$new) {
                $prior = $record->lockForUpdate()->first();
                if (!$prior || $prior->digest !== $digest || !$prior->result) throw new ApiError('editorial_request_conflict',409);
                return Input::decode($prior->result);
            }
            $result = $write();
            $record->update(['result'=>Input::json($result)]);
            return $result;
        },3);
    }
}

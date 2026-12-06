<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Illuminate\Database\ConnectionInterface;

final class Tokens
{
    private ?string $secret = null;

    public function __construct(private readonly ConnectionInterface $db) {}

    private function sign(string $value, string $purpose): string
    {
        $this->secret ??= (string) $this->db->table('settings')->where('key', 'local-ext.signing-key')->value('value');
        if (strlen($this->secret) !== 64) {
            throw new ApiError('temporarily_unavailable', 503);
        }

        return hash_hmac('sha256', $purpose.':'.$value, $this->secret);
    }

    public function pack(string $purpose, array $value): string
    {
        $body = rtrim(strtr(base64_encode(Input::json($value)), '+/', '-_'), '=');

        return $body.'.'.$this->sign($body, $purpose);
    }

    public function unpack(string $purpose, mixed $value, string $field, string $reason): array
    {
        if (!is_string($value) || strlen($value) > 16384 || !preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/D', $value, $parts)
            || !hash_equals($this->sign($parts[1], $purpose), $parts[2])) {
            Input::bad($field, $reason);
        }

        return Input::decode(base64_decode(strtr($parts[1], '-_', '+/'), true));
    }

    public function page(object $query, array $params, string $scope, bool $descending = false, string $column = 'id', ?string $time = null): array
    {
        $size = $params['limit'] ?? '20';
        if (!is_string($size) || !preg_match('/^[1-9][0-9]?$/D', $size)) {
            Input::bad('limit');
        }
        $size = Input::integer((int) $size, 'limit', 1, 50);
        $cursor = $params['cursor'] ?? null;
        unset($params['cursor'], $params['limit']);
        ksort($params);
        $purpose = 'page:'.$scope.':'.hash('sha256', Input::json($params));
        $op = $descending ? '<' : '>';
        $direction = $descending ? 'desc' : 'asc';
        if ($cursor !== null) {
            $last = $this->unpack($purpose, $cursor, 'cursor', 'invalid_cursor');
            if ($time === null) {
                $query->where($column, $op, $last['id']);
            } else {
                $query->where(static fn ($q) => $q->where($time, $op, $last['time'])->orWhere(
                    static fn ($q) => $q->where($time, $last['time'])->where($column, $op, $last['id'])));
            }
        }
        if ($time !== null) {
            $query->orderBy($time, $direction);
        }
        $rows = $query->orderBy($column, $direction)->limit($size + 1)->get();
        $more = $rows->count() > $size;
        $rows = $rows->take($size);
        $last = $rows->last();

        $columnParts = explode('.', $column);

        return [$rows, $more ? $this->pack($purpose, ['id' => (string) $last->{end($columnParts)},
            ...($time === null ? [] : ['time' => $last->$time])]) : null];
    }
}

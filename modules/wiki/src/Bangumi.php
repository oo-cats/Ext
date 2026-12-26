<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Cache\Repository;
use Local\Ext\Attachments\Kind;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\StreamInterface;

final readonly class Bangumi
{
    private const LIMIT = 10;
    private const ANIME = 2;
    private const GAME = 4;

    public function __construct(private Client $http, private Repository $cache) {}

    public static function parseLookup(string $value, string $kind): ?array
    {
        if (preg_match('/^https?:\/\//i', $value)) {
            $parts = parse_url($value);
            if (!$parts || !in_array(strtolower($parts['host'] ?? ''), ['bgm.tv', 'bangumi.tv', 'chii.in'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                || !preg_match('~^/(subject|character)/([0-9]+)/?$~D', $parts['path'] ?? '', $match)) {
                Input::bad('q', 'bangumi_invalid_source');
            }
            [, $kind, $value] = $match;
        } elseif (!ctype_digit($value)) {
            return null;
        }

        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $value) || (int) $value > 4294967295) {
            Input::bad('q', 'bangumi_invalid_source');
        }

        return ['kind' => $kind, 'id' => $value];
    }

    public function search(string $kind, string $keyword, int $page, string $actor): array
    {
        $result = $this->request('POST', 'search/'.$kind.'s?limit='.self::LIMIT.'&offset='.($page * self::LIMIT),
            ['keyword' => $keyword, 'filter' => ['nsfw' => false]], $actor);
        if (!is_array($result['data'] ?? null) || !array_is_list($result['data']) || count($result['data']) > self::LIMIT) {
            throw new ApiError('bangumi_unavailable', 502);
        }
        $items = [];
        foreach ($result['data'] as $row) {
            if (!is_array($row) || ($row['nsfw'] ?? false) === true || !is_int($row['id'] ?? null) || $row['id'] <= 0 || $row['id'] > 4294967295) {
                continue;
            }
            $items[] = self::item($kind, $row);
        }

        return ['items' => $items, 'more' => $page < 19 && count($result['data']) === self::LIMIT
            && ($page + 1) * self::LIMIT < (int) ($result['total'] ?? 0)];
    }

    public function detail(array $source, string $actor): array
    {
        $record = $this->request('GET', $source['kind'].'s/'.$source['id'], null, $actor);
        if ((string) ($record['id'] ?? '') !== $source['id']) {
            throw new ApiError('bangumi_unavailable', 502);
        }
        if (($record['nsfw'] ?? false) === true) {
            throw new ApiError('bangumi_not_found', 404);
        }

        return $record;
    }

    /** Use the server's resolved item, never the caller's expectedCover as the download URL. */
    public function cover(string $url, string $actor): StreamInterface
    {
        if (!self::pictureUrl($url)) Input::bad('expectedCover');

        return $this->fetch('GET', $url, null, $actor, image: true);
    }

    private function request(string $method, string $path, ?array $body, string $actor): array
    {
        $key = 'local-ext:wiki:bgm:'.hash('sha256', $path.json_encode($body, JSON_THROW_ON_ERROR));
        $cached = $this->cache->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $stream = $this->fetch($method, 'https://api.bgm.tv/v0/'.$path, $body, $actor);
        try {
            $data = json_decode((string) $stream, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiError('bangumi_unavailable', 502);
        }
        if (!is_array($data)) {
            throw new ApiError('bangumi_unavailable', 502);
        }
        $this->cache->put($key, $data, 90);

        return $data;
    }

    private function fetch(string $method, string $url, ?array $body, string $actor, bool $image = false): StreamInterface
    {
        $cooldown = 'local-ext:wiki:bgm:cooldown'.($image ? ':cover' : '');
        $blocked = (int) $this->cache->get($cooldown, 0) - time();
        if ($blocked > 0) {
            throw new ApiError('bangumi_rate_limited', 429, meta: ['retryAfter' => $blocked]);
        }
        $bucket = $image ? 'cover' : $method;
        if (!$this->cache->add('local-ext:wiki:bgm:actor:'.$bucket.':'.$actor, true, 1)) {
            throw new ApiError('bangumi_rate_limited', 429, meta: ['retryAfter' => 1]);
        }
        $limit = $image ? Kind::Image->limit() : 1048576;
        try {
            $response = $this->http->request($method, $url, [
                'headers' => ['Accept' => $image ? 'image/*' : 'application/json', 'User-Agent' => 'ExtFlarum2/0.1'],
                ...($body === null ? [] : ['json' => $body]),
                'allow_redirects' => false, 'http_errors' => false, 'decode_content' => !$image, 'connect_timeout' => 2,
                'timeout' => 6, 'read_timeout' => 3,
                'progress' => static function ($total, $downloaded) use ($limit, $image): void {
                    if (max($total, $downloaded) > $limit) {
                        throw new ApiError($image ? 'bangumi_cover_too_large' : 'bangumi_unavailable', 502);
                    }
                },
            ]);
            $status = $response->getStatusCode();
            if ($status === 429) {
                $header = $response->getHeaderLine('Retry-After');
                $seconds = ctype_digit($header) ? (int) $header : ((strtotime($header) ?: time() + 30) - time());
                $seconds = max(1, min(3600, $seconds));
                $this->cache->put($cooldown, time() + $seconds, $seconds);
                throw new ApiError('bangumi_rate_limited', 429, meta: ['retryAfter' => $seconds]);
            }
            if ($status === 404 || $status === 403) {
                throw new ApiError($image ? 'bangumi_cover_unavailable' : 'bangumi_not_found', 404);
            }
            if ($status !== 200 || ($response->getBody()->getSize() ?? 0) > $limit) {
                throw new ApiError('bangumi_unavailable', 502);
            }

            return $response->getBody();
        } catch (GuzzleException) {
            throw new ApiError('bangumi_unavailable', 502);
        }
    }

    private static function pictureUrl(mixed $url): bool
    {
        return is_string($url) && preg_match('~^https://lain\.bgm\.tv/(?:r/[0-9]+/)?pic/(?:cover|crt)/(?:[\w-]+/)*[\w.-]+\.(?:jpe?g|png|gif|webp)(?:\?r=[0-9]+)?$~D', $url);
    }

    private static function picture(array $row, string ...$sizes): ?string
    {
        foreach ($sizes as $size) {
            $url = $row['images'][$size] ?? null;
            if (self::pictureUrl($url)) {
                return $url;
            }
        }

        return null;
    }

    public static function item(string $kind, array $row): array
    {
        $original = self::text($row['name'] ?? null);
        $title = self::text($row['name_cn'] ?? null) ?: $original;
        $type = $kind === 'character' ? '角色' : match ($row['type'] ?? null) {
            1 => '书籍', self::ANIME => '动画', 3 => '音乐', self::GAME => '游戏', 6 => '三次元', default => '作品',
        };

        $cover = self::picture($row, 'large', 'medium', 'common', 'small', 'grid');
        return ['kind' => $kind, 'id' => (string) $row['id'], 'title' => $title, 'original' => $original,
            'cover' => $cover, 'thumbnail' => self::picture($row, 'small', 'grid', 'common', 'medium') ?? $cover,
            'type' => $type, 'date' => self::date($row['date'] ?? null)];
    }

    public static function proposal(string $kind, array $row): array
    {
        $item = self::item($kind, $row);
        $box = [];
        foreach (is_array($row['infobox'] ?? null) ? $row['infobox'] : [] as $field) {
            if (!is_array($field) || !is_string($field['key'] ?? null)) {
                continue;
            }
            $values = $field['value'] ?? null;
            foreach (is_array($values) ? $values : [$values] as $value) {
                $label = self::text(is_array($value) ? ($value['v'] ?? null) : $value);
                if ($label !== '') {
                    $box[$field['key']][] = $label;
                }
            }
        }
        $list = static function (string ...$keys) use ($box): array {
            return array_slice(array_values(array_unique(array_merge([], ...array_map(
                static fn (string $key): array => $box[$key] ?? [], $keys
            )))), 0, 32);
        };
        $first = static fn (string ...$keys): ?string => $list(...$keys)[0] ?? null;
        $aliases = array_filter([$item['original'], ...$list('别名', '名前', '其它译名')], static fn ($name) =>
            $name !== '' && mb_strlen($name) <= 80);
        $height = $first('身高', '身長');
        $month = $row['birth_mon'] ?? null;
        $day = $row['birth_day'] ?? null;
        $year = $row['birth_year'] ?? null;
        $birthday = is_int($month) && is_int($day) && checkdate($month, $day, is_int($year) && $year >= 1000 && $year <= 9999 ? $year : 2000)
            ? (is_int($year) && $year >= 1000 && $year <= 9999 ? sprintf('%04d-', $year) : '').sprintf('%02d-%02d', $month, $day) : null;
        $sourceType = $kind === 'character' ? $kind : ($row['type'] ?? null);
        $facts = ['originalName' => $item['original']] + match ($sourceType) {
            self::ANIME => ['format' => self::text($row['platform'] ?? null), 'airDate' => $item['date'],
                'episodes' => is_int($row['eps'] ?? null) && $row['eps'] > 0 ? $row['eps'] : null,
                'directors' => $list('导演', '監督'), 'studios' => $list('动画制作', '制作', 'アニメーション制作'),
                'originalWork' => $first('原作')],
            self::GAME => ['releaseDate' => $item['date'], 'platforms' => $list('平台', 'プラットフォーム'),
                'gameType' => $first('游戏类型', 'ジャンル'), 'developers' => $list('开发', '開発元'), 'publishers' => $list('发行', '発売元')],
            'character' => ['gender' => match ($row['gender'] ?? null) {'male' => '男', 'female' => '女', default => $first('性别')},
                'birthday' => $birthday, 'heightCm' => is_string($height) && preg_match('/^([1-9][0-9]{0,2})\s*(?:cm|厘米)$/iuD', $height, $match) ? (int) $match[1] : null],
            default => [],
        };

        return ['item' => $item, 'patch' => ['aliases' => array_slice(array_values(array_unique($aliases)), 0, 32),
            'extra' => array_filter($facts, static fn ($value) => $value !== null && $value !== '' && $value !== [])],
            'referenceSummary' => self::text($row['summary'] ?? null, 280),
            'metaTags' => self::tags($row['meta_tags'] ?? [], false),
            'userTags' => self::tags($row['tags'] ?? [], true)];
    }

    private static function tags(mixed $values, bool $named): array
    {
        $labels = [];
        foreach (array_slice(is_array($values) ? $values : [], 0, 32) as $value) {
            $label = self::text($named && is_array($value) ? ($value['name'] ?? null) : $value, 81);
            if ($label !== '' && mb_strlen($label) <= 80) {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    private static function text(mixed $value, int $limit = 200): string
    {
        return is_string($value) ? mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value) ?? ''), 0, $limit) : '';
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }
}

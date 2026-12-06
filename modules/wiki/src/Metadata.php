<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Foundation\ValidationException;
use Local\Ext\Common\Input;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class Metadata
{
    public const BLOCK = '~\A---[ \t]*\r?\n[\s\S]*?^---[ \t]*(?:\r?\n|\z)~m';
    public const FIELDS = ['summary', 'aliases', 'tags', 'relatedIds', 'extra', 'image'];

    public static function read(string $source): ?array
    {
        if (!preg_match('~\A---[ \t]*\r?\n~', $source)) {
            return null;
        }
        if (!preg_match(self::BLOCK, $source, $block)) {
            throw new ValidationException(['content' => '请用独占一行的 --- 结束 Wiki 资料段。']);
        }
        $yaml = substr($block[0], strpos($block[0], "\n") + 1);
        $yaml = substr($yaml, 0, (int) strrpos($yaml, '---'));
        try {
            $values = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_EXCEPTION_ON_ALIAS);
        } catch (ParseException $error) {
            $line = max(1, $error->getParsedLine()) + 1;
            throw new ValidationException(['content' => "Wiki 资料段第 {$line} 行不是有效的 YAML。"]);
        }

        return Input::object($values ?? [], 'content/metadata');
    }

    public static function image(array $values): ?string
    {
        $value = $values['image'] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match('/^attachment:([a-f0-9]{32})$/D', $value, $match)) {
            Input::bad('fields/image', 'image_unavailable');
        }

        return $match[1];
    }

    public static function related(array $values): array
    {
        return array_map(static function ($target): int {
            $id = (int) Input::id(is_int($target) ? (string) $target : $target, 'fields/relatedIds');
            if ($id > 4294967295) {
                Input::bad('fields/relatedIds');
            }

            return $id;
        }, Input::list($values['relatedIds'] ?? [], 'fields/relatedIds', 100));
    }

    public static function extra(array $values, array $schema): array
    {
        $extra = Input::schema(Input::object($values['extra'] ?? [], 'fields/extra'), $schema, 'fields/extra');
        foreach ($extra as $name => $value) {
            $format = $schema['properties'][$name]['format'] ?? null;
            if (!in_array($format, ['date', 'month-day-or-date'], true) || $value === '') {
                continue;
            }
            if ($format === 'month-day-or-date' && preg_match('/^\d{2}-\d{2}$/D', $value)) {
                $value = '2000-'.$value;
            }
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new ValidationException([$name => '请用引号填写有效日期（YYYY-MM-DD'.($format === 'date' ? '' : ' 或 MM-DD').'）。']);
            }
        }

        return $extra;
    }

    public static function replaceDraft(string $source, array $fields): string
    {
        $header = self::header($fields);
        if (preg_match(self::BLOCK, $source, $block)) {
            return $header.substr($source, strlen($block[0]));
        }

        return $header."\n".$source;
    }

    public static function replace(string $source, array $fields): string
    {
        $body = preg_replace(self::BLOCK, '', $source, 1);

        return self::header($fields)."\n".ltrim($body, "\r\n");
    }

    private static function header(array $fields): string
    {
        $yaml = Yaml::dump($fields, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        return "---\n".rtrim($yaml, "\r\n")."\n---\n";
    }
}

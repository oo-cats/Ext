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

    public static function body(string $source, bool $wiki): string
    {
        return $wiki ? preg_replace(self::BLOCK, '', $source, 1) : $source;
    }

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

    public static function extra(array $values, array $schema, ?string $source = null): array
    {
        $extra = Input::object($values['extra'] ?? [], 'fields/extra');
        foreach ($extra as $name => $value) {
            $format = $schema['properties'][$name]['format'] ?? null;
            if (!in_array($format, ['date', 'month-day-or-date'], true) || $value === '') {
                continue;
            }
            $label = $schema['properties'][$name]['title'] ?? $name;
            if ($source && preg_match(self::BLOCK, $source, $header)
                && preg_match('/^ +'.preg_quote($name, '/').':/m', $header[0], $match, PREG_OFFSET_CAPTURE)) {
                $label = '第 '.(substr_count($source, "\n", 0, $match[0][1]) + 1).' 行 · '.$label;
            }
            if (!is_string($value)) {
                throw new ValidationException([$name => "$label 请用双引号填写日期，例如 \"2020-01-02\"。"]);
            }
            if ($format === 'month-day-or-date' && preg_match('/^\d{2}-\d{2}$/D', $value)) {
                $value = '2000-'.$value;
            }
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new ValidationException([$name => $label.' 请用引号填写有效日期（YYYY-MM-DD'.($format === 'date' ? '' : ' 或 MM-DD').'）。']);
            }
        }

        return Input::schema($extra, $schema, 'fields/extra');
    }

    public static function replaceDraft(string $source, array $fields): string
    {
        if (!preg_match(self::BLOCK, $source, $block)) {
            return self::header($fields)."\n".$source;
        }
        $old = self::read($source);
        if ($old === $fields) return $source;

        // Edit only real top-level keys. Never guess where a quoted or flow mapping ends.
        $header = $block[0];
        $newline = str_contains($header, "\r\n") ? "\r\n" : "\n";
        $open = strpos($header, "\n") + 1;
        $end = strrpos($header, '---');
        $yaml = substr($header, $open, $end - $open);
        preg_match_all('/^([a-zA-Z][a-zA-Z0-9_]*):(?=[ \t\r\n]|$)/m', $yaml, $keys, PREG_OFFSET_CAPTURE);
        $remaining = $fields;
        $out = substr($header, 0, $open).substr($yaml, 0, $keys[1][0][1] ?? strlen($yaml));
        foreach ($keys[1] as $i => [$key, $offset]) {
            $next = $keys[1][$i + 1][1] ?? strlen($yaml);
            $chunk = substr($yaml, $offset, $next - $offset);
            if (array_key_exists($key, $fields) && $fields[$key] === $old[$key]) {
                $out .= $chunk;
            } else {
                $out .= self::patchField($chunk, $key, $old[$key], $fields, $newline);
            }
            unset($remaining[$key]);
        }
        if ($remaining) $out .= self::dump($remaining, $newline);
        $out .= substr($source, $end);
        try {
            $actual = self::read($out);
            if (count($actual) === count($fields) && array_replace($fields, $actual) === $fields) return $out;
        } catch (ValidationException|\Local\Ext\Common\ApiError) {
            // An unsupported YAML layout must not replace the author's draft.
        }
        throw new ValidationException(['content' => '无法保留原有 YAML 格式，请直接编辑资料段。']);
    }

    private static function patchField(string $chunk, string $key, mixed $old, array $fields, string $newline): string
    {
        // Keep comments and whitespace between fields, including those just above the closing delimiter.
        $lines = explode($newline, $chunk);
        $end = count($lines);
        while ($end && preg_match('/^\s*(?:#.*)?$/', $lines[$end - 1])) $end--;
        $tail = implode($newline, array_slice($lines, $end));
        $field = implode($newline, array_slice($lines, 0, $end));
        $new = $fields[$key] ?? null;
        if (is_array($old) && is_array($new) && $old && array_slice($new, 0, count($old), true) === $old
            && preg_match('/^[a-zA-Z]+:[ \t]*(?:#.*)?\R( +)\S/', $field, $indent)) {
            $additional = array_slice($new, count($old));
            if ($additional) {
                $added = self::dump($additional, $newline);
                return $field.$newline.preg_replace('/^(?=.)/m', $indent[1], $added).$tail;
            }
        }
        // Preserve trailing comments on single-line lists without interpreting quoted # characters.
        $suffix = '';
        if (preg_match('/^([a-zA-Z]+:[ \t]*\[.*\])([ \t]+#.*)$/D', $field, $match) && is_array($new)) {
            $field = $match[1];
            $suffix = $match[2];
        }
        if (preg_match('/(?:^|\s)#/m', $field) || ($suffix && !array_key_exists($key, $fields))) {
            throw new ValidationException(['content' => "字段 $key 含注释，请直接编辑该字段以保留注释。"]);
        }
        if (!array_key_exists($key, $fields)) return $tail;
        if ($suffix) return $key.': '.Yaml::dump($new, 0).$suffix.$newline.$tail;
        return self::dump([$key => $new], $newline).$tail;
    }

    private static function dump(array $fields, string $newline): string
    {
        return str_replace("\n", $newline, Yaml::dump($fields, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    }

    private static function header(array $fields): string
    {
        $yaml = Yaml::dump($fields, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        return "---\n".rtrim($yaml, "\r\n")."\n---\n";
    }
}

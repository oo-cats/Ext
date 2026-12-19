<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Templates;

/** Per-request intent. Neither author IDs nor eligibility are accepted from this option. */
final readonly class AutoByline
{
    public const FIELDS = ['autoByline', 'templateDigest', 'conflictDraft'];

    public function __construct(public bool $enabled, public ?string $template = null, public ?string $reason = null) {}

    public static function forDraft(array $input, User $actor, Templates $templates, ?array $newTags,
        bool $recovering = false, bool $preview = false): ?self
    {
        $enabled = array_key_exists('autoByline', $input) && Input::flag($input['autoByline'], 'autoByline');
        $conflict = array_key_exists('conflictDraft', $input) && Input::flag($input['conflictDraft'], 'conflictDraft');
        $digest = $input['templateDigest'] ?? null;
        if ($digest !== null && (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest))) {
            Input::bad('templateDigest');
        }
        if (!$preview && !$enabled) return null;
        if ($recovering || $conflict) return new self(false, reason: '历史起草或合并稿不自动署名');
        // Published entries and open candidates always have their own authoritative baseline.
        if ($newTags === null || ($digest === null && array_key_exists('templateDigest', $input))) {
            return new self($enabled);
        }
        if ($digest !== null && $newTags) {
            $current = $templates->effective($actor, $newTags);
            if ($digest === ($current['templateDigest'] ?? null)) {
                return new self($enabled, str_replace(["\r\n", "\r"], "\n", $current['source']));
            }
        }
        return new self(false, reason: '无法核对初始内容，本稿暂不自动署名');
    }

    /** Compare visible prose only. The original source hash still governs identity and consent. */
    public static function prose(\DOMElement $node): ?string
    {
        if ($node->tagName !== 'p') return null;
        $text = self::text($node);
        $text = preg_replace('~\[\[[^\[\]\n]+\]\]|\{\{[^{}\n]+\}\}|^:::[^\n]*$~mu', '', $text);
        if (!preg_match('/[\p{L}\p{N}]/u', $text)) return null;
        return hash('sha256', preg_replace('/[\s\p{Z}]+/u', '', $text));
    }

    private static function text(\DOMNode $node): string
    {
        $value = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $value .= $child->data;
            } elseif ($child instanceof \DOMElement && !in_array($child->tagName, ['code', 'pre', 'img'], true)
                && !preg_match('/\b(?:ExtCite|ExtDoc-reference|ExtMusic-ref|ExtAttachment)\b/', $child->getAttribute('class'))) {
                $value .= self::text($child);
            }
        }
        return $value;
    }
}

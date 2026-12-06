<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\User\User;
use DOMDocument;
use DOMXPath;
use Local\Ext\Common\ApiError;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Renderer;
use s9e\TextFormatter\Utils;

final readonly class ArchiveMarkup
{
    private const TAG = 'EXTCANVASARCHIVE';

    public function __construct(private Board $boards, private Periods $periods) {}

    public static function configure(Configurator $config): void
    {
        $tag = $config->Preg->replace(
            '~^[ \t]{0,3}\[\[canvas:archive:(?<board>[1-9][0-9]{0,18}):(?<period>[1-9][0-9]{0,18})\]\][ \t]*$~m',
            '<xsl:choose><xsl:when test="ancestor::QUOTE"><xsl:value-of select="."/></xsl:when>'
            .'<xsl:when test="@post"><div class="ExtCanvas-archiveEmbed" data-board="{@board}" data-period="{@period}" data-post="{@post}">画板归档</div></xsl:when>'
            .'<xsl:otherwise><div class="ExtCanvas-archiveEmbed-preview">发布后展示历史画板</div></xsl:otherwise></xsl:choose>',
            self::TAG
        );
        $tag->attributes->add('post')->required = false;
        $tag->rules->breakParagraph();
    }

    public static function render(Renderer $renderer, mixed $context, string $xml): string
    {
        if (!$context instanceof CommentPost || !$context->exists || !str_contains($xml, '<'.self::TAG)) {
            return $xml;
        }

        return Utils::replaceAttributes($xml, self::TAG, static function (array $attributes) use ($context): array {
            return [...$attributes, 'post' => (string) $context->id];
        });
    }

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            $content = $context->body()['data']['attributes']['content'] ?? null;
            if (!is_string($content) || !str_contains($content, '[[canvas:archive:') || $this->boards->db->transactionLevel() > 0) {
                return $native->process($context);
            }

            return $this->boards->db->transaction(fn () => $native->process($context), 3);
        });
    }

    public function validate(Saving $event): void
    {
        $post = $event->post;
        if (!$post instanceof CommentPost || !$post->isDirty('content')) {
            return;
        }
        $wanted = self::references($post->parsed_content);
        if (!$wanted) {
            return;
        }

        $previous = $post->exists ? $this->boards->db->table('posts')->where('id', $post->getKey())->lockForUpdate()->value('content') : null;
        $prior = self::references($previous);
        foreach ($wanted as $key => $count) {
            if ($count <= ($prior[$key] ?? 0)) {
                continue;
            }
            $event->actor->assertAdmin();
            [$boardId, $periodId] = explode(':', $key, 2);
            try {
                $board = $this->boards->get($boardId, $event->actor);
                if ($this->periods->period($board, $periodId)->closed_at !== null) {
                    continue;
                }
            } catch (ApiError) {
                // The post field reports the same error for any unavailable version.
            }
            throw new ValidationException(['content' => '请选择已归档的画板版本。']);
        }
    }

    public function assertPostAccess(User $actor, string $postId, string $boardId, string $periodId): void
    {
        $post = Post::query()->whereVisibleTo($actor)->whereNull('posts.hidden_at')
            ->whereRelation('discussion', 'discussions.hidden_at', null)->find($postId, ['posts.id', 'posts.type', 'posts.content']);
        if (!$post instanceof CommentPost || !isset(self::references($post->parsed_content)[$boardId.':'.$periodId])) {
            throw new ApiError('period_unavailable', 404);
        }
    }

    public static function references(?string $xml): array
    {
        if ($xml === null || !str_contains($xml, '<'.self::TAG)) {
            return [];
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            return [];
        }
        $result = [];
        foreach ((new DOMXPath($document))->query('//'.self::TAG.'[not(ancestor::QUOTE)]') as $element) {
            $key = $element->getAttribute('board').':'.$element->getAttribute('period');
            $result[$key] = ($result[$key] ?? 0) + 1;
        }

        return $result;
    }
}

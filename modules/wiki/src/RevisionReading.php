<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Formatter\Formatter;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Local\Ext\Common\ApiError;

/** Only called with a server-loaded, authorized revision. Reading never requires draft/edit privileges. */
final readonly class RevisionReading
{
    public function __construct(private Formatter $formatter, private WikiTags $tags, private Registry $registry,
        private UrlGenerator $urls) {}

    public function render(User $actor, array $snapshot): array
    {
        $wiki = !ArticleDocument::matches($snapshot);
        $body = Metadata::body($snapshot['content'], $wiki);
        $html = $this->formatter->render($this->formatter->parse($body, null, $actor));
        $paragraphs = [];
        foreach ($snapshot['paragraphs'] as $row) {
            $paragraphs[$row['id']] = ['kind'=>$row['kind'], 'hash'=>$row['renderHash']];
        }
        try {
            $html = Bylines::decorate($html, $paragraphs);
        } catch (ApiError $error) {
            if ($error->reason !== 'wiki_paragraph_layout_changed') throw $error;
            // Never attach a name to the wrong paragraph after formatter output has changed.
            $paragraphs = [];
        }
        $reading = ['html'=>$html, 'anchored'=>(bool) $paragraphs];
        if (!$wiki) return $reading;
        try {
            $reading['fields'] = $this->fields($actor, $snapshot);
        } catch (ApiError) {
            // An unavailable historical type or field cannot be replaced with today's metadata.
            $reading['fields'] = null;
        }
        return $reading;
    }

    private function fields(User $actor, array $snapshot): ?array
    {
        if (!isset($snapshot['documentVersion'])) return null;
        $version = $snapshot['documentVersion'];
        $type = $this->registry->find('types', WikiDocument::TYPE, $version)['definition'] ?? null;
        if (!$type) return null;
        $categories = $this->tags->directory($actor)['items'];
        $category = null;
        $tagsById = array_fill_keys($snapshot['tagIds'], true);
        foreach ($categories as $item) {
            if (isset($tagsById[$item['id']])) {
                $category = $item;
                break;
            }
        }
        $values = Metadata::read($snapshot['content']) ?? [];
        $tags = KeywordTags::read($values);
        $fields = Preview::fields($values, $type, $snapshot['content'], $tags);
        $id = Metadata::image($values);
        // The attachment controller checks current access, including revision references.
        $image = $id ? ['src'=>$this->urls->to('api')->path('ext/attachments/images/'.$id)] : null;
        $related = [];
        if (str_contains($snapshot['content'], '{{related}}') && ($ids = Metadata::related($values))) {
            $visible = WikiPost::browsableDiscussions($actor)->whereIntegerInRaw('discussions.id', $ids)
                ->pluck('discussions.title', 'discussions.id');
            foreach ($ids as $target) if (isset($visible[$target])) $related[] = ['id'=>(string) $target, 'title'=>$visible[$target]];
        }
        return [
            'infobox'=>CoreComponent::info($snapshot['title'], $category, $type, $fields, $image),
            'image'=>$image, 'tags'=>$tags, 'related'=>['items'=>$related],
            'linked'=>Bibliography::links(Bibliography::targets($snapshot['title'], $fields, $type), $snapshot['fieldCitations'] ?? []),
        ];
    }
}

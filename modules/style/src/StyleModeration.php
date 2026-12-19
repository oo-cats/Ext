<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Shop\BundleProduct;

final readonly class StyleModeration
{
    public function __construct(private ConnectionInterface $db) {}

    public function read(string $id, bool $lock): array
    {
        $query = $this->db->table('ext_style_versions')->where('id', Input::id($id, 'id'));
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['style_id', 'presentation', 'enabled', 'moderation_revision'])
            ?? throw new ApiError('target_not_found', 404);
        $author = $this->db->table('ext_styles')->where('id', $row->style_id)->value('author_id');

        return ['version' => (string) $row->moderation_revision, 'hidden' => !$row->enabled,
            'ownerId' => $author === null ? null : (string) $author, 'label' => Input::decode($row->presentation)['name']];
    }

    public function allowOwnedReferences(\Illuminate\Database\Query\Builder $refs, int $owner): void
    {
        $designs = $this->db->table('ext_styles')->where('author_id', $owner)->select('id');
        $versions = $this->db->table('ext_style_versions')->whereIn('style_id', $designs)->select('id');
        $refs->orWhere(static fn ($q) => $q->where('scope', 'style-draft')->whereIn('subject_id', $designs))
            ->orWhere(static fn ($q) => $q->where('scope', 'style-version')->whereIn('subject_id', $versions));
    }

    public function designsForVersions(array $ids, int $owner): array
    {
        return $ids === [] ? [] : $this->db->table('ext_style_versions')->whereIn('id', $ids)
            ->whereIn('style_id', $this->db->table('ext_styles')->where('author_id', $owner)->select('id'))
            ->pluck('style_id', 'id')->all();
    }

    /** Potentially affected references, not a count of impressions or currently valid licenses. */
    public function usage(string $id): array
    {
        $products = $this->db->table('ext_shop_products')->whereIn('type_key', [StyleProduct::TYPE, PostThemeProduct::TYPE])
            ->where('details->config->styleVersionId', $id)->pluck('id')->map(static fn ($id) => (string) $id)->all();
        $bundles = $products === [] ? 0 : $this->db->table('ext_shop_products')->where('type_key', BundleProduct::TYPE)
            ->whereRaw("JSON_OVERLAPS(JSON_EXTRACT(details, '$.config.productIds'), ?)", [Input::json($products)])->count();
        $authors = $this->db->table('ext_post_theme_choices')->where('style_version_id', $id)->select('user_id');

        return ['profiles' => $this->db->table('ext_profiles')
                ->whereRaw("JSON_CONTAINS(publication, ?, '$.cards')", [Input::json(['styleVersionId' => $id])])->count(),
            'posts' => $this->db->table('posts')->where('type', 'comment')->whereIn('user_id', $authors)->count(),
            'products' => count($products) + $bundles];
    }

    public function change(string $id, bool $hidden): void
    {
        $this->db->table('ext_style_versions')->where('id', $id)
            ->increment('moderation_revision', 1, ['enabled' => !$hidden]);
    }
}

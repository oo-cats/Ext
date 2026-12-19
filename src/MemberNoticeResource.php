<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Api\Resource\AbstractDatabaseResource;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context;

/** @extends AbstractDatabaseResource<MemberNotice> */
final class MemberNoticeResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'ext-member-notices';
    }

    public function model(): string
    {
        return MemberNotice::class;
    }

    public function endpoints(): array
    {
        return [];
    }

    public function fields(): array
    {
        return [];
    }

    public function scope(Builder $query, Context $context): void
    {
        $query->where('user_id', $context->getActor()->id)->whereVisibleTo($context->getActor());
    }
}

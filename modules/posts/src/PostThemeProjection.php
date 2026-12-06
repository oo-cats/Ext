<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Closure;
use Flarum\Api\Context;
use Flarum\Api\Schema\Attribute;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Posts\Documents\Types;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

final class PostThemeProjection
{
    /** @var WeakMap<object, PostThemeBatch> */
    private WeakMap $batches;

    public function __construct(private readonly PostThemeChoices $choices, private readonly Types $types,
        private readonly LoggerInterface $log)
    {
        $this->batches = new WeakMap();
    }

    public function __invoke(): array
    {
        return [
            Attribute::make('extPostTheme')->nullable()->get($this->value(...)),
            Attribute::make('extPostThemeCheckedAt')->nullable()->get(fn (Post $post, Context $context) =>
                $context->serializer ? $this->batch($context)->checkedAt : null),
        ];
    }

    private function batch(Context $context): PostThemeBatch
    {
        return $this->batches[$context->serializer] ??= new PostThemeBatch((int) (microtime(true) * 1_000_000));
    }

    public function value(Post $post, Context $context): Closure|null
    {
        if (!$post instanceof CommentPost || !$post->user_id || $post->hidden_at !== null
            || !$context->serializer || !$this->choices->enabled()) {
            return null;
        }
        $id = (int) $post->id;
        $batch = $this->batch($context);
        if (!array_key_exists($id, $batch->resolved)) {
            $batch->pending[$id] = (int) $post->user_id;
        }

        // Let the serializer visit included posts before resolving the shared batch.
        return fn () => fn () => $this->resolve($batch, $context->getActor(), $id);
    }

    private function resolve(PostThemeBatch $batch, User $viewer, int $id): ?array
    {
        if ($batch->pending !== []) {
            $posts = $batch->pending;
            $batch->pending = [];
            $results = array_fill_keys(array_keys($posts), null);
            try {
                $results = $this->project($viewer, $posts) + $results;
            } catch (Throwable $error) {
                $this->log->warning('Could not resolve post themes.', ['exception' => $error]);
            }
            $batch->resolved += $results;
        }

        return $batch->resolved[$id] ?? null;
    }

    /** @param array<int, int> $posts Post ID to author ID */
    private function project(User $viewer, array $posts): array
    {
        $choices = $this->choices->choices(array_unique(array_values($posts)));
        if ($choices === []) {
            return [];
        }
        $candidates = array_filter($posts, static fn (int $author) => isset($choices[$author]));
        $visible = Post::query()->whereVisibleTo($viewer)->whereIntegerInRaw('posts.id', array_keys($candidates))
            ->join('discussions as theme_discussions', 'theme_discussions.id', '=', 'posts.discussion_id')
            ->whereNull('posts.hidden_at')->where('posts.type', 'comment')
            ->whereNotNull('theme_discussions.first_post_id')->toBase()->where(static fn (Builder $rule) => $rule
                ->whereColumn('theme_discussions.first_post_id', '<>', 'posts.id')
                ->orWhereNull('theme_discussions.ext_document_type')->orWhere('theme_discussions.ext_document_type', '<>', 'wiki'))
            ->get(['posts.id', 'posts.user_id', 'theme_discussions.first_post_id', 'theme_discussions.ext_document_type']);
        $firstPostTypes = $authors = $variantTypes = $variantsByVersion = [];
        foreach ($visible as $post) {
            $authors[$post->user_id] = true;
            $type = $post->ext_document_type;
            if ($post->id != $post->first_post_id || $type === null || !PostThemeTarget::supportsVariant($type)) {
                continue;
            }
            $variantTypes[$type] ??= $this->types->type($type) !== null;
            if ($variantTypes[$type]) {
                $firstPostTypes[$post->id] = $type;
                $variantsByVersion[$choices[$post->user_id]][$type] = true;
            }
        }
        $active = $this->choices->resolve(array_intersect_key($choices, $authors), $variantsByVersion);
        $output = [];
        foreach ($visible as $post) {
            $style = $active[$post->user_id] ?? null;
            if ($style === null) {
                continue;
            }
            $variant = $firstPostTypes[$post->id] ?? null;
            if ($variant !== null && isset($style['variants'][$variant])) {
                $style['variant'] = $variant;
                $style['layers'] = $style['variants'][$variant]['layers'];
            }
            unset($style['variants']);
            $output[$post->id] = $style;
        }

        return $output;
    }
}

/** Holds the posts of one native JSON:API document. */
final class PostThemeBatch
{
    public array $pending = [];
    public array $resolved = [];

    public function __construct(public readonly int $checkedAt) {}
}

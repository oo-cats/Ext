<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** A site preset is a sparse set of portable settings. Only concrete defaults go into a catalogue revision. */
final readonly class PublicationPresets
{
    private const TABLE = 'ext_wiki_publication_presets';
    private const STYLE = [
        'accent', 'paper', 'titleColor', 'shade', 'titleSize', 'align',
        'font', 'size', 'heading', 'leading', 'margin', 'depth', 'header', 'pages',
    ];

    public function __construct(private ConnectionInterface $db, private PdfTemplates $templates) {}

    private static function policy(array $input): array
    {
        return [
            'unit' => Input::option($input['unit'] ?? 'manual', 'unit', ['manual','day','week','month']),
            'every' => Input::integer($input['every'] ?? 1, 'every', 1, 365),
            'target' => Input::option($input['target'] ?? 'reuse', 'target', ['reuse','new']),
            'approval' => Input::option($input['approval'] ?? 'manual', 'approval', ['manual','auto']),
        ];
    }

    /** A new manuscript in the same catalogue may still use its tag rules and dynamic cover. */
    public static function defaults(array $selection, array $policy = []): array
    {
        foreach ($selection['chapters'] as &$section) {
            $section['entries'] = [];
            unset($section['replies']);
            if (isset($section['rule'])) $section['rule']['exclude'] = [];
        }
        unset($section);
        if (($selection['cover']['source'] ?? '') === 'asset') unset($selection['cover']);
        $selection['introduction'] = '';
        return ['selection' => $selection, 'policy' => self::policy($policy)];
    }

    /** Called inside the creation receipt transaction. An unbound rule must never become an all-site rule. */
    public function initial(User $actor, string $title, array $body): array
    {
        $settings = [];
        if (array_key_exists('preset', $body)) {
            $preset = Input::object($body['preset'], 'preset');
            Input::fields($preset, ['key','version'], ['key','version']);
            $key = self::key($preset['key'], 'preset/key');
            $version = Input::integer($preset['version'], 'preset/version');
            $settings = $this->get($key, $version)['settings'];
        }

        $selection = ($settings['structure'] ?? []) + ($settings['layout'] ?? []) + [
            'web' => 'reader', 'template' => 'v1',
            'chapters' => [['id' => 'main', 'title' => '正文']],
        ];
        $selection['title'] = $title;
        // A chapter key can be "0", which JSON decoding converts to a numeric array key.
        $bindings = $body['tagBindings'] ?? [];
        if (!is_array($bindings)) Input::bad('tagBindings');
        $tags = [];
        foreach ($selection['chapters'] as &$chapter) {
            $chapter['entries'] = [];
            unset($chapter['replies']);
            if (empty($chapter['rule']['requiresTags'])) continue;
            $id = $chapter['id'];
            $ids = $bindings[$id] ?? [];
            unset($bindings[$id]);
            if ($ids === []) {
                unset($chapter['rule']);
                continue;
            }
            unset($chapter['rule']['requiresTags']);
            $chapter['rule']['tagIds'] = Input::ids($ids, 'tagBindings/'.$id, 50);
            foreach ($chapter['rule']['tagIds'] as $tag) $tags[$tag] = true;
        }
        unset($chapter);
        if ($bindings) Input::bad('tagBindings');
        if ($tags && Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', array_keys($tags))->count() !== count($tags)) {
            throw new ApiError('tag_unavailable', 403);
        }
        return ['selection' => BookOutline::normalize($selection), 'policy' => self::policy($settings['policy'] ?? [])];
    }

    private static function structure(array $input): array
    {
        $structure = array_intersect_key($input, array_flip(['chapters','numbering','numberHeadings','numberBlocks']));
        $chapters = Input::list($structure['chapters'] ?? null, 'chapters', ExportPlan::MAX_ENTRIES);
        if (!$chapters) Input::bad('chapters');

        // Delegate tree validation to BookOutline. Never pass real articles, tags or exclusions through to storage.
        $requiresTags = [];
        foreach ($chapters as $i => $raw) {
            $chapter = Input::object($raw, 'chapter');
            $chapter['entries'] = [];
            unset($chapter['displayTags'], $chapter['replies']);
            if (isset($chapter['rule'])) {
                $rule = Input::object($chapter['rule'], 'rule');
                $required = Input::flag($rule['requiresTags'] ?? false, 'requiresTags');
                if ($required || !empty($rule['tagIds'])) $requiresTags[$i] = true;
                if ($required) $rule['tagIds'] = [];
                unset($rule['requiresTags'], $rule['exclude']);
                $chapter['rule'] = $rule;
            }
            $chapters[$i] = $chapter;
        }
        $structure['chapters'] = $chapters;
        $normal = BookOutline::normalize(['title' => '正文'] + $structure);
        foreach ($normal['chapters'] as $i => &$chapter) {
            unset($chapter['entries'], $chapter['rule']['exclude']);
            if (isset($requiresTags[$i])) {
                unset($chapter['rule']['tagIds']);
                $chapter['rule']['requiresTags'] = true;
            }
        }
        unset($chapter);
        return array_intersect_key($normal, $structure);
    }

    private function layout(array $input): array
    {
        $layout = [];
        if (isset($input['web'])) $layout['web'] = Input::option($input['web'], 'web', ['reader','magazine']);
        if (isset($input['template'])) {
            $key = Input::typeKey($input['template'], 'template');
            if (!$this->templates->find('templates', $key)) throw new ApiError('export_template_unavailable', 422);
            $layout['template'] = $key;
        }
        if (isset($input['style'])) {
            $fields = array_intersect_key(Input::object($input['style'], 'style'), array_flip(self::STYLE));
            if ($fields) $layout['style'] = array_intersect_key(PdfTemplates::style($fields), $fields);
        }
        if (!$layout) Input::bad('layout');
        return $layout;
    }

    private function portable(array $input): array
    {
        Input::fields($input, ['structure','layout','policy']);
        $settings = [];
        if (isset($input['structure'])) $settings['structure'] = self::structure(Input::object($input['structure'], 'structure'));
        if (isset($input['layout'])) $settings['layout'] = $this->layout(Input::object($input['layout'], 'layout'));
        if (isset($input['policy'])) {
            $policy = Input::object($input['policy'], 'policy');
            $settings['policy'] = array_intersect_key(self::policy($policy), $policy);
            if (!$settings['policy']) Input::bad('policy');
        }
        if (!$settings) Input::bad('settings');
        return $settings;
    }

    private static function key(mixed $key, string $field): string
    {
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) Input::bad($field);
        return $key;
    }

    public function listing(mixed $before): array
    {
        $query = $this->db->table(self::TABLE);
        if ($before !== null) $query->where('key', '<', self::key($before, 'before'));
        $items = $query->orderByDesc('key')->limit(25)->get(['key','title','version'])->all();
        $next = count($items) > 24 ? $items[23]->key : null;
        return ['items' => array_slice($items, 0, 24), 'next' => $next];
    }

    public function get(string $key, ?int $expectedVersion = null): array
    {
        $query = $this->db->table(self::TABLE)->where('key', $key);
        if ($expectedVersion !== null) $query->sharedLock();
        $row = $query->first() ?? throw new ApiError('preset_missing', 404);
        if ($expectedVersion !== null && $expectedVersion !== (int) $row->version) throw new ApiError('preset_conflict');
        return ['key' => $key, 'title' => $row->title, 'version' => (int) $row->version, 'settings' => Input::decode($row->settings)];
    }

    public function save(?string $key, array $body): array
    {
        $fields = $key === null ? ['title','settings'] : ['title','settings','version'];
        Input::fields($body, $fields, $fields);
        $title = trim(Input::text($body['title'], 'title', 100));
        $settings = $this->portable(Input::object($body['settings'], 'settings'));
        $values = ['title' => $title, 'settings' => Input::json($settings)];
        $table = $this->db->table(self::TABLE);
        if ($key === null) {
            $version = 1;
            $key = bin2hex(random_bytes(16));
            $table->insert(compact('key','version') + $values);
        } else {
            $version = Input::integer($body['version'], 'version');
            if (!$table->where(compact('key','version'))->update(['version' => $version + 1] + $values)) {
                throw new ApiError('preset_conflict');
            }
            ++$version;
        }
        return compact('key','title','version','settings');
    }

    public function remove(string $key, int $version): void
    {
        if (!$this->db->table(self::TABLE)->where(compact('key','version'))->delete()) throw new ApiError('preset_conflict');
    }
}

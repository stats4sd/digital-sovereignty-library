<?php

namespace App\Support\Translation;

use App\Curriculum\Items\ItemRegistry;
use App\Models\Collection;
use App\Models\CurriculumModule;
use App\Models\CurriculumSession;
use App\Models\CurriculumSessionItem;
use App\Models\GlossaryTerm;
use App\Models\Scopes\DraftScope;
use App\Models\SiteContent;
use App\Models\Tag;
use App\Models\TagType;
use App\Models\Trove;
use App\Models\TroveType;
use Gettext\Languages\Language;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Gathers every translatable string of the site into "documents" (one hand-off file each),
 * made of headed sections of {@see Segment}s, for one target locale.
 *
 * Segment ids are the import contract and must stay stable:
 *
 *   ui:<hash>[/n]                         gettext string (n = plural form)
 *   site:<key>                            SiteContent value
 *   module:<key>:<field>                  CurriculumModule field
 *   module:<key>:outcome:<uuid>:<field>   learning outcome statement / in_practice
 *   session:<module key>/<slug>:<field>   CurriculumSession field
 *   item:<uuid>:<config.path|intro>       CurriculumSessionItem leaf
 *   glossary:<id>:<field>, trove:<id>:<field>, collection:<id>:<field>,
 *   trovetype:<id>:label, tagtype:<id>:<field>, tag:<id>:name
 *
 * A rich-text field is split into blocks and each block gets a `#n` suffix.
 */
class SegmentCollector
{
    public const SCOPES = ['interface', 'site', 'course', 'glossary', 'library'];

    /** View file (relative to resources/views, without .blade.php) => where a visitor sees it. */
    private const PAGES = [
        'header' => 'Header and navigation (every page)',
        'footer' => 'Footer (every page)',
        'layouts/app' => 'Page frame (every page)',
        'components/glossary-drawer' => 'Glossary drawer (opens from the header on every page)',
        'home_digital_sovereignty' => 'Home page and course introduction (/home)',
        'get-involved' => 'Get Involved page (/get-involved)',
        'curriculum/index' => 'Curriculum page (/curriculum)',
        'curriculum/partials/map' => 'Curriculum page: learning map',
        'curriculum/partials/toolkit' => 'Curriculum page: sovereign toolkit',
        'curriculum/module' => 'Module page (/curriculum/{module})',
        'curriculum/pillar' => 'Toolkit pillar page (/toolkit/{pillar})',
        'curriculum/session' => 'Session page (/curriculum/{module}/{session})',
        'components/session-outline' => 'Session page: contents outline',
        'components/session-card' => 'Module page: session cards',
        'components/session-label' => 'Session number label',
        'components/curriculum-item' => 'Session page: content blocks',
        'components/curriculum-resource-row' => 'Curriculum resource cards',
        'components/curriculum-preview-banner' => 'Preview banner (editors only)',
        'livewire/browse-all' => 'Library search page (/browse-all)',
        'components/resource-result-card' => 'Library search page: resource card',
        'components/collection-result-card' => 'Library search page: collection card',
        'trove' => 'Resource page (/resources/{resource})',
        'components/video-link' => 'Resource page: video links',
        'livewire/trove-related-troves' => 'Resource page: related resources',
        'livewire/trove-collections' => 'Resource page: collections it belongs to',
        'collection' => 'Collection page (/collections/{collection})',
        'livewire/collection-troves' => 'Collection page: resources list',
        'home' => 'Old template home page (not currently shown on the site)',
    ];

    public function __construct(
        private readonly GettextCatalogue $catalogue,
        private readonly ItemRegistry $items,
    ) {}

    /**
     * @param  list<string>  $scopes
     * @return list<array{slug: string, title: string, sections: list<array{heading: string, segments: list<Segment>}>}>
     */
    public function documents(string $locale, array $scopes = self::SCOPES, bool $withDrafts = false, bool $blank = false): array
    {
        $this->locale = $locale;
        $this->source = (string) config('translation.source_locale', 'en');
        $this->withDrafts = $withDrafts;
        $this->blank = $blank;

        $documents = [];

        foreach ($scopes as $scope) {
            $documents = array_merge($documents, match ($scope) {
                'interface' => [$this->interface()],
                'site' => [$this->siteContent()],
                'course' => $this->course(),
                'glossary' => [$this->glossary()],
                'library' => $this->library(),
            });
        }

        // Drop empty sections and empty documents, and number the files in reading order.
        $numbered = [];

        foreach ($documents as $document) {
            $document['sections'] = array_values(array_filter($document['sections'], fn (array $section) => $section['segments'] !== []));

            if ($document['sections'] !== []) {
                $document['slug'] = sprintf('%02d-%s', count($numbered) + 1, $document['slug']);
                $numbered[] = $document;
            }
        }

        return $numbered;
    }

    /**
     * Every segment of the given scopes keyed by id, for the import side.
     *
     * @param  list<string>  $scopes
     * @return array<string, Segment>
     */
    public function index(string $locale, array $scopes = self::SCOPES): array
    {
        $index = [];

        foreach ($this->documents($locale, $scopes, withDrafts: true) as $document) {
            foreach ($document['sections'] as $section) {
                foreach ($section['segments'] as $segment) {
                    $index[$segment->id] = $segment;
                }
            }
        }

        return $index;
    }

    private string $locale = 'en';

    private string $source = 'en';

    private bool $withDrafts = false;

    private bool $blank = false;

    // ---------------------------------------------------------------------------------
    // Interface strings (gettext)
    // ---------------------------------------------------------------------------------

    private function interface(): array
    {
        $existing = $this->catalogue->load($this->locale);
        $pluralCount = $this->catalogue->pluralCount($existing);

        $sections = [];

        foreach ($this->catalogue->scan() as $string) {
            if (! $string->hasOriginal() || str_starts_with((string) $string->getContext(), 'Extracted from JSON file')) {
                continue;
            }

            $references = array_values(array_unique(array_map(fn (array $reference) => $this->pageFor($reference[0]), $string->getReferences())));
            $heading = $references[0] ?? 'Other';
            $note = count($references) > 1 ? 'Also used in: '.implode('; ', array_slice($references, 1)) : null;

            $saved = $existing->find($string->getContext(), $string->getOriginal());
            $id = GettextCatalogue::idFor($string);

            if (! $string->hasPlural()) {
                $sections[$heading][] = new Segment(
                    $id,
                    $this->placeholderLabel('Interface text', $string->getOriginal()),
                    $string->getOriginal(),
                    $this->blank || ! $saved ? '' : $saved->getTranslation(),
                    note: $note,
                );

                continue;
            }

            $forms = $saved ? array_merge([$saved->getTranslation()], $saved->getPluralTranslations($pluralCount - 1)) : [];

            foreach ($this->pluralForms($pluralCount) as $form => [$singular, $usedFor]) {
                $sections[$heading][] = new Segment(
                    $id.'/'.$form,
                    $this->placeholderLabel(sprintf('Interface text, plural form %d of %d%s', $form + 1, $pluralCount, $usedFor), $string->getOriginal()),
                    $singular ? $string->getOriginal() : $string->getPlural(),
                    $this->blank ? '' : (string) ($forms[$form] ?? ''),
                    note: $note,
                );
            }
        }

        return [
            'slug' => 'interface',
            'title' => 'Website interface (buttons, labels, messages)',
            'sections' => $this->sections($sections),
        ];
    }

    /**
     * For each plural form of the target locale: whether the English singular is the closest
     * source, and the numbers the form is used for (from CLDR, when it agrees with the
     * catalogue's own form count).
     *
     * @return list<array{0: bool, 1: string}>
     */
    private function pluralForms(int $count): array
    {
        try {
            $categories = Language::getById($this->locale)?->categories ?? [];
        } catch (\Throwable) {
            $categories = [];
        }

        $forms = [];

        for ($form = 0; $form < $count; $form++) {
            $forms[] = count($categories) === $count
                ? [$categories[$form]->id === 'one', ', used for the numbers '.$categories[$form]->examples]
                : [$form === 0, ''];
        }

        return $forms;
    }

    private function pageFor(string $file): string
    {
        $view = preg_replace('/\.blade\.php$/', '', Str::after(str_replace('\\', '/', $file), 'resources/views/'));

        if (isset(self::PAGES[$view])) {
            return self::PAGES[$view];
        }

        if (str_starts_with($view, 'curriculum/items/')) {
            return 'Session page: '.str_replace('_', ' ', ltrim(basename($view), '_')).' block';
        }

        return $file;
    }

    private function placeholderLabel(string $label, string $text): string
    {
        return preg_match('/%(\d+\$)?[sd]|:[a-z_]+\b/', $text)
            ? $label.' (keep the %d / %s / :name placeholders exactly as they are)'
            : $label;
    }

    // ---------------------------------------------------------------------------------
    // Site content (admin-editable CMS strings)
    // ---------------------------------------------------------------------------------

    private function siteContent(): array
    {
        $segments = [];

        foreach (SiteContent::query()->orderBy('key')->get() as $content) {
            $where = match (true) {
                str_starts_with($content->key, 'library_') => 'Library search page (/browse-all), ',
                str_starts_with($content->key, 'home_') => 'Old template home page (not currently shown), ',
                str_starts_with($content->key, 'footer_') => 'Footer (every page), ',
                default => '',
            };

            array_push($segments, ...$this->field($content, 'value', 'site:'.$content->key, $where.Str::lower(Str::headline($content->key))));
        }

        return [
            'slug' => 'site-content',
            'title' => 'Site content (headings and introductions edited in the admin panel)',
            'sections' => [['heading' => 'Site content', 'segments' => $segments]],
        ];
    }

    // ---------------------------------------------------------------------------------
    // Course: modules, learning outcomes, sessions and their content blocks
    // ---------------------------------------------------------------------------------

    private function course(): array
    {
        $modules = CurriculumModule::query()
            ->withoutGlobalScope(DraftScope::class)
            ->get()
            ->reject(fn (CurriculumModule $module) => $this->hidden($module));

        $overview = ['slug' => 'course-introduction-and-toolkit', 'title' => 'Course: introduction and toolkit pillars', 'sections' => []];
        $documents = [];

        $order = [CurriculumModule::SECTION_INTRO => 0, CurriculumModule::SECTION_MAP => 1, CurriculumModule::SECTION_TOOLKIT => 2];

        foreach ($modules->sortBy(fn (CurriculumModule $module) => [$order[$module->section] ?? 9, $module->number ?? 999, $module->id]) as $module) {
            $name = $this->sourceValue($module, 'title') ?: $module->key;

            if (! $module->isMapModule()) {
                $overview['sections'][] = ['heading' => $name, 'segments' => $this->moduleSegments($module)];

                continue;
            }

            $sections = [['heading' => 'Module overview', 'segments' => $this->moduleSegments($module)]];

            $sessions = $module->sessions()->withoutGlobalScope(DraftScope::class)->get()
                ->reject(fn (CurriculumSession $session) => $this->hidden($session))
                ->values();

            foreach ($sessions as $position => $session) {
                $sections[] = [
                    'heading' => sprintf('Session %d: %s', $position + 1, $this->sourceValue($session, 'title') ?: $session->slug),
                    'segments' => $this->sessionSegments($module, $session),
                ];
            }

            $documents[] = [
                'slug' => sprintf('course-module-%s-%s', $module->number ?? 'x', $module->key),
                'title' => sprintf('Course module %s: %s', $module->number ?? '', $name),
                'sections' => $sections,
            ];
        }

        return [$overview, ...$documents];
    }

    /** @return list<Segment> */
    private function moduleSegments(CurriculumModule $module): array
    {
        $base = 'module:'.$module->key;
        $segments = [];

        foreach (['title', 'subtitle', 'goal', 'description', 'note'] as $field) {
            array_push($segments, ...$this->field($module, $field, "$base:$field", 'Module '.$field));
        }

        foreach (array_values($module->learning_outcomes ?? []) as $position => $outcome) {
            if (! is_array($outcome) || empty($outcome['key'])) {
                continue;
            }

            foreach (['statement' => 'statement', 'in_practice' => 'in practice'] as $field => $name) {
                array_push($segments, ...$this->value(
                    "$base:outcome:{$outcome['key']}:$field",
                    sprintf('Learning outcome %d, %s', $position + 1, $name),
                    $outcome[$field] ?? null,
                ));
            }
        }

        return $segments;
    }

    /** @return list<Segment> */
    private function sessionSegments(CurriculumModule $module, CurriculumSession $session): array
    {
        $base = "session:{$module->key}/{$session->slug}";
        $segments = [];

        foreach (['title', 'summary', 'description'] as $field) {
            array_push($segments, ...$this->field($session, $field, "$base:$field", 'Session '.$field));
        }

        $items = $session->items()->withoutGlobalScope(DraftScope::class)->get()
            ->reject(fn (CurriculumSessionItem $item) => $this->hidden($item));

        foreach ($items as $item) {
            $type = $item->type instanceof \BackedEnum ? $item->type->value : (string) $item->type;
            $typeLabel = Str::headline($type).' block';

            array_push($segments, ...$this->field($item, 'intro', "item:{$item->key}:intro", $typeLabel.', introduction'));

            if (! $this->items->has($type)) {
                continue;
            }

            foreach ($this->items->for($type)->translatableLeaves() as $pattern) {
                foreach ($this->leaves((array) $item->config, explode('.', $pattern)) as $path => $value) {
                    array_push($segments, ...$this->value(
                        "item:{$item->key}:$path",
                        $typeLabel.', '.$this->pathLabel($path),
                        $value,
                    ));
                }
            }
        }

        return $segments;
    }

    /**
     * Expands a translatable-leaf pattern (`items.*.options.*.text`) over a config array.
     *
     * @param  list<string>  $parts
     * @return array<string, mixed> concrete dot path => locale dictionary
     */
    private function leaves(mixed $data, array $parts, string $prefix = ''): array
    {
        if ($parts === []) {
            return is_array($data) ? [$prefix => $data] : [];
        }

        if (! is_array($data)) {
            return [];
        }

        $part = array_shift($parts);
        $found = [];

        foreach ($part === '*' ? array_keys($data) : [$part] as $key) {
            if (array_key_exists($key, $data)) {
                $found += $this->leaves($data[$key], $parts, $prefix === '' ? (string) $key : "$prefix.$key");
            }
        }

        return $found;
    }

    private function pathLabel(string $path): string
    {
        return implode(' › ', array_map(
            fn (string $part) => ctype_digit($part) ? '#'.((int) $part + 1) : Str::lower(Str::headline($part)),
            explode('.', $path),
        ));
    }

    // ---------------------------------------------------------------------------------
    // Glossary and library
    // ---------------------------------------------------------------------------------

    private function glossary(): array
    {
        $segments = [];

        foreach (GlossaryTerm::query()->orderBy('id')->get() as $term) {
            array_push($segments, ...$this->field($term, 'term', "glossary:{$term->id}:term", 'Glossary term'));
            array_push($segments, ...$this->field($term, 'definition', "glossary:{$term->id}:definition", 'Definition of "'.$this->sourceValue($term, 'term').'"'));
        }

        return [
            'slug' => 'glossary',
            'title' => 'Glossary',
            'sections' => [['heading' => 'Glossary terms and definitions', 'segments' => $segments]],
        ];
    }

    private function library(): array
    {
        $resources = [];

        foreach (Trove::query()->orderBy('id')->get() as $trove) {
            $resources[] = [
                'heading' => $this->sourceValue($trove, 'title') ?: 'Resource '.$trove->id,
                'segments' => [
                    ...$this->field($trove, 'title', "trove:{$trove->id}:title", 'Resource title'),
                    ...$this->field($trove, 'description', "trove:{$trove->id}:description", 'Resource description'),
                ],
            ];
        }

        $taxonomy = [];

        foreach (Collection::query()->orderBy('id')->get() as $collection) {
            $taxonomy[] = [
                'heading' => 'Collection: '.($this->sourceValue($collection, 'title') ?: $collection->id),
                'segments' => [
                    ...$this->field($collection, 'title', "collection:{$collection->id}:title", 'Collection title'),
                    ...$this->field($collection, 'description', "collection:{$collection->id}:description", 'Collection description'),
                ],
            ];
        }

        $types = [];

        foreach (TroveType::query()->orderBy('id')->get() as $type) {
            array_push($types, ...$this->field($type, 'label', "trovetype:{$type->id}:label", 'Resource type'));
        }

        $taxonomy[] = ['heading' => 'Resource types', 'segments' => $types];

        foreach (TagType::query()->orderBy('id')->get() as $tagType) {
            $segments = [
                ...$this->field($tagType, 'label', "tagtype:{$tagType->id}:label", 'Tag group name'),
                ...$this->field($tagType, 'description', "tagtype:{$tagType->id}:description", 'Tag group description'),
            ];

            foreach (Tag::query()->where('tag_type_id', $tagType->id)->orderBy('id')->get() as $tag) {
                array_push($segments, ...$this->field($tag, 'name', "tag:{$tag->id}:name", 'Tag'));
            }

            $taxonomy[] = ['heading' => 'Tags: '.($this->sourceValue($tagType, 'label') ?: $tagType->id), 'segments' => $segments];
        }

        return [
            ['slug' => 'library-resources', 'title' => 'Library: resources (titles and descriptions)', 'sections' => $resources],
            ['slug' => 'library-collections-types-and-tags', 'title' => 'Library: collections, resource types and tags', 'sections' => $taxonomy],
        ];
    }

    // ---------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------

    private function hidden(Model $model): bool
    {
        return ! $this->withDrafts && (bool) ($model->getAttributes()['is_draft'] ?? false);
    }

    private function sourceValue(Model $model, string $field): string
    {
        $value = $model->getTranslation($field, $this->source, false);

        return is_string($value) ? HtmlBlocks::plainText($value) : '';
    }

    /** @return list<Segment> */
    private function field(Model $model, string $field, string $id, string $label): array
    {
        return $this->value($id, $label, $model->getTranslations($field));
    }

    /**
     * Segments for one locale dictionary: one for plain text, one per block for rich text.
     *
     * @return list<Segment>
     */
    private function value(string $id, string $label, mixed $translations): array
    {
        $source = is_array($translations) ? ($translations[$this->source] ?? null) : null;
        $target = is_array($translations) && ! $this->blank ? ($translations[$this->locale] ?? '') : '';

        if (! is_string($source) || trim($source) === '') {
            return [];
        }

        $target = is_string($target) ? $target : '';

        if (! HtmlBlocks::looksLikeHtml($source)) {
            return [new Segment($id, $label, trim($source), trim($target))];
        }

        $blocks = HtmlBlocks::split($source);
        $translated = HtmlBlocks::split($target);
        $aligned = count($blocks) === count($translated);
        $note = ! $aligned && $translated !== []
            ? 'An existing translation is laid out differently from the English and is not shown.'
            : null;

        $segments = [];

        foreach ($blocks as $index => $block) {
            $segments[] = new Segment(
                $id.'#'.($index + 1),
                sprintf('%s, %s %d of %d', $label, HtmlBlocks::kindLabel($block['kind']), $index + 1, count($blocks)),
                $block['html'],
                $aligned ? $translated[$index]['html'] : '',
                html: true,
                note: $index === 0 ? $note : null,
            );
        }

        return $segments;
    }

    /**
     * @param  array<string, list<Segment>>  $grouped
     * @return list<array{heading: string, segments: list<Segment>}>
     */
    private function sections(array $grouped): array
    {
        $order = array_flip(array_values(self::PAGES));

        uksort($grouped, fn (string $a, string $b) => ($order[$a] ?? 500) <=> ($order[$b] ?? 500) ?: strcmp($a, $b));

        $sections = [];

        foreach ($grouped as $heading => $segments) {
            $sections[] = ['heading' => $heading, 'segments' => $segments];
        }

        return $sections;
    }
}

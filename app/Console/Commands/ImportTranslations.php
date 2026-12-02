<?php

namespace App\Console\Commands;

use App\Models\SiteContent;
use App\Support\Translation\DocxReader;
use App\Support\Translation\GettextCatalogue;
use App\Support\Translation\Segment;
use App\Support\Translation\SegmentCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Brings translated hand-off files (written by translations:export) back into the site.
 *
 *   php artisan translations:import storage/app/translation-import --dry-run
 *   php artisan translations:import fr-01-interface.docx
 *
 * Applies interface strings (to lang/gettext/<locale>/app.po + the compiled app.mo, which
 * are committed to git) and site content (to the database). Course, glossary and library
 * rows are recognised and counted but not written yet: see docs/translation/README.md.
 *
 * A row is only applied when its English still matches the site's current English, so a
 * file translated against an old version of a text can never overwrite a newer one.
 */
class ImportTranslations extends Command
{
    private const APPLIED_SCHEMES = ['ui', 'site'];

    protected $signature = 'translations:import
        {path : A translated .docx file, or a directory of them}
        {--locale= : Target locale, when the file no longer carries its "meta:locale" row}
        {--dry-run : Report what would change without writing anything}
        {--force : Also apply rows whose English has changed on the site since the export}';

    protected $description = 'Import translated Word files produced by translations:export.';

    /** @var array<string, array<string, Segment>> */
    private array $indexes = [];

    public function handle(DocxReader $reader, SegmentCollector $collector, GettextCatalogue $catalogue): int
    {
        $path = $this->argument('path');

        $files = File::isDirectory($path)
            ? array_values(array_map(fn ($file) => $file->getPathname(), array_filter(
                File::allFiles($path),
                fn ($file) => strtolower($file->getExtension()) === 'docx' && ! str_starts_with($file->getFilename(), '~$'),
            )))
            : [$path];

        if ($files === [] || ! File::exists($files[0])) {
            $this->error("No .docx files found at $path.");

            return self::FAILURE;
        }

        sort($files);

        $source = (string) config('translation.source_locale', 'en');
        $targets = array_diff(array_keys(config('branding.locales', [])), [$source]);

        $updates = []; // locale => scheme => id => translation
        $summary = [];
        $problems = [];

        foreach ($files as $file) {
            try {
                $data = $reader->read($file);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $locale = $this->option('locale') ?: ($data['meta']['locale'] ?? null);

            if (! $locale || ! in_array($locale, $targets, true)) {
                $this->error(sprintf(
                    '%s: %s. Pass --locale with one of: %s.',
                    basename($file),
                    $locale ? "\"$locale\" is not a configured target language" : 'cannot tell which language this file is',
                    implode(', ', $targets),
                ));

                return self::FAILURE;
            }

            $index = $this->indexes[$locale] ??= $collector->index($locale, ['interface', 'site']);
            $tally = ['update' => 0, 'unchanged' => 0, 'empty' => 0, 'source changed' => 0, 'invalid' => 0, 'unknown' => 0, 'not imported yet' => 0];

            foreach ($data['rows'] as $id => $row) {
                $scheme = strstr($id, ':', true);

                if (! in_array($scheme, self::APPLIED_SCHEMES, true)) {
                    $tally['not imported yet']++;

                    continue;
                }

                if ($row['target'] === '') {
                    $tally['empty']++;

                    continue;
                }

                $segment = $index[$id] ?? null;

                if ($segment === null) {
                    $tally['unknown']++;
                    $problems[] = [basename($file), $id, 'No longer on the site (text removed or reworded)'];

                    continue;
                }

                if (! $this->option('force') && $this->normalise($segment->sourceText()) !== $this->normalise($row['source'])) {
                    $tally['source changed']++;
                    $problems[] = [basename($file), $id, 'English changed since export; now: '.str($segment->sourceText())->limit(70)];

                    continue;
                }

                if ($error = $this->placeholderError($segment->sourceText(), $row['target'], plural: str_contains($id, '/'))) {
                    $tally['invalid']++;
                    $problems[] = [basename($file), $id, $error];

                    continue;
                }

                if ($this->normalise($segment->targetText()) === $this->normalise($row['target'])) {
                    $tally['unchanged']++;

                    continue;
                }

                $tally['update']++;
                $updates[$locale][$scheme][$id] = $row['target'];
            }

            $summary[] = [basename($file), $locale, ...array_values($tally)];
        }

        $this->table(['File', 'Locale', 'To update', 'Unchanged', 'Empty', 'English changed', 'Invalid', 'Unknown', 'Not imported yet'], $summary);

        if ($problems !== []) {
            $this->warn('Rows that were skipped:');
            $this->table(['File', 'Reference', 'Reason'], $problems);
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        foreach ($updates as $locale => $schemes) {
            if (! empty($schemes['ui'])) {
                $this->applyInterface($catalogue, $locale, $schemes['ui']);
                $this->info(sprintf('%s: %d interface string(s) written to %s (commit this file and its app.mo).', $locale, count($schemes['ui']), str($catalogue->poPath($locale))->after(base_path().DIRECTORY_SEPARATOR)));
            }

            foreach ($schemes['site'] ?? [] as $id => $translation) {
                $content = SiteContent::where('key', substr($id, strlen('site:')))->firstOrFail();
                $content->setTranslation('value', $locale, $translation)->save();
            }

            if (! empty($schemes['site'])) {
                $this->info(sprintf('%s: %d site content value(s) saved to the database.', $locale, count($schemes['site'])));
            }
        }

        if ($updates === []) {
            $this->info('Nothing to update.');
        }

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $translations  segment id (`ui:<hash>` or `ui:<hash>/<form>`) => text */
    private function applyInterface(GettextCatalogue $catalogue, string $locale, array $translations): void
    {
        $saved = $catalogue->load($locale);
        $pluralCount = $catalogue->pluralCount($saved);

        foreach ($catalogue->scan() as $string) {
            $id = GettextCatalogue::idFor($string);

            $forms = array_filter(
                $translations,
                fn (string $key) => $key === $id || str_starts_with($key, $id.'/'),
                ARRAY_FILTER_USE_KEY,
            );

            if ($forms === []) {
                continue;
            }

            $entry = $saved->find($string->getContext(), $string->getOriginal())
                ?: $saved->insert($string->getContext(), $string->getOriginal(), $string->getPlural());

            if (! $string->hasPlural()) {
                $entry->setTranslation($forms[$id]);

                continue;
            }

            $all = array_merge([$entry->getTranslation()], $entry->getPluralTranslations($pluralCount - 1));

            foreach ($forms as $key => $text) {
                $all[(int) substr($key, strlen($id) + 1)] = $text;
            }

            $entry->setPlural($string->getPlural());
            $entry->setTranslation((string) $all[0]);
            $entry->setPluralTranslations(array_slice($all, 1, $pluralCount - 1));
        }

        $catalogue->save($locale, $saved);
    }

    /**
     * A translation with a broken placeholder would crash the page (sprintf) or print a raw
     * `:name`, so such rows are never applied, not even with --force.
     */
    private function placeholderError(string $source, string $target, bool $plural): ?string
    {
        $printf = '/%(?:\d+\$)?[sd]/';

        preg_match_all($printf, $source, $inSource);
        preg_match_all($printf, $target, $inTarget);

        if ($inSource[0] !== []) {
            if ($extra = array_diff($inTarget[0], $inSource[0])) {
                return 'Placeholder not in the English: '.implode(' ', $extra);
            }

            if (str_contains(str_replace('%%', '', preg_replace($printf, '', $target)), '%')) {
                return 'A literal % sign must be written %% in this text';
            }

            // Plural forms for one fixed number ("one session") may legitimately drop the number.
            if (! $plural && ($missing = array_diff($inSource[0], $inTarget[0]))) {
                return 'Missing placeholder: '.implode(' ', $missing);
            }
        }

        preg_match_all('/:[a-z_]+\b/', $source, $named);

        foreach ($named[0] as $placeholder) {
            if (! str_contains($target, $placeholder)) {
                return 'Missing placeholder: '.$placeholder;
            }
        }

        return null;
    }

    private function normalise(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);

        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}

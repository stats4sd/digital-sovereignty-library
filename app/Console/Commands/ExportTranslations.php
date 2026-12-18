<?php

namespace App\Console\Commands;

use App\Support\Translation\DocxWriter;
use App\Support\Translation\Segment;
use App\Support\Translation\SegmentCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Compiles every translatable string of the site (interface strings, site content, course,
 * glossary, library) into Word and plain-text files translators can work in, one folder per
 * language. Run it on the server that holds the content you want translated.
 *
 *   php artisan translations:export
 *   php artisan translations:export --locale=fr --locale=es --scope=interface --scope=site
 *   php artisan translations:export --blank --zip
 *
 * Workflow and file format: docs/translation/README.md
 */
class ExportTranslations extends Command
{
    protected $signature = 'translations:export
        {--locale=* : Target locale(s); default is every configured locale except the source}
        {--scope=* : interface, site, course, glossary, library; default is all}
        {--format=* : docx, txt; default is both}
        {--out= : Output directory; default storage/app/translation-export/<date>}
        {--blank : Leave the translation column empty instead of pre-filling existing translations}
        {--with-drafts : Include draft modules, sessions and content blocks}
        {--zip : Also bundle the output directory into a .zip next to it}';

    protected $description = 'Export all site text as Word/plain-text files for translators.';

    public function handle(SegmentCollector $collector): int
    {
        $source = (string) config('translation.source_locale', 'en');
        $available = config('branding.locales', ['en' => 'English']);

        $locales = $this->option('locale') ?: array_values(array_diff(array_keys($available), [$source]));
        $scopes = $this->option('scope') ?: SegmentCollector::SCOPES;
        $formats = $this->option('format') ?: ['docx', 'txt'];

        if ($unknown = array_diff($scopes, SegmentCollector::SCOPES)) {
            $this->error('Unknown scope: '.implode(', ', $unknown).'. Use: '.implode(', ', SegmentCollector::SCOPES).'.');

            return self::FAILURE;
        }

        if ($unknown = array_diff($formats, ['docx', 'txt'])) {
            $this->error('Unknown format: '.implode(', ', $unknown).'. Use: docx, txt.');

            return self::FAILURE;
        }

        if ($locales === []) {
            $this->error('No target locales: add languages under Site Options, or pass --locale.');

            return self::FAILURE;
        }

        $out = $this->option('out') ?: storage_path('app/translation-export/'.now()->format('Y-m-d'));
        File::ensureDirectoryExists($out);

        $withDrafts = (bool) $this->option('with-drafts');
        $counts = [];
        $pluralForms = [];

        foreach ($locales as $locale) {
            $language = sprintf('%s (%s)', $available[$locale] ?? $locale, $locale);
            $documents = $collector->documents($locale, $scopes, $withDrafts, (bool) $this->option('blank'));

            File::ensureDirectoryExists("$out/$locale");

            foreach ($documents as $document) {
                $base = "$out/$locale/$locale-{$document['slug']}";
                $segments = $this->segments($document);
                $pluralForms[$locale] = max([$pluralForms[$locale] ?? 0, ...array_values($this->pluralGroups($segments))]);

                if (in_array('docx', $formats, true)) {
                    (new DocxWriter($locale, $source, $this->isRtl($locale)))->write(
                        "$base.docx",
                        $document,
                        ['locale' => $locale, 'exported' => now()->toDateString(), 'file' => $document['slug']],
                        $this->instructions(),
                        $language,
                    );
                }

                if (in_array('txt', $formats, true)) {
                    File::put("$base.txt", $this->text($document, $language, $locale));
                }

                $untranslated = array_filter($segments, fn (Segment $segment) => ! $segment->isTranslated());

                $counts[$locale][] = [
                    'locale' => $locale,
                    'file' => "$locale-{$document['slug']}",
                    'segments' => count($segments),
                    'source_words' => $this->words($segments),
                    'untranslated_segments' => count($untranslated),
                    'untranslated_words' => $this->words($untranslated),
                ];
            }

            $this->writeCounts("$out/$locale/word-counts.csv", $counts[$locale] ?? []);
        }

        // Exporting the source locale itself gives every English string exactly once: plural
        // strings in their two English forms, whatever the target languages need.
        $english = $collector->documents($source, $scopes, $withDrafts, blank: true);

        File::put("$out/README.txt", $this->readme($english, $pluralForms));

        $this->summary($counts, $english, $out);

        if ($this->option('zip')) {
            $this->info('Zip: '.$this->zip($out));
        }

        return self::SUCCESS;
    }

    private function isRtl(string $locale): bool
    {
        return in_array(strtolower(preg_split('/[_-]/', $locale)[0]), config('branding.rtl_locales', ['ar', 'he', 'fa', 'ur']), true);
    }

    /** @return list<string> */
    private function instructions(): array
    {
        return [
            'How to use this file: type or correct the translation in the right-hand column. The English column is for reference only.',
            'Please do not edit the grey "Reference" column: the codes there will let us re-import the translations back into the library website. You may leave a row untranslated; empty rows are skipped when the file is imported.',
            'Keep placeholders such as %d, %s, %1$d or :total exactly as they are (they are replaced by numbers or names on the page), and keep bold, italics and links on the equivalent words of your translation.',
            'Long texts are split into one row per paragraph, list item or heading. Please keep one translated paragraph per row and do not merge or split rows.',
        ];
    }

    /**
     * @param  array{title: string, sections: list<array{heading: string, segments: list<Segment>}>}  $document
     */
    private function text(array $document, string $language, string $locale): string
    {
        $lines = [$document['title'], 'English → '.$language, str_repeat('=', 72), ''];

        foreach ($document['sections'] as $section) {
            array_push($lines, '', '## '.$section['heading'], '');

            foreach ($section['segments'] as $segment) {
                $lines[] = "[{$segment->id}] {$segment->label}";
                $lines[] = 'EN: '.str_replace("\n", "\n    ", $segment->sourceText());
                $lines[] = strtoupper($locale).': '.str_replace("\n", "\n    ", $segment->targetText());
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array{sections: list<array{segments: list<Segment>}>}  $document
     * @return list<Segment>
     */
    private function segments(array $document): array
    {
        return array_merge(...array_column($document['sections'], 'segments'));
    }

    /** @param  array<Segment>  $segments */
    private function words(array $segments): int
    {
        return array_sum(array_map(fn (Segment $segment) => $segment->sourceWords(), $segments));
    }

    /**
     * Interface plural strings among the segments (`ui:<hash>/<form>`), with how many plural
     * forms each one was exported in.
     *
     * @param  list<Segment>  $segments
     * @return array<string, int> base id => number of forms
     */
    private function pluralGroups(array $segments): array
    {
        $groups = [];

        foreach ($segments as $segment) {
            if (preg_match('#^(ui:[^/]+)/(\d+)$#', $segment->id, $match)) {
                $groups[$match[1]] = max($groups[$match[1]] ?? 0, (int) $match[2] + 1);
            }
        }

        return $groups;
    }

    /** @param  list<array<string, int|string>>  $rows */
    private function writeCounts(string $path, array $rows): void
    {
        $handle = fopen($path, 'w');
        fputcsv($handle, ['locale', 'file', 'segments', 'source_words', 'untranslated_segments', 'untranslated_words']);

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        fclose($handle);
    }

    /**
     * Prints one row per file, giving the range across languages where the counts differ
     * (only the interface file does, because of plural forms).
     *
     * @param  array<string, list<array<string, int|string>>>  $counts  locale => rows
     * @param  list<array{slug: string, sections: list<array{segments: list<Segment>}>}>  $english
     */
    private function summary(array $counts, array $english, string $out): void
    {
        $byFile = [];
        $totals = [];

        foreach ($counts as $locale => $rows) {
            foreach ($rows as $row) {
                $byFile[substr($row['file'], strlen($locale) + 1)][] = $row;
            }

            $totals[] = ['segments' => array_sum(array_column($rows, 'segments')), 'source_words' => array_sum(array_column($rows, 'source_words'))];
        }

        $this->table(
            ['File', 'Segments', 'English words'],
            array_map(
                fn (string $file, array $rows) => [$file, $this->range(array_column($rows, 'segments')), $this->range(array_column($rows, 'source_words'))],
                array_keys($byFile),
                $byFile,
            ),
        );

        $this->info(sprintf(
            'Total per language: %s segments, %s English words. English source text: %s words. %d language(s) written to %s',
            $this->range(array_column($totals, 'segments')),
            $this->range(array_column($totals, 'source_words')),
            number_format(array_sum(array_map(fn (array $document) => $this->words($this->segments($document)), $english))),
            count($counts),
            $out,
        ));

        if (count(array_unique(array_column($totals, 'segments'))) > 1) {
            $this->line('Counts differ between languages because of plural forms: see README.txt.');
        }
    }

    /** @param  list<int>  $values */
    private function range(array $values): string
    {
        if ($values === []) {
            return '0';
        }

        $lowest = min($values);
        $highest = max($values);

        return $lowest === $highest
            ? number_format($lowest)
            : number_format($lowest).'–'.number_format($highest);
    }

    /**
     * @param  list<array{slug: string, sections: list<array{segments: list<Segment>}>}>  $english
     * @param  array<string, int>  $pluralForms  target locale => plural forms in its export
     */
    private function readme(array $english, array $pluralForms): string
    {
        $files = count($english);
        $englishWords = number_format(array_sum(array_map(fn (array $document) => $this->words($this->segments($document)), $english)));
        $date = now()->toDateString();

        return <<<README
            # README - Digital Sovereignty Library / Curriculum Translation Files

            Content last exported: $date

            This folder contains all the text from the website and current content of the curriculum and library, ready for translation from English into multiple languages. Each target language has a folder containing $files text and $files Word documents. The .txt and .docx files have the same content - we made both so the translators can choose the easiest format to work with.

            We also have 2 versions of the export - one that includes the machine-generated translations, and one that does not. Again - this is so the translators can pick the easiest version to work with for each language.

            The word-counts.csv in each language folder shows the number of segments and words for each of the $files files:

            - locale: the target locale
            - file: the filename
            - segments: the number of segments (paragraphs, snippets, etc.) to translate
            - source_words: number of words in English
            - untranslated_segments: number of segments without a machine translation
            - untranslated_words: number of words without a machine translation

            The number of segments and full count of source words may be slightly different for each language, due to required plural forms for sentences with a number as a variable ("1 module"; "2 modules", etc).

            Total word count in English: $englishWords

            README;
    }

    private function zip(string $out): string
    {
        $path = rtrim($out, '/').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (File::allFiles($out) as $file) {
            $zip->addFile($file->getPathname(), basename($out).'/'.$file->getRelativePathname());
        }

        $zip->close();

        return $path;
    }
}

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

        $counts = [];

        foreach ($locales as $locale) {
            $language = sprintf('%s (%s)', $available[$locale] ?? $locale, $locale);
            $documents = $collector->documents($locale, $scopes, (bool) $this->option('with-drafts'), (bool) $this->option('blank'));

            File::ensureDirectoryExists("$out/$locale");

            foreach ($documents as $document) {
                $base = "$out/$locale/$locale-{$document['slug']}";
                $segments = array_merge(...array_column($document['sections'], 'segments'));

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

                $counts[] = [
                    'locale' => $locale,
                    'file' => "$locale-{$document['slug']}",
                    'segments' => count($segments),
                    'source_words' => array_sum(array_map(fn (Segment $segment) => $segment->sourceWords(), $segments)),
                    'untranslated_segments' => count($untranslated),
                    'untranslated_words' => array_sum(array_map(fn (Segment $segment) => $segment->sourceWords(), $untranslated)),
                ];
            }
        }

        $this->writeCounts($out, $counts);
        File::put("$out/README.txt", implode("\n\n", $this->instructions())."\n");

        // The English volume is the same for every language, so show it once.
        $first = $locales[0];
        $rows = array_values(array_filter($counts, fn (array $row) => $row['locale'] === $first));

        $this->table(
            ['File', 'Segments', 'English words'],
            array_map(fn (array $row) => [substr($row['file'], strlen($first) + 1), $row['segments'], number_format($row['source_words'])], $rows),
        );
        $this->info(sprintf(
            'Total per language: %s segments, %s English words. %d language(s) written to %s',
            number_format(array_sum(array_column($rows, 'segments'))),
            number_format(array_sum(array_column($rows, 'source_words'))),
            count($locales),
            $out,
        ));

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
            'Please do not edit the grey "Reference" column: the small code in it is how each translation finds its way back onto the website. You may leave a row untranslated; empty rows are skipped when the file is imported.',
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

    /** @param  list<array<string, int|string>>  $counts */
    private function writeCounts(string $out, array $counts): void
    {
        $handle = fopen("$out/word-counts.csv", 'w');
        fputcsv($handle, ['locale', 'file', 'segments', 'source_words', 'untranslated_segments', 'untranslated_words']);

        foreach ($counts as $row) {
            fputcsv($handle, $row);
        }

        fclose($handle);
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

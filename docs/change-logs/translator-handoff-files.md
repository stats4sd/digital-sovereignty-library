# Translator hand-off files (export / import)

**Date**: 2026-12-01

Translators asked to work in Word or text files rather than Translation.io. This adds a way
to compile all of the site's text into such files and to bring translations back. Workflow
and file format: [docs/translation/README.md](../translation/README.md). There was no plan
file; the approach was proposed and built in one session.

## Added

- `php artisan translations:export`: one folder per language, one `.docx` + `.txt` per area
  (interface strings, site content, course modules, glossary, library), plus
  `word-counts.csv`. Options: `--locale`, `--scope`, `--format`, `--out`, `--blank`,
  `--with-drafts`, `--zip`.
- `php artisan translations:import <path>`: reads returned `.docx` files. Applies interface
  strings (`lang/gettext/<locale>/app.po` + `app.mo`) and site content (database). Skips rows
  whose English changed since the export (unless `--force`) and rows with broken
  placeholders (always). `--dry-run` reports without writing.
- `app/Support/Translation/`:
  - `SegmentCollector` gathers every translatable string into documents of `Segment`s with
    stable ids;
  - `HtmlBlocks` splits rich text into paragraph-level blocks;
  - `GettextCatalogue` scans `t()` strings and reads/writes the catalogues locally, with no
    Translation.io call;
  - `DocxWriter` / `DocxReader` write and read the Word files with `ZipArchive` only.
- Tests: `tests/Feature/Console/TranslationExportImportTest.php`,
  `tests/Unit/Support/HtmlBlocksTest.php`.

## Translation.io switched off

- `config/translation.php`: API key hard-wired to `null` (`TRANSLATIONIO_KEY` is no longer
  read, and is removed from `.env.example`).
- `App\Console\Commands\TranslationSyncDisabled` takes over the four `translation:*`
  commands of `tio/laravel` and refuses to run, so a sync can never overwrite imported
  catalogues. The package stays installed for `t()` and the `set.locale` middleware.

## Not done

- Importing course, glossary and library rows. They are exported with import-ready ids and
  counted on import as "Not imported yet"; the remaining steps are listed in the README.
- Removing the `tio/laravel` package: it would need app-owned replacements for `t()`, the
  locale middleware, the `.mo` loader and the extractor.
- Nothing was imported: the committed catalogues are as they were.

## Found along the way

- The committed gettext catalogues are behind the code: about 80 of the 166 interface
  strings (mostly the curriculum session pages and quiz) have no translation in any language.
- `footer.blade.php` has one attribution line that is not wrapped in `t()`.

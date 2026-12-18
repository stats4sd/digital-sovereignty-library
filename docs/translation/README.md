# Translator hand-off files

Translators work in Word files instead of Translation.io. Two artisan commands produce the
files and bring the translations back:

```bash
php artisan translations:export            # every language, every scope, docx + txt
php artisan translations:import <path>     # a translated .docx, or a folder of them
```

Both are pure PHP (no pandoc, no extra packages), so they run on the live server.

## What gets exported

One folder per language, one numbered file per area of the site:

| File | Scope flag | Where the text lives | Where to run the export |
|---|---|---|---|
| `01-interface` | `interface` | `t()` / `n()` strings in the code, scanned fresh on every export | anywhere (it is code) |
| `02-site-content` | `site` | `SiteContent` rows (Site Content admin page) | live server |
| `03-course-introduction-and-toolkit`, `NN-course-module-N-<key>` | `course` | `CurriculumModule`, learning outcomes, `CurriculumSession`, `CurriculumSessionItem` | live server |
| `NN-glossary` | `glossary` | `GlossaryTerm` | live server |
| `NN-library-resources`, `NN-library-collections-types-and-tags` | `library` | published `Trove`s, `Collection`, `TroveType`, `TagType`, `Tag` | live server |

Also written:

- `<locale>/word-counts.csv` in each language folder: segments and English words per file, plus how much has no translation yet.
- `README.txt` at the top: an overview for whoever hands the files on (export date, what is in each folder, the CSV columns, why counts differ per language, and the total English word count). The translator instructions are in each `.docx` itself.

The counts of `01-interface` differ between languages: each plural string becomes one segment per plural form of the target language (1 for Chinese, 6 for Arabic), each repeating the English singular or plural. The console summary shows those as a range; the README's English total counts every English string once.

Not exported: links and uploaded files per language (`external_links`, `video_links`, media),
which are choices of *which* resource to show rather than text to translate; the admin panel;
and the one hard-coded attribution line in `footer.blade.php`.

Useful options:

```bash
php artisan translations:export --locale=fr --locale=es     # only some languages
php artisan translations:export --scope=interface --scope=site
php artisan translations:export --blank                     # empty translation column
php artisan translations:export --with-drafts               # include draft modules/sessions/blocks
php artisan translations:export --zip                       # one .zip to download from the server
php artisan translations:export --out=/some/dir             # default: storage/app/translation-export/<date>
```

By default the translation column is pre-filled with whatever translation the site already
has, so the same file works for reviewing existing translations and for translating from
scratch. Draft curriculum content is left out unless `--with-drafts` is given.

## File format

Each `.docx` is a landscape page of three-column tables, one table per page of the site,
module session or resource:

| Reference (do not edit) | English | Translation |
|---|---|---|
| what the text is + a small id such as `ui:41a4f041c6` or `module:community-needs:title` | source | editable |

- The **id** in the first column is the import contract (the full list of id shapes is in the
  docblock of `App\Support\Translation\SegmentCollector`). Translators can restyle the file,
  use tracked changes, or delete rows; they must not edit that column.
- **Rich text** (resource descriptions, session prose) is split into one row per paragraph,
  list item, heading or table cell, with ids ending `#1`, `#2`…. Bold, italics and links are
  real Word formatting, never visible tags.
- **Plurals** get one row per plural form of the target language (Arabic has six), labelled
  with the numbers each form is used for.
- The small table at the top (`meta:locale` …) tells the import which language the file is.

The `.txt` twin of each file is for reading and word counts only; it is not imported.

## Bringing translations back

```bash
php artisan translations:import path/to/returned-files --dry-run   # report only
php artisan translations:import path/to/returned-files
```

A row is applied only when:

- its translation cell is not empty,
- its **English still matches the site's current English** (so a file translated against an
  old text cannot overwrite a newer one; `--force` overrides this), and
- its placeholders (`%d`, `%1$d`, `:total`) are intact (never overridden, because a broken
  placeholder crashes the page).

Every skipped row is listed with the reason.

What is written, per scope:

- **Interface** rows go to `lang/gettext/<locale>/app.po` and the compiled
  `LC_MESSAGES/app.mo` the site reads. Run the import in a checkout and **commit both files**.
- **Site content** rows go to the database. Run the import **on the live server**.
- **Course, glossary and library** rows are recognised and counted ("Not imported yet") but
  not written. The export already gives them stable ids and block-level rows, so the
  remaining work is on the import side only:
  1. a resolver per id shape (model field, learning outcome, item config path);
  2. reading bold / italic / link formatting back out of the Word runs and pouring each
     translated block into the English HTML structure;
  3. a decision on troves: write straight to the published row, or go through
     `TrovePublisher` so translations land as a pending draft for review.

## Translation.io

Translation.io is retired for this project. A `translation:sync` pulls Translation.io's copy
of every UI translation and overwrites the local `.po`/`.mo` files, which would undo an
import, so it is switched off in two ways:

- `config/translation.php` sets the API key to `null` and no longer reads
  `TRANSLATIONIO_KEY`, so a key left in a server's `.env` has no effect;
- `translation:sync`, `translation:init`, `translation:sync_and_purge` and
  `translation:sync_and_show_purgeable` are replaced by
  `App\Console\Commands\TranslationSyncDisabled`, which only prints where to go instead.

The `tio/laravel` package itself stays installed: it provides the `t()` / `n()` helpers, the
`set.locale` middleware, the `.mo` loader and the string extractor the export uses. None of
those contact the service.

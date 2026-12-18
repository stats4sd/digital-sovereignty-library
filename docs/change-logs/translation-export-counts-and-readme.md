# Translation export: per-language word counts and a generated README

**Date**: 2026-12-03

Follow-up to [translator-handoff-files.md](translator-handoff-files.md), after reviewing a full export. No plan file.

## Changed

- `translations:export` writes `word-counts.csv` into each language folder (only that language's rows) instead of one file at the top of the export.
- `README.txt` is now an overview of the export for whoever passes it on: export date, number of files per language, the CSV columns, why the counts differ between languages, and the total English word count. It used to repeat the translator instructions, which are still at the top of each `.docx`.
- The console summary no longer shows only the first language's counts as if they applied to all. Each file shows its segment and word counts, as a range where languages differ, plus the English source total.

## Why the counts differ

`01-interface` gets one segment per plural form of the target language for each `n()` string (Indonesian and Chinese 1, most 2, Russian 3, Arabic 6), each repeating the English singular or plural. All other files have identical counts per language. The English total comes from collecting the source locale itself, so each English string, singular and plural included, is counted once.

## Also on this branch

- `translations:export` no longer fails on the library scope: tags are filtered on `type_id`, not `tag_type_id`.

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Takes the place of the Translation.io commands of the `tio/laravel` package (still
 * installed, because it provides the `t()` helper and the `set.locale` middleware).
 *
 * A sync replaces `lang/gettext/<locale>/app.po` and `app.mo` with Translation.io's copy,
 * which would undo translations brought in with `translations:import`. Translators now work
 * in exported Word files instead: see docs/translation/README.md.
 */
class TranslationSyncDisabled extends Command
{
    protected $signature = 'translation:sync';

    protected $aliases = ['translation:init', 'translation:sync_and_purge', 'translation:sync_and_show_purgeable'];

    protected $description = 'Disabled: Translation.io is no longer used. See translations:export / translations:import.';

    public function handle(): int
    {
        $this->error('Translation.io sync is disabled for this project: it would overwrite imported translations.');
        $this->line('Use "php artisan translations:export" and "php artisan translations:import" (docs/translation/README.md).');

        return self::FAILURE;
    }
}

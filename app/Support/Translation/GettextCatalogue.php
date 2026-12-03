<?php

namespace App\Support\Translation;

use Gettext\Translation;
use Gettext\Translations;
use Illuminate\Support\Facades\File;
use Tio\Laravel\GettextPOGenerator;

/**
 * Local access to the gettext UI-string catalogue (`lang/gettext/<locale>/app.po` + the
 * compiled `LC_MESSAGES/app.mo` the `t()` helper reads at runtime), without going through
 * Translation.io: the source strings are scanned straight out of `app/` and `resources/`
 * with the same extractor `translation:sync` uses.
 */
class GettextCatalogue
{
    private ?Translations $scanned = null;

    public function __construct(private readonly GettextPOGenerator $generator) {}

    /** Every `t()` / `n()` / `p()` string currently in the code base. */
    public function scan(): Translations
    {
        if ($this->scanned === null) {
            $cwd = getcwd();
            chdir(base_path()); // the extractor resolves its parse paths against the cwd

            try {
                $this->scanned = Translations::fromPoString($this->generator->call([])['pot_data']);
            } finally {
                chdir($cwd);
            }
        }

        return $this->scanned;
    }

    /** The saved translations of one locale (empty when it has no catalogue yet). */
    public function load(string $locale): Translations
    {
        $file = $this->poPath($locale);

        if (File::exists($file)) {
            return Translations::fromPoFile($file);
        }

        $translations = new Translations;
        $translations->setLanguage($locale);

        return $translations;
    }

    /** Writes the `.po` and compiles the `.mo` the site reads. */
    public function save(string $locale, Translations $translations): void
    {
        File::ensureDirectoryExists(dirname($this->moPath($locale)));

        $translations->toPoFile($this->poPath($locale));
        $translations->toMoFile($this->moPath($locale));
    }

    /** Number of plural forms the locale's catalogue declares (`nplurals=`), minimum 1. */
    public function pluralCount(Translations $translations): int
    {
        $forms = $translations->getPluralForms();

        return max(1, (int) ($forms[0] ?? 2));
    }

    /** Stable id for a source string: independent of where it is used or of its line number. */
    public static function idFor(Translation $translation): string
    {
        return 'ui:'.substr(sha1($translation->getContext()."\x04".$translation->getOriginal()), 0, 10);
    }

    public function poPath(string $locale): string
    {
        return $this->localesPath().DIRECTORY_SEPARATOR.$locale.DIRECTORY_SEPARATOR.'app.po';
    }

    public function moPath(string $locale): string
    {
        return $this->localesPath().DIRECTORY_SEPARATOR.$locale.DIRECTORY_SEPARATOR.'LC_MESSAGES'.DIRECTORY_SEPARATOR.'app.mo';
    }

    private function localesPath(): string
    {
        $configured = config('translation.gettext_locales_path');

        return $configured ? base_path($configured) : lang_path('gettext');
    }
}

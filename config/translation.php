<?php

return [
    /*
     * Translation.io is retired: translators work in exported Word files
     * (docs/translation/README.md). The API key is deliberately not read from the
     * environment, so nothing can sync and overwrite the imported catalogues, even if an
     * old TRANSLATIONIO_KEY is still set on a server. The tio/laravel package stays
     * installed only for the t() helper and the set.locale middleware.
     */
    'key' => null,
    'source_locale' => array_key_first(config('branding.locales', ['en' => 'English'])),
    'target_locales' => array_keys(array_slice(config('branding.locales', ['en' => 'English']), 1)),

    /* Directories to scan for Gettext strings */
    'gettext_parse_paths' => ['app', 'resources'],
];

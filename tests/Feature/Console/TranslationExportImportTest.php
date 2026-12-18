<?php

use App\Models\CurriculumModule;
use App\Models\SiteContent;
use App\Models\Tag;
use App\Models\TagType;
use App\Support\Translation\DocxReader;
use App\Support\Translation\DocxWriter;
use App\Support\Translation\GettextCatalogue;
use App\Support\Translation\Segment;
use App\Support\Translation\SegmentCollector;
use Database\Seeders\Prep\CurriculumSeeder;
use Database\Seeders\Prep\SiteContentSeeder;
use Gettext\Translations;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->gettextPath = 'storage/framework/testing/gettext-'.uniqid();
    $this->out = storage_path('framework/testing/translation-export-'.uniqid());

    config([
        'branding.locales' => ['en' => 'English', 'fr' => 'Français', 'ar' => 'العربية'],
        'translation.source_locale' => 'en',
        'translation.target_locales' => ['fr', 'ar'],
        // Never touch the committed catalogues under lang/gettext.
        'translation.gettext_locales_path' => $this->gettextPath,
    ]);

    $this->seed(SiteContentSeeder::class);
});

afterEach(function () {
    File::deleteDirectory(base_path($this->gettextPath));
    File::deleteDirectory($this->out);
});

/**
 * Writes a hand-off file as a translator would return it: the exported rows of one scope,
 * with the given translations typed into the right-hand column.
 *
 * @param  array<string, string>  $translations  segment id => translation
 * @param  array<string, string>  $english  segment id => English text to show (defaults to current)
 */
function translatedFile(string $path, string $locale, array $translations, array $english = [], array $scopes = ['interface', 'site']): void
{
    $segments = [];

    foreach (app(SegmentCollector::class)->index($locale, $scopes) as $id => $segment) {
        if (isset($translations[$id])) {
            $segments[] = new Segment($id, $segment->label, $english[$id] ?? $segment->source, $translations[$id]);
        }
    }

    File::ensureDirectoryExists(dirname($path));

    (new DocxWriter($locale))->write(
        $path,
        ['title' => 'Test', 'sections' => [['heading' => 'Test', 'segments' => $segments]]],
        ['locale' => $locale],
        [],
        $locale,
    );
}

function interfaceId(string $english): string
{
    foreach (app(GettextCatalogue::class)->scan() as $string) {
        if ($string->getOriginal() === $english) {
            return GettextCatalogue::idFor($string);
        }
    }

    throw new RuntimeException("No interface string \"$english\"");
}

it('exports every scope as docx and txt files per locale, with a word-count summary', function () {
    $this->seed(CurriculumSeeder::class);

    $this->artisan('translations:export', ['--out' => $this->out])->assertSuccessful();

    foreach (['fr', 'ar'] as $locale) {
        $files = array_map('basename', File::glob("$this->out/$locale/*.docx"));

        expect($files)->toContain("$locale-01-interface.docx", "$locale-02-site-content.docx")
            ->and(implode(' ', $files))->toContain('course-module-3-community-needs', 'glossary')
            ->and(File::exists("$this->out/$locale/$locale-01-interface.txt"))->toBeTrue();
    }

    expect(File::exists("$this->out/word-counts.csv"))->toBeFalse()
        ->and(File::get("$this->out/fr/word-counts.csv"))->toContain('fr,fr-01-interface,')->not->toContain('ar,')
        ->and(File::get("$this->out/ar/word-counts.csv"))->toContain('ar,ar-01-interface,')->not->toContain('fr,');

    $readme = File::get("$this->out/README.txt");

    expect($readme)->toContain('Content last exported: '.now()->toDateString())
        ->toContain('- 2 forms: fr')
        ->toContain('- 6 forms: ar')
        ->toMatch('/Total word count in English: [\d,]+\n/');

    $interface = (new DocxReader)->read("$this->out/fr/fr-01-interface.docx");

    expect($interface['meta']['locale'])->toBe('fr')
        ->and($interface['rows'][interfaceId('Browse Library')]['source'])->toBe('Browse Library');

    // Existing translations are pre-filled, so the files double as a review copy.
    $site = (new DocxReader)->read("$this->out/fr/fr-02-site-content.docx");

    expect($site['rows']['site:library_heading_line1'])->toBe(['source' => 'Digital Sovereignty', 'target' => 'Souveraineté numérique']);
});

it('splits rich text into one row per block and keeps drafts out unless asked', function () {
    $this->seed(CurriculumSeeder::class);

    $ids = fn (bool $withDrafts) => collect(app(SegmentCollector::class)->documents('fr', ['course'], $withDrafts))
        ->flatMap(fn (array $document) => collect($document['sections'])->flatMap(fn (array $section) => $section['segments']))
        ->map(fn (Segment $segment) => $segment->id);

    $live = $ids(false);

    expect($live)->toContain('module:community-needs:title', 'module:community-needs:description#1')
        ->and($live->filter(fn (string $id) => str_starts_with($id, 'item:'))->count())->toBeGreaterThan(10)
        // Module 1's sessions are seeded as drafts.
        ->and($live->filter(fn (string $id) => str_starts_with($id, 'session:digital-landscape/')))->toBeEmpty()
        ->and($ids(true)->filter(fn (string $id) => str_starts_with($id, 'session:digital-landscape/')))->not->toBeEmpty();
});

it('exports blank translation columns with --blank', function () {
    $this->artisan('translations:export', ['--out' => $this->out, '--locale' => ['fr'], '--scope' => ['site'], '--blank' => true])
        ->assertSuccessful();

    $site = (new DocxReader)->read("$this->out/fr/fr-01-site-content.docx");

    expect($site['rows']['site:library_heading_line1']['target'])->toBe('');
});

it('imports site content and interface strings from a translated file', function () {
    $home = interfaceId('Home');
    $file = "$this->out/fr-test.docx";

    translatedFile($file, 'fr', [
        'site:library_heading_line1' => 'Souveraineté numérique paysanne',
        $home => 'Page d’accueil',
    ]);

    $this->artisan('translations:import', ['path' => $file])->assertSuccessful();

    expect(SiteContent::get('library_heading_line1', 'fr'))->toBe('Souveraineté numérique paysanne')
        // Other locales are untouched.
        ->and(SiteContent::get('library_heading_line1', 'ar'))->toBe('السيادة الرقمية');

    $catalogue = app(GettextCatalogue::class);

    expect($catalogue->load('fr')->find(null, 'Home')->getTranslation())->toBe('Page d’accueil')
        ->and(File::exists($catalogue->moPath('fr')))->toBeTrue();

    // The compiled catalogue is what the t() helper reads at runtime.
    $compiled = Translations::fromMoFile($catalogue->moPath('fr'));

    expect($compiled->find(null, 'Home')->getTranslation())->toBe('Page d’accueil');
});

it('writes every plural form of the target locale', function () {
    $id = interfaceId('%d question.');
    $file = "$this->out/ar-test.docx";

    // No catalogue yet for this locale: declare Arabic's six forms as Translation.io does.
    $catalogue = app(GettextCatalogue::class);
    $empty = $catalogue->load('ar');
    $empty->setPluralForms(6, 'n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5');
    $catalogue->save('ar', $empty);

    $forms = [];

    foreach (range(0, 5) as $form) {
        $forms["$id/$form"] = $form === 1 ? 'سؤال واحد.' : "%d أسئلة $form.";
    }

    translatedFile($file, 'ar', $forms);

    $this->artisan('translations:import', ['path' => $file])->assertSuccessful();

    $entry = $catalogue->load('ar')->find(null, '%d question.');

    expect($entry->getTranslation())->toBe('%d أسئلة 0.')
        ->and($entry->getPluralTranslations())->toHaveCount(5)
        ->and($entry->getPluralTranslations()[0])->toBe('سؤال واحد.');
});

it('skips rows whose English changed since the export unless forced', function () {
    $file = "$this->out/fr-test.docx";

    translatedFile(
        $file,
        'fr',
        ['site:library_heading_line1' => 'Nouvelle traduction'],
        english: ['site:library_heading_line1' => 'An older English heading'],
    );

    $this->artisan('translations:import', ['path' => $file])->assertSuccessful();

    expect(SiteContent::get('library_heading_line1', 'fr'))->toBe('Souveraineté numérique');

    $this->artisan('translations:import', ['path' => $file, '--force' => true])->assertSuccessful();

    expect(SiteContent::get('library_heading_line1', 'fr'))->toBe('Nouvelle traduction');
});

it('never applies a translation with a broken placeholder', function () {
    $id = interfaceId('Module %d');
    $file = "$this->out/fr-test.docx";

    translatedFile($file, 'fr', [$id => 'Module %s à 100 %']);

    $this->artisan('translations:import', ['path' => $file, '--force' => true])->assertSuccessful();

    expect(app(GettextCatalogue::class)->load('fr')->find(null, 'Module %d'))->toBeFalse();
});

it('writes nothing on a dry run', function () {
    $file = "$this->out/fr-test.docx";

    translatedFile($file, 'fr', ['site:library_heading_line1' => 'Autre', interfaceId('Home') => 'Maison']);

    $this->artisan('translations:import', ['path' => $file, '--dry-run' => true])->assertSuccessful();

    expect(SiteContent::get('library_heading_line1', 'fr'))->toBe('Souveraineté numérique')
        ->and(File::exists(app(GettextCatalogue::class)->poPath('fr')))->toBeFalse();
});

it('counts course rows without writing them, and rejects a file for an unknown language', function () {
    $this->seed(CurriculumSeeder::class);

    $file = "$this->out/fr-course.docx";

    translatedFile($file, 'fr', ['module:community-needs:title' => 'Autre titre'], scopes: ['course']);

    $this->artisan('translations:import', ['path' => $file])
        ->expectsOutputToContain('Nothing to update')
        ->assertSuccessful();

    expect(CurriculumModule::where('key', 'community-needs')->first()->getTranslation('title', 'fr'))
        ->toBe('Comprendre les besoins de la communauté');

    $this->artisan('translations:import', ['path' => $file, '--locale' => 'de'])->assertFailed();
});

it('imports a whole folder of returned files, ignoring the txt twins', function () {
    $this->artisan('translations:export', ['--out' => $this->out, '--scope' => ['site']])->assertSuccessful();

    translatedFile("$this->out/fr/fr-01-site-content.docx", 'fr', ['site:library_heading_line1' => 'Depuis un dossier']);

    $this->artisan('translations:import', ['path' => $this->out])->assertSuccessful();

    expect(SiteContent::get('library_heading_line1', 'fr'))->toBe('Depuis un dossier')
        ->and(SiteContent::get('library_heading_line1', 'ar'))->toBe('السيادة الرقمية');
});

it('refuses to sync with Translation.io', function (string $command) {
    expect(config('translation.key'))->toBeNull();

    $this->artisan($command)
        ->expectsOutputToContain('Translation.io sync is disabled')
        ->assertFailed();
})->with(['translation:sync', 'translation:init', 'translation:sync_and_purge', 'translation:sync_and_show_purgeable']);

it('exports tag groups with their tags in the library scope', function () {
    $type = TagType::factory()->create(['label' => ['en' => 'Themes', 'fr' => 'Thèmes'], 'description' => ['en' => 'What it is about']]);
    $tag = Tag::factory()->ofType($type)->create(['name' => ['en' => 'Data ownership', 'fr' => 'Propriété des données']]);
    $other = Tag::factory()->create(['name' => ['en' => 'Somewhere else']]);

    $index = app(SegmentCollector::class)->index('fr', ['library']);

    expect($index["tagtype:{$type->id}:label"]->targetText())->toBe('Thèmes')
        ->and($index["tag:{$tag->id}:name"]->sourceText())->toBe('Data ownership')
        ->and($index["tag:{$tag->id}:name"]->targetText())->toBe('Propriété des données')
        ->and($index)->toHaveKey("tag:{$other->id}:name");

    $this->artisan('translations:export', ['--out' => $this->out, '--locale' => ['fr'], '--scope' => ['library']])
        ->assertSuccessful();
});

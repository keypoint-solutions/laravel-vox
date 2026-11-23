<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use KeypointSolutions\LaravelVox\Models\VoxAudit;
use KeypointSolutions\LaravelVox\Models\VoxEnvironment;
use KeypointSolutions\LaravelVox\Models\VoxRemoteTranslation;
use KeypointSolutions\LaravelVox\Models\VoxSetting;
use KeypointSolutions\LaravelVox\Models\VoxTranslation;
use KeypointSolutions\LaravelVox\Support\VoxSettingsRepository;
use KeypointSolutions\LaravelVox\Tests\Support\LocaleProvisionTranslationDriver;
use KeypointSolutions\LaravelVox\Translation\Files\TranslationFileRepository;
use KeypointSolutions\LaravelVox\Translation\Files\TranslationFileWriter;
use KeypointSolutions\LaravelVox\Translation\Locales\LocaleProvisioner;
use KeypointSolutions\LaravelVox\Translation\Publishing\TranslationPublisher;
use KeypointSolutions\LaravelVox\Translation\Sync\TranslationDatabaseSynchronizer;

beforeEach(function (): void {
    $this->useVoxDashboard();
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.locales.mode', 'configured');
    config()->set('vox.translate.locales.values', ['en', 'fr']);
    config()->set('vox.translate.base_locale', 'en');
    config()->set('vox.parse.paths', []);

    $this->syncRoot = base_path('tests/.tmp/sync-'.Str::uuid());
    $this->syncLangPath = $this->syncRoot.'/lang';
    File::makeDirectory($this->syncLangPath, 0755, true);
    config()->set('vox.paths.lang', $this->syncLangPath);
    config()->set('vox.frontend.manifest', $this->syncRoot.'/frontend.json');
});

afterEach(function (): void {
    if (File::isDirectory($this->syncRoot)) {
        File::deleteDirectory($this->syncRoot);
    }
});

function remoteTranslationArchive(string $root): string
{
    $archivePath = $root.'/remote.zip';
    $zip = new ZipArchive;
    $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('en/vox_remote_demo.php', "<?php\n\nreturn ['message' => 'Remote message'];\n");
    $zip->addFromString('fr/vox_remote_demo.php', "<?php\n\nreturn ['message' => 'Message distant'];\n");
    $zip->close();

    return File::get($archivePath);
}

it('synchronizes local language files into the database from the UI', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'local_demo', ['message' => 'Local message']);
    $files->saveGroup('fr', 'local_demo', ['message' => 'Message local']);

    $this->from('/vox/sync')
        ->post('/vox/sync/local')
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash('success', 'Synchronized 1 local translation.');

    expect(VoxTranslation::query()
        ->where('group', 'local_demo')
        ->where('key', 'message')
        ->exists())->toBeTrue()
        ->and(VoxAudit::query()->where('action', 'sync')->exists())->toBeTrue()
        ->and(VoxAudit::query()->where('action', 'sync')->firstOrFail()->context['started_at'])
        ->toBeString();
});

it('can update language files from the source scan before local sync', function (): void {
    $sourcePath = $this->syncRoot.'/resources/views';
    File::makeDirectory($sourcePath, 0755, true);
    File::put($sourcePath.'/demo.blade.php', "{{ __('source_demo.message') }}");
    config()->set('vox.parse.paths', [$sourcePath]);

    $this->from('/vox/sync')
        ->post('/vox/sync/local', ['update_language_files' => true])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash(
            'success',
            'Synchronized 1 local translation. Language files were updated first (2 added, 0 removed).'
        );

    expect(require $this->syncLangPath.'/en/source_demo.php')
        ->toHaveKey('message')
        ->and(require $this->syncLangPath.'/fr/source_demo.php')
        ->toHaveKey('message')
        ->and(VoxTranslation::query()
            ->where('group', 'source_demo')
            ->where('key', 'message')
            ->exists())->toBeTrue();
});

it('provisions a new locale from every source-locale translation family', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', [
        'greeting' => 'Hello :name',
        'nested' => ['action' => 'Continue'],
    ]);
    $files->saveJson('en', ['Welcome' => 'Welcome']);
    $files->saveGroup('en', 'cashier::messages', ['receipt' => 'Receipt']);
    $files->saveJson('en', ['Checkout' => 'Checkout'], 'cashier');

    $this->from('/vox/sync')
        ->post('/vox/sync/locales', [
            'locale' => 'de-DE',
            'auto_translate' => false,
        ])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash(
            'success',
            'Added German (Germany) (de_DE) with 5 values marked for translation. Not listed in vox.translate.locales, so it is not served at runtime. Add it there to publish it.'
        );

    expect($files->loadGroup('de_DE', 'messages'))
        ->toBe([
            'greeting' => '🚩Hello :name',
            'nested' => ['action' => '🚩Continue'],
        ])
        ->and($files->loadJson('de_DE'))->toBe(['Welcome' => '🚩Welcome'])
        ->and($files->loadGroup('de_DE', 'cashier::messages'))->toBe(['receipt' => '🚩Receipt'])
        ->and($files->loadJson('de_DE', 'cashier'))->toBe(['Checkout' => '🚩Checkout'])
        ->and(json_decode(VoxSetting::query()->findOrFail('provisioned_locales')->value, true))
        ->toBe(['de_DE'])
        ->and(VoxTranslation::query()
            ->where('group', 'messages')
            ->where('key', 'greeting')
            ->firstOrFail()
            ->values
            ->firstWhere('locale', 'de_DE')?->value)
        ->toBe('🚩Hello :name')
        ->and(VoxAudit::query()->where('action', 'locale-provisioned')->exists())
        ->toBeTrue();
});

it('adds the locale without calling AI and hands translation to the page', function (): void {
    config()->set('vox.translate.driver', LocaleProvisionTranslationDriver::class);
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello :name']);
    $files->saveJson('en', ['Welcome' => 'Welcome']);
    Http::fake();

    $this->from('/vox/sync')
        ->post('/vox/sync/locales', ['locale' => 'ro', 'auto_translate' => true])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash('translate_locale', 'ro')
        ->assertInertiaFlash(
            'success',
            'Added Romanian (ro) with 2 values marked for translation. AI translation runs from this page and saves drafts for review. Not listed in vox.translate.locales, so it is not served at runtime. Add it there to publish it.'
        );

    expect($files->loadGroup('ro', 'messages'))->toBe(['greeting' => '🚩Hello :name'])
        ->and($files->loadJson('ro'))->toBe(['Welcome' => '🚩Welcome']);

    $this->from('/vox/sync')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'ro'])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash('locale_translation.translated', 2)
        ->assertInertiaFlash('locale_translation.next_after_id', null);

    $draft = VoxTranslation::query()->where('group', 'messages')->where('key', 'greeting')->firstOrFail()
        ->values()->where('locale', 'ro')->firstOrFail();

    expect($draft->value)->toBe('ro: Hello :name')
        ->and($draft->is_approved)->toBeFalse()
        ->and($files->loadGroup('ro', 'messages'))->toBe(['greeting' => '🚩Hello :name']);
    Http::assertNothingSent();
});

it('records only the new locale when the database already knows every key', function (): void {
    $files = app(TranslationFileRepository::class);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello', 'farewell' => 'Goodbye']);
    $files->saveGroup('fr', 'messages', ['greeting' => 'Bonjour', 'farewell' => 'Au revoir']);
    app(TranslationDatabaseSynchronizer::class)->sync();
    $greeting = VoxTranslation::query()->where('key', 'greeting')->firstOrFail();
    $updatedAt = $greeting->updated_at;
    $files->saveGroup('fr', 'messages', ['greeting' => 'Changed outside Vox', 'farewell' => 'Au revoir']);

    $this->from('/vox/sync')->post('/vox/sync/locales', ['locale' => 'da'])->assertSessionHasNoErrors();

    $danish = $greeting->values()->where('locale', 'da')->firstOrFail();

    expect($danish->value)->toBe('🚩Hello')
        ->and($danish->file_value)->toBe('🚩Hello')
        ->and($danish->is_approved)->toBeTrue()
        ->and($danish->is_pending_publish)->toBeFalse()
        ->and($greeting->fresh()->status)->toBe('approved')
        ->and($greeting->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($greeting->values()->where('locale', 'fr')->value('file_value'))->toBe('Bonjour')
        ->and(VoxAudit::query()->where('action', 'locale-provisioned')->where('context->full_sync', false)->exists())->toBeTrue();
});

it('falls back to a full sync when the files hold keys the database does not know', function (): void {
    $files = app(TranslationFileRepository::class);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello']);
    app(TranslationDatabaseSynchronizer::class)->sync();
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello', 'added_later' => 'Added later']);

    $this->from('/vox/sync')->post('/vox/sync/locales', ['locale' => 'da'])->assertSessionHasNoErrors();

    expect(VoxTranslation::query()->where('key', 'added_later')->firstOrFail()->values()->where('locale', 'da')->value('value'))
        ->toBe('🚩Added later')
        ->and(VoxAudit::query()->where('action', 'locale-provisioned')->where('context->full_sync', true)->exists())->toBeTrue();
});

it('warns about undeclared and unprovisioned locales and provisions a declared locale', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello']);
    app(VoxSettingsRepository::class)->save(['provisioned_locales' => ['de']]);

    $this->get('/vox/sync')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Sync', false)
            ->where('unprovisionedLocales', ['fr'])
            ->where('localeWarnings.en', null)
            ->where('localeWarnings.fr', 'Listed in vox.translate.locales but has no language files yet. Add it below to create them.')
            ->where('localeWarnings.de', 'Not listed in vox.translate.locales, so it is not served at runtime. Add it there to publish it.')
        );

    $this->from('/vox/sync')
        ->post('/vox/sync/locales', ['locale' => 'fr', 'auto_translate' => false])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash('success', 'Added French (fr) with 1 values marked for translation.');

    expect($files->loadGroup('fr', 'messages'))->toHaveKey('greeting');

    $this->get('/vox/sync')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('unprovisionedLocales', [])
            ->where('localeWarnings.fr', null)
        );
});

it('rejects unsafe and already defined locale codes without changing files', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello']);
    $files->saveGroup('fr', 'messages', ['greeting' => 'Bonjour']);

    $this->from('/vox/sync')
        ->post('/vox/sync/locales', [
            'locale' => '../de',
            'auto_translate' => false,
        ])
        ->assertRedirect('/vox/sync')
        ->assertSessionHasErrors('locale');

    $this->from('/vox/sync')
        ->post('/vox/sync/locales', [
            'locale' => 'fr',
            'auto_translate' => false,
        ])
        ->assertRedirect('/vox/sync')
        ->assertSessionHasErrors('locale');

    expect(File::exists($this->syncLangPath.'/de'))->toBeFalse();
});

it('manages remote environments without exposing saved secrets', function (): void {
    $this->from('/vox/sync')->post('/vox/sync/environments', [
        'name' => 'Demo remote',
        'type' => 'testing',
        'url' => 'https://remote.example.test',
        'secret_key' => 'secret-value',
    ])->assertRedirect('/vox/sync')
        ->assertInertiaFlash('success', 'Environment added.');

    $environment = VoxEnvironment::query()->firstOrFail();

    $this->get('/vox/sync')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Sync', false)
            ->has('environments', 1)
            ->where('environments.0.name', 'Demo remote')
            ->where('environments.0.secret_key_set', true)
            ->missing('environments.0.secret_key')
        );

    $this->put("/vox/sync/environments/{$environment->id}", [
        'name' => 'Updated remote',
        'type' => 'staging',
        'url' => 'https://staging.example.test/vox/sync',
        'secret_key' => '',
    ])->assertRedirect('/vox/sync');

    expect($environment->fresh())
        ->name->toBe('Updated remote')
        ->secret_key->toBe('secret-value');
});

it('pulls a legacy remote archive into candidates without changing local translations or files', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'vox_remote_demo', [
        'message' => 'Stale repository message',
        'local_only' => 'New local key',
    ]);
    $files->saveGroup('fr', 'vox_remote_demo', [
        'message' => 'Message obsolète du dépôt',
        'local_only' => 'Nouvelle clé locale',
    ]);
    $approvedTranslation = VoxTranslation::factory()
        ->approved()
        ->withValues([
            'en' => 'Stale repository message',
            'fr' => 'Message obsolète du dépôt',
        ])
        ->create(['group' => 'vox_remote_demo', 'key' => 'message']);

    $environment = VoxEnvironment::query()->create([
        'name' => 'Demo remote',
        'type' => 'testing',
        'url' => 'https://remote.example.test/vox/sync',
        'secret_key' => 'secret-value',
    ]);

    Http::fake([
        'https://remote.example.test/vox/sync' => Http::response(
            remoteTranslationArchive($this->syncRoot),
            200,
            ['Content-Type' => 'application/zip']
        ),
    ]);

    $this->from('/vox/sync')
        ->post("/vox/sync/environments/{$environment->id}/pull")
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash(
            'success',
            'Pulled 2 remote values from Demo remote for review. Local translations and files were not changed.'
        );

    $mergedEnglish = require $this->syncLangPath.'/en/vox_remote_demo.php';

    expect($mergedEnglish['message'])->toBe('Stale repository message')
        ->and($mergedEnglish['local_only'])->toBe('New local key')
        ->and($approvedTranslation->fresh()->status)->toBe('approved')
        ->and($approvedTranslation->values()->where('locale', 'en')->first()->value)->toBe('Stale repository message')
        ->and(VoxRemoteTranslation::query()->count())->toBe(2)
        ->and(VoxTranslation::query()
            ->where('group', 'vox_remote_demo')
            ->where('key', 'message')
            ->exists())->toBeTrue()
        ->and(VoxAudit::query()->where('action', 'sync-remote')->exists())->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->hasHeader('X-Vox-Key', 'secret-value'));
});

it('downloads the would-be published translations without changing local files', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', ['greeting' => 'Old English']);
    $files->saveGroup('fr', 'messages', ['greeting' => 'Ancien français']);

    VoxTranslation::factory()
        ->approved()
        ->withValues([
            'en' => 'Downloaded English',
            'fr' => 'Français téléchargé',
        ])
        ->create(['group' => 'messages', 'key' => 'greeting']);

    $response = $this->get('/vox/sync/archive')
        ->assertOk()
        ->assertDownload();
    $archivePath = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;

    expect($zip->open($archivePath))->toBeTrue();
    $englishArchive = $zip->getFromName('en/messages.php');
    $frenchArchive = $zip->getFromName('fr/messages.php');
    $zip->close();

    expect($englishArchive)->toBeString()->toContain('Downloaded English')
        ->and($frenchArchive)->toBeString()->toContain('Français téléchargé')
        ->and(require $this->syncLangPath.'/en/messages.php')
        ->toBe(['greeting' => 'Old English']);
});

it('imports a validated translation archive without synchronizing the database', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'import_demo', ['message' => 'Existing file']);
    $translation = VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => 'Database value', 'fr' => 'Valeur de la base'])
        ->create(['group' => 'import_demo', 'key' => 'message']);

    $archivePath = $this->syncRoot.'/import.zip';
    $zip = new ZipArchive;
    $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('en/import_demo.php', "<?php\n\nreturn ['message' => 'Imported file'];\n");
    $zip->addFromString('fr/import_demo.php', "<?php\n\nreturn ['message' => 'Fichier importé'];\n");
    $zip->close();

    $this->from('/vox/sync')
        ->post('/vox/sync/archive', [
            'archive' => new UploadedFile(
                $archivePath,
                'translations.zip',
                'application/zip',
                null,
                true
            ),
        ])
        ->assertRedirect('/vox/sync')
        ->assertInertiaFlash(
            'success',
            'Imported 2 translation files. Run Local sync when you want to update the Vox database.'
        );

    expect(require $this->syncLangPath.'/en/import_demo.php')
        ->toBe(['message' => 'Imported file'])
        ->and($translation->fresh()->values->firstWhere('locale', 'en')?->value)
        ->toBe('Database value')
        ->and(VoxAudit::query()->where('action', 'translation-archive-imported')->exists())
        ->toBeTrue();
});

it('validates the complete archive before overwriting any translation file', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'safe_demo', ['message' => 'Keep English']);
    $files->saveGroup('fr', 'safe_demo', ['message' => 'Garder français']);

    $archivePath = $this->syncRoot.'/unsafe-import.zip';
    $zip = new ZipArchive;
    $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('en/safe_demo.php', "<?php return ['message' => 'Would overwrite'];");
    $zip->addFromString('fr/safe_demo.php', "<?php return ['message' => strtoupper('unsafe')];");
    $zip->close();

    $this->from('/vox/sync')
        ->post('/vox/sync/archive', [
            'archive' => new UploadedFile(
                $archivePath,
                'translations.zip',
                'application/zip',
                null,
                true
            ),
        ])
        ->assertRedirect('/vox/sync')
        ->assertSessionHasErrors('archive');

    expect(require $this->syncLangPath.'/en/safe_demo.php')
        ->toBe(['message' => 'Keep English'])
        ->and(require $this->syncLangPath.'/fr/safe_demo.php')
        ->toBe(['message' => 'Garder français']);
});

it('does not send unusable source values to AI when provisioning a locale', function (): void {
    config()->set('vox.translate.driver', LocaleProvisionTranslationDriver::class);
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'messages', ['empty' => '', 'flagged' => '🚩source', 'snake_key' => 'snake_key', 'valid' => 'Hello']);
    app(LocaleProvisioner::class)->provision('ro', true);
    expect($files->loadGroup('ro', 'messages'))->toBe([
        'empty' => '', 'flagged' => '🚩source', 'snake_key' => '🚩snake_key', 'valid' => 'ro: Hello',
    ]);
});

it('provisions nested ordinary and vendor PHP groups', function (): void {
    $files = new TranslationFileRepository(new TranslationFileWriter);
    $files->saveGroup('en', 'admin/messages', ['welcome' => 'Welcome']);
    $files->saveGroup('en', 'package::admin/messages', ['welcome' => 'Welcome']);
    $this->post('/vox/sync/locales', ['locale' => 'ro', 'auto_translate' => false])->assertSessionHasNoErrors();
    expect($files->loadGroup('ro', 'admin/messages'))->toBe(['welcome' => '🚩Welcome'])
        ->and($files->loadGroup('ro', 'package::admin/messages'))->toBe(['welcome' => '🚩Welcome']);
});

it('keeps existing drafts and live overrides when adding a language', function (): void {
    $files = app(TranslationFileRepository::class);
    $files->saveGroup('en', 'messages', ['greeting' => 'Hello']);
    $files->saveGroup('fr', 'messages', ['greeting' => 'Bonjour']);
    app(TranslationDatabaseSynchronizer::class)->sync();
    $translation = VoxTranslation::query()->where('group', 'messages')->where('key', 'greeting')->firstOrFail();
    $french = $translation->values()->where('locale', 'fr')->firstOrFail();
    $french->saveDraft('Salut', true);
    app(TranslationPublisher::class)->publish();
    $french->refresh()->saveDraft('Future wording');

    $this->from('/vox/sync')->post('/vox/sync/locales', ['locale' => 'da'])
        ->assertRedirect('/vox/sync')->assertSessionHasNoErrors();

    expect($files->loadGroup('fr', 'messages')['greeting'])->toBe('Salut')
        ->and($french->fresh()->published_override)->toBe('Salut')
        ->and($french->fresh()->value)->toBe('Future wording')
        ->and($french->fresh()->is_approved)->toBeFalse()
        ->and($files->loadGroup('da', 'messages')['greeting'])->toBe('🚩Hello');
});

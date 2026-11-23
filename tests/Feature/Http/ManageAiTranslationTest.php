<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use KeypointSolutions\LaravelVox\Models\VoxAudit;
use KeypointSolutions\LaravelVox\Models\VoxTranslation;
use KeypointSolutions\LaravelVox\Tests\Support\LocaleProvisionTranslationDriver;
use KeypointSolutions\LaravelVox\Tests\Support\SlowTranslationDriver;
use KeypointSolutions\LaravelVox\Translation\TranslationFallbackRules;

beforeEach(function (): void {
    $this->useVoxDashboard();
    config()->set('vox.translate.locales.mode', 'configured');
    config()->set('vox.translate.locales.values', ['en', 'fr']);
    config()->set('vox.translate.base_locale', 'en');
});

it('bulk translates only missing target values and returns affected translations to review', function (): void {
    $this->withoutVoxCsrfMiddleware();

    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    config()->set('vox.translate.model', 'gpt-5.4-mini');

    Http::fake(['*' => Http::response(['output' => [['type' => 'message', 'content' => [[
        'type' => 'output_text',
        'text' => json_encode(['1' => 'Bonjour __LARAVEL_PLACEHOLDER_0__.', '2' => 'Au revoir']),
    ]]]]])]);

    $missing = VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => 'Hello :name.'])
        ->create(['group' => 'messages', 'key' => 'hello']);
    $flagged = VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => 'Goodbye', 'fr' => '🚩Goodbye'])
        ->create(['group' => 'messages', 'key' => 'goodbye']);
    $complete = VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => 'Ready', 'fr' => 'Prêt'])
        ->create(['group' => 'messages', 'key' => 'ready']);
    $blank = VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => 'Optional note', 'fr' => ''])
        ->create(['group' => 'messages', 'key' => 'note']);
    $orphan = VoxTranslation::factory()
        ->orphan()
        ->approved()
        ->withValues(['en' => 'Old', 'fr' => ''])
        ->create(['group' => 'messages', 'key' => 'old']);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/bulk-translate', [
            'ids' => [$missing->id, $flagged->id, $complete->id, $blank->id, $orphan->id],
        ])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('bulk_translation', [
            'translations' => 2,
            'values' => 2,
            'remaining_ids' => [],
            'failure' => null,
        ]);

    expect($missing->values()->where('locale', 'fr')->value('value'))->toBe('Bonjour :name.')
        ->and($missing->fresh()->status)->toBe('pending')
        ->and($flagged->values()->where('locale', 'fr')->value('value'))->toBe('Au revoir')
        ->and($flagged->fresh()->status)->toBe('pending')
        ->and($complete->values()->where('locale', 'fr')->value('value'))->toBe('Prêt')
        ->and($complete->fresh()->status)->toBe('approved')
        ->and($blank->values()->where('locale', 'fr')->value('value'))->toBe('')
        ->and($blank->fresh()->status)->toBe('approved')
        ->and($orphan->values()->where('locale', 'fr')->value('value'))->toBe('')
        ->and($orphan->fresh()->status)->toBe('approved')
        ->and(VoxAudit::query()
            ->where('action', 'translations-bulk-translated')
            ->where('context->translations', 2)
            ->where('context->values', 2)
            ->exists())->toBeTrue();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request['instructions'], 'return only a JSON object')
        && json_decode($request['input'], true) === [
            '1' => ['text' => 'Hello __LARAVEL_PLACEHOLDER_0__.', 'target' => 'French (fr)'],
            '2' => ['text' => 'Goodbye', 'target' => 'French (fr)'],
        ]);
});

it('keeps completed bulk translations as drafts and reports why it stopped when the AI provider fails', function (): void {
    $this->withoutVoxCsrfMiddleware();

    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');

    Http::fakeSequence()
        ->push(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"1": "Premier"}']]]]])
        ->push(['error' => ['message' => 'You exceeded your current quota.', 'type' => 'insufficient_quota']], 429);

    $first = VoxTranslation::factory()->approved()->withValues(['en' => 'First'])->create(['group' => 'messages', 'key' => 'a']);
    $second = VoxTranslation::factory()->approved()->withValues(['en' => 'Second'])->create(['group' => 'messages', 'key' => 'b']);
    $third = VoxTranslation::factory()->approved()->withValues(['en' => 'Third'])->create(['group' => 'messages', 'key' => 'c']);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/bulk-translate', ['ids' => [$first->id, $second->id, $third->id]])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('bulk_translation', [
            'translations' => 1,
            'values' => 1,
            'remaining_ids' => [],
            'failure' => 'OpenAI request failed (HTTP 429): You exceeded your current quota.',
        ]);

    $saved = $first->values()->where('locale', 'fr')->sole();

    expect($saved->value)->toBe('Premier')
        ->and($saved->is_approved)->toBeFalse()
        ->and($first->fresh()->status)->toBe('pending')
        ->and($second->values()->where('locale', 'fr')->exists())->toBeFalse()
        ->and($third->values()->where('locale', 'fr')->exists())->toBeFalse()
        ->and($second->fresh()->status)->toBe('approved')
        ->and(VoxAudit::query()->where('action', 'translations-bulk-translated')->where('context->values', 1)->exists())->toBeTrue();

    Http::assertSentCount(2);
});

it('saves nothing and reports the provider message when the first bulk translation fails', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    Http::fake(['*' => Http::response(['error' => ['message' => 'You exceeded your current quota.']], 429)]);

    $translation = VoxTranslation::factory()->approved()->withValues(['en' => 'First'])->create();

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/bulk-translate', ['ids' => [$translation->id]])
        ->assertInertiaFlash('bulk_translation.values', 0)
        ->assertInertiaFlash('bulk_translation.failure', 'OpenAI request failed (HTTP 429): You exceeded your current quota.');

    expect($translation->values()->where('locale', 'fr')->exists())->toBeFalse()
        ->and(VoxAudit::query()->where('action', 'translations-bulk-translated')->exists())->toBeFalse();
});

it('protects Laravel placeholders when translating from the management UI', function (): void {
    $this->withoutVoxCsrfMiddleware();

    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    config()->set('vox.translate.model', 'gpt-5.4-mini');

    Http::fake([
        '*' => Http::response([
            'output' => [
                [
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Bonjour __LARAVEL_PLACEHOLDER_0__.',
                    ]],
                ],
            ],
        ]),
    ]);

    $translation = VoxTranslation::factory()
        ->withValues(['en' => 'Hello :name.', 'fr' => ''])
        ->create(['group' => 'messages', 'key' => 'greeting']);

    $this->from('/vox/manage')
        ->post("/vox/manage/translations/{$translation->id}/translate", [
            'locales' => ['fr'],
            'base_value' => 'Hello :name.',
        ])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('translated_values.fr', 'Bonjour :name.');

    Http::assertSent(fn (Request $request): bool => $request['input']
        === 'Hello __LARAVEL_PLACEHOLDER_0__.');
});

it('translates one key into every locale in a single request', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.locales.values', ['en', 'fr', 'de']);
    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    Http::fake(['*' => Http::response(['output' => [['type' => 'message', 'content' => [[
        'type' => 'output_text',
        'text' => json_encode(['1-de' => 'Hallo __LARAVEL_PLACEHOLDER_0__', '2-fr' => 'Bonjour __LARAVEL_PLACEHOLDER_0__']),
    ]]]]])]);

    $translation = VoxTranslation::factory()->withValues(['en' => 'Hello :name'])->create(['group' => 'messages', 'key' => 'greeting']);

    $this->from('/vox/manage')
        ->post("/vox/manage/translations/{$translation->id}/translate", ['locales' => ['fr', 'de']])
        ->assertInertiaFlash('translated_values', ['de' => 'Hallo :name', 'fr' => 'Bonjour :name']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request['instructions'], "each item's target language")
        && str_contains($request['instructions'], 'write every translation in the language of its own ID')
        && array_map(fn (array $item): string => $item['target'], json_decode($request['input'], true)) === ['1-de' => 'German (de)', '2-fr' => 'French (fr)']);
});

it('AI translates draft dynamic values before creating the translation', function (): void {
    $this->withoutVoxCsrfMiddleware();

    config()->set('vox.translate.driver', LocaleProvisionTranslationDriver::class);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-draft', [
            'locales' => ['fr'],
            'base_value' => 'Administrator',
            'key' => 'enums.user_roles.admin',
        ])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('translated_values.fr', 'fr: Administrator');

    expect(VoxTranslation::query()->count())->toBe(0);
});

it('skips unusable sources in bulk AI translation using the shared eligibility rules', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    config()->set('vox.parse.missing_translation_prefix', 'TODO:');
    Http::fake();
    $ids = [];
    foreach (['empty' => '', 'flagged' => 'TODO:source', 'snake_key' => 'snake_key'] as $key => $source) {
        $ids[] = VoxTranslation::factory()->withValues(['en' => $source, 'fr' => ''])
            ->create(['group' => 'messages', 'key' => $key])->id;
    }
    $this->from('/vox/manage')->post('/vox/manage/translations/bulk-translate', ['ids' => $ids])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('bulk_translation', [
            'translations' => 0,
            'values' => 0,
            'remaining_ids' => [],
            'failure' => null,
        ]);
    Http::assertNothingSent();
});

it('translates the missing values of one locale as drafts in batches', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.locales.values', ['en', 'fr', 'de']);
    config()->set('vox.translate.driver', LocaleProvisionTranslationDriver::class);

    $missing = collect(range(1, 27))->map(fn (int $index): VoxTranslation => VoxTranslation::factory()
        ->approved()
        ->withValues($index % 2 === 0 ? ['en' => "Value {$index}", 'fr' => "🚩Value {$index}"] : ['en' => "Value {$index}"])
        ->create(['group' => 'messages', 'key' => "key{$index}"]));
    $complete = VoxTranslation::factory()->approved()->withValues(['en' => 'Ready', 'fr' => 'Prêt'])->create(['group' => 'messages', 'key' => 'ready']);
    $blank = VoxTranslation::factory()->approved()->withValues(['en' => 'Note', 'fr' => ''])->create(['group' => 'messages', 'key' => 'note']);
    $followsDefault = VoxTranslation::factory()->approved()->withValues(['en' => 'Brand'])->create(['group' => 'messages', 'key' => 'brand']);
    app(TranslationFallbackRules::class)->save('fr', 'key', 'default', 'messages', 'brand');

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr'])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('locale_translation.translated', 25)
        ->assertInertiaFlash('locale_translation.total', 27)
        ->assertInertiaFlash('locale_translation.next_after_id', $missing[24]->id);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr', 'after_id' => $missing[24]->id])
        ->assertInertiaFlash('locale_translation.translated', 2)
        ->assertInertiaFlash('locale_translation.total', null)
        ->assertInertiaFlash('locale_translation.next_after_id', null);

    expect($missing->every(fn (VoxTranslation $translation): bool => str_starts_with((string) $translation->values()->where('locale', 'fr')->value('value'), 'fr: Value')))->toBeTrue()
        ->and($missing[0]->fresh()->status)->toBe('pending')
        ->and($missing[0]->values()->where('locale', 'fr')->value('is_pending_publish'))->toBeTruthy()
        ->and($missing[0]->values()->where('locale', 'de')->exists())->toBeFalse()
        ->and($complete->values()->where('locale', 'fr')->value('value'))->toBe('Prêt')
        ->and($blank->values()->where('locale', 'fr')->value('value'))->toBe('')
        ->and($followsDefault->values()->where('locale', 'fr')->exists())->toBeFalse()
        ->and(VoxAudit::query()->where('action', 'locale-translated')->count())->toBe(2);
});

it('hands the unreached selection back once a bulk request spends its time budget', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', SlowTranslationDriver::class);

    $translations = collect(range(1, 4))->map(fn (int $index): VoxTranslation => VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => "Value {$index}"])
        ->create(['group' => 'messages', 'key' => "key{$index}"]));

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/bulk-translate', ['ids' => $translations->pluck('id')->reverse()->values()->all()])
        ->assertRedirect('/vox/manage')
        ->assertInertiaFlash('bulk_translation', [
            'translations' => 2,
            'values' => 2,
            'remaining_ids' => [$translations[2]->id, $translations[3]->id],
            'failure' => null,
        ]);

    expect($translations[1]->values()->where('locale', 'fr')->value('value'))->toBe('fr: Value 2')
        ->and($translations[2]->values()->where('locale', 'fr')->exists())->toBeFalse();
});

it('ends a locale batch early once the request spends its time budget', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', SlowTranslationDriver::class);

    $translations = collect(range(1, 4))->map(fn (int $index): VoxTranslation => VoxTranslation::factory()
        ->approved()
        ->withValues(['en' => "Value {$index}"])
        ->create(['group' => 'messages', 'key' => "key{$index}"]));

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr'])
        ->assertInertiaFlash('locale_translation.translated', 2)
        ->assertInertiaFlash('locale_translation.total', 4)
        ->assertInertiaFlash('locale_translation.next_after_id', $translations[1]->id);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr', 'after_id' => $translations[1]->id])
        ->assertInertiaFlash('locale_translation.translated', 2)
        ->assertInertiaFlash('locale_translation.next_after_id', null);

    expect($translations[3]->values()->where('locale', 'fr')->value('value'))->toBe('fr: Value 4');
});

it('keeps completed locale translations and reports why it stopped when the AI provider fails', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', 'openai');
    config()->set('vox.translate.providers.openai.api_key', 'test-key');
    Http::fakeSequence()
        ->push(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"1": "Premier"}']]]]])
        ->push(['error' => ['message' => 'You exceeded your current quota.']], 429);
    $first = VoxTranslation::factory()->approved()->withValues(['en' => 'First'])->create(['group' => 'messages', 'key' => 'a']);
    $second = VoxTranslation::factory()->approved()->withValues(['en' => 'Second'])->create(['group' => 'messages', 'key' => 'b']);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr'])
        ->assertInertiaFlash('locale_translation.translated', 1)
        ->assertInertiaFlash('locale_translation.next_after_id', null)
        ->assertInertiaFlash('locale_translation.failure', 'OpenAI request failed (HTTP 429): You exceeded your current quota.');

    expect($first->values()->where('locale', 'fr')->value('value'))->toBe('Premier')
        ->and($second->values()->where('locale', 'fr')->exists())->toBeFalse();
});

it('rejects locale translation for the base locale and unknown locales', function (string $locale, string $driver, string $message): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', $driver);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => $locale])
        ->assertRedirect('/vox/manage')
        ->assertSessionHasErrors(['translate' => $message]);
})->with([
    'base locale' => ['en', LocaleProvisionTranslationDriver::class, 'Choose a target locale to translate.'],
    'unknown locale' => ['xx', LocaleProvisionTranslationDriver::class, 'Choose a target locale to translate.'],
]);

it('rejects locale translation when AI translation is not configured', function (): void {
    $this->withoutVoxCsrfMiddleware();
    config()->set('vox.translate.driver', 'null');
    $translation = VoxTranslation::factory()->approved()->withValues(['en' => 'First'])->create(['group' => 'messages', 'key' => 'a']);

    $this->from('/vox/manage')
        ->post('/vox/manage/translations/translate-locale', ['locale' => 'fr'])
        ->assertSessionHasErrors('translate');

    expect($translation->values()->where('locale', 'fr')->exists())->toBeFalse();
});

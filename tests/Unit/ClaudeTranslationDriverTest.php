<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use KeypointSolutions\LaravelVox\Ai\AiAvailability;
use KeypointSolutions\LaravelVox\Ai\AiModelDiscovery;
use KeypointSolutions\LaravelVox\Ai\AiProviderException;
use KeypointSolutions\LaravelVox\Ai\ClaudeAiClient;
use KeypointSolutions\LaravelVox\Ai\ClaudeModelCatalog;
use KeypointSolutions\LaravelVox\Translation\Drivers\ClaudeTranslationDriver;
use KeypointSolutions\LaravelVox\Translation\Drivers\TranslationDriverFactory;

beforeEach(function (): void {
    config()->set('vox.translate.driver', 'claude');
    config()->set('vox.translate.providers.anthropic.api_key', 'test-key');
    config()->set('vox.translate.model', 'claude-haiku-5-5');
    config()->set('vox.translate.prompt', 'Translate :text from :source to :target.');
    config()->set('vox.translate.guidance', '');
    config()->set('vox.translate.terms', ['do_not_translate' => [], 'fixed' => []]);
    config()->set('vox.translate.use_context', false);
});

function claudeReply(string $text, string $stopReason = 'end_turn'): array
{
    return [
        'type' => 'message',
        'role' => 'assistant',
        'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'abc'],
            ['type' => 'text', 'text' => $text],
        ],
        'stop_reason' => $stopReason,
    ];
}

it('is the driver the factory returns for the claude setting and is reported as available', function (): void {
    expect(app(TranslationDriverFactory::class)->make())->toBeInstanceOf(ClaudeTranslationDriver::class)
        ->and(app(AiAvailability::class)->available())->toBeTrue()
        ->and(app(AiAvailability::class)->canChoose())->toBeTrue();

    config()->set('vox.translate.providers.anthropic.api_key', null);

    expect(app(AiAvailability::class)->reason())->toBe('AI translation is not configured. Add the Anthropic API key to use it.');
});

it('sends a Messages API request and reads the text after any thinking block', function (): void {
    Http::fake(['*' => Http::response(claudeReply('Bonjour __LARAVEL_PLACEHOLDER_0__.'))]);

    expect(app(ClaudeTranslationDriver::class)->translate('Hello :name.', 'en', 'fr'))->toBe('Bonjour :name.');

    Http::assertSent(fn (Request $request): bool => $request->url() === ClaudeAiClient::MESSAGES_ENDPOINT
        && $request->hasHeader('x-api-key', 'test-key')
        && $request->hasHeader('anthropic-version', '2023-06-01')
        && $request['model'] === 'claude-haiku-5-5'
        && $request['max_tokens'] === 16000
        && $request['output_config'] === ['effort' => 'low']
        && ! isset($request['thinking'], $request['temperature'])
        && str_contains($request['system'], 'Preserve every token exactly.')
        && $request['messages'] === [['role' => 'user', 'content' => 'Hello __LARAVEL_PLACEHOLDER_0__.']]);
});

it('falls back to the default Claude model when the saved model belongs to another provider', function (): void {
    config()->set('vox.translate.model', 'gpt-6-luna');
    Http::fake(['*' => Http::response(claudeReply('Bonjour'))]);

    app(ClaudeTranslationDriver::class)->translate('Hello', 'en', 'fr');

    Http::assertSent(fn (Request $request): bool => $request['model'] === ClaudeModelCatalog::DEFAULT_MODEL);
});

it('asks for low effort only from models that accept an effort level', function (string $model, ?string $effort): void {
    expect((new ClaudeModelCatalog)->translationEffort($model))->toBe($effort);
})->with([
    ['claude-haiku-5-5', 'low'],
    ['claude-sonnet-5-5', 'low'],
    ['claude-opus-5-5', 'low'],
    ['claude-fable-5-1', 'low'],
    ['claude-opus-4-8', 'low'],
    ['claude-haiku-4-5', null],
    ['claude-sonnet-4-5', null],
]);

it('reports provider failures with the provider message', function (): void {
    Http::fake(['*' => Http::response([
        'type' => 'error',
        'error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API.'],
    ], 400)]);

    expect(fn () => app(ClaudeTranslationDriver::class)->translate('Hello', 'en', 'fr'))
        ->toThrow(AiProviderException::class, 'Claude request failed (HTTP 400): Your credit balance is too low to access the Anthropic API.');
});

it('rejects refused, truncated and empty replies', function (array $reply, string $message): void {
    Http::fake(['*' => Http::response($reply)]);

    expect(fn () => app(ClaudeTranslationDriver::class)->translate('Hello', 'en', 'fr'))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'refusal' => [claudeReply('', 'refusal'), 'Claude declined to process this text.'],
    'max tokens' => [claudeReply('Bonj', 'max_tokens'), 'Claude stopped before finishing'],
    'no text' => [['content' => [], 'stop_reason' => 'end_turn'], 'Claude response did not contain a translation.'],
]);

it('chooses between two wordings and accepts JSON wrapped in a code fence', function (): void {
    Http::fake(['*' => Http::response(claudeReply("```json\n{\"choice\": \"incoming\", \"reason\": \"Incoming is translated.\"}\n```"))]);

    $choice = app(ClaudeTranslationDriver::class)->choose([
        'local' => '🚩Hello', 'incoming' => 'Bonjour', 'locale' => 'fr', 'default_locale' => 'en',
        'default_value' => 'Hello', 'key' => 'messages.hello', 'missing_prefix' => '🚩',
    ]);

    expect($choice)->toBe(['choice' => 'incoming', 'reason' => 'Incoming is translated.']);
});

it('lists the Claude models the account offers, following pagination', function (): void {
    Http::fakeSequence()
        ->push(['data' => [
            ['id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5'],
            ['id' => 'claude-haiku-5-5', 'display_name' => 'Claude Haiku 5.5'],
        ], 'has_more' => true, 'last_id' => 'claude-haiku-5-5'])
        ->push(['data' => [
            ['id' => 'claude-sonnet-5', 'display_name' => 'Claude Sonnet 5'],
        ], 'has_more' => false, 'last_id' => 'claude-sonnet-5']);

    $result = app(AiModelDiscovery::class)->discover(refresh: true);

    expect($result['provider'])->toBe(['id' => 'claude', 'label' => 'Claude', 'credentials_set' => true])
        ->and($result['status'])->toBe('connected')
        ->and($result['model'])->toBe('claude-haiku-5-5')
        ->and($result['models'])->toBe([
            ['value' => 'claude-haiku-5-5', 'label' => 'Claude Haiku 5.5 · Recommended', 'available' => true],
            ['value' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5 · Highest quality', 'available' => true],
            ['value' => 'claude-sonnet-5', 'label' => 'Claude Sonnet 5', 'available' => true],
        ]);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), ClaudeAiClient::MODELS_ENDPOINT)
        && $request->hasHeader('x-api-key', 'test-key'));
});

it('translates several texts in one request and retries an item whose placeholders were lost', function (): void {
    Http::fakeSequence()
        ->push(claudeReply("```json\n".json_encode([
            '1-fr' => 'Bonjour __LARAVEL_PLACEHOLDER_0__',
            '2-fr' => 'Au revoir',
            '3-de' => 'Hallo',
        ])."\n```"))
        ->push(claudeReply('Hallo __LARAVEL_PLACEHOLDER_0__'));

    $results = app(ClaudeTranslationDriver::class)->translateMany([
        'hello' => ['text' => 'Hello :name', 'target' => 'fr'],
        'bye' => ['text' => 'Goodbye', 'target' => 'fr'],
        'hello.de' => ['text' => 'Hello :name', 'target' => 'de'],
    ], 'en');

    expect($results)->toBe(['hello' => 'Bonjour :name', 'bye' => 'Au revoir', 'hello.de' => 'Hallo :name']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request['system'], 'mapping every ID to its translated text')
        && str_contains($request['system'], 'Preserve every token exactly.')
        && json_decode($request['messages'][0]['content'], true) === [
            '1-fr' => ['text' => 'Hello __LARAVEL_PLACEHOLDER_0__', 'target' => 'French (fr)'],
            '2-fr' => ['text' => 'Goodbye', 'target' => 'French (fr)'],
            '3-de' => ['text' => 'Hello __LARAVEL_PLACEHOLDER_0__', 'target' => 'German (de)'],
        ]);
});

it('reports a failed retry and leaves later garbled items out of a batch', function (): void {
    Http::fakeSequence()
        ->push(claudeReply(json_encode(['2' => 'Deux'])))
        ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529);

    $results = app(ClaudeTranslationDriver::class)->translateMany([
        ['text' => 'One', 'target' => 'fr'],
        ['text' => 'Two', 'target' => 'fr'],
        ['text' => 'Three', 'target' => 'fr'],
    ], 'en');

    expect(array_keys($results))->toBe([0, 1])
        ->and($results[0])->toBeInstanceOf(AiProviderException::class)
        ->and($results[1])->toBe('Deux');

    Http::assertSentCount(2);
});

it('never shifts a batch reply onto the neighbouring locale', function (string $reply, array $expected, int $requests): void {
    Http::fake(function (Request $request) use ($reply) {
        $single = ! str_contains($request['system'], 'JSON object of items');

        return Http::response(claudeReply($single ? 'retried alone' : $reply));
    });

    $results = app(ClaudeTranslationDriver::class)->translateMany([
        'ar' => ['text' => 'Start your day', 'target' => 'ar'],
        'de' => ['text' => 'Start your day', 'target' => 'de'],
        'es' => ['text' => 'Start your day', 'target' => 'es'],
    ], 'en');

    expect($results)->toBe($expected);
    Http::assertSentCount($requests);
})->with([
    'ids with locale codes' => ['{"1-ar":"ابدأ يومك","2-de":"Beginne deinen Tag","3-es":"Empieza tu día"}', ['ar' => 'ابدأ يومك', 'de' => 'Beginne deinen Tag', 'es' => 'Empieza tu día'], 1],
    'bare numbers' => ['{"1":"ابدأ يومك","2":"Beginne deinen Tag","3":"Empieza tu día"}', ['ar' => 'ابدأ يومك', 'de' => 'Beginne deinen Tag', 'es' => 'Empieza tu día'], 1],
    'a list in item order' => ['["ابدأ يومك","Beginne deinen Tag","Empieza tu día"]', ['ar' => 'ابدأ يومك', 'de' => 'Beginne deinen Tag', 'es' => 'Empieza tu día'], 1],
    'first item left out' => ['{"2-de":"Beginne deinen Tag","3-es":"Empieza tu día"}', ['ar' => 'retried alone', 'de' => 'Beginne deinen Tag', 'es' => 'Empieza tu día'], 3],
    'german text under the arabic id' => ['{"1-ar":"Beginne deinen Tag","2-de":"Beginne deinen Tag","3-es":"Empieza tu día"}', ['ar' => 'retried alone', 'de' => 'Beginne deinen Tag', 'es' => 'Empieza tu día'], 3],
]);

it('refuses a list reply whose length does not match the batch', function (): void {
    Http::fake(['*' => Http::response(claudeReply('["Beginne deinen Tag","Empieza tu día"]'))]);

    app(ClaudeTranslationDriver::class)->translateMany([
        ['text' => 'Start your day', 'target' => 'ar'],
        ['text' => 'Start your day', 'target' => 'de'],
        ['text' => 'Start your day', 'target' => 'es'],
    ], 'en');
})->throws(RuntimeException::class, 'does not match the requested items');

it('asks once more when a single translation comes back in the wrong script and keeps the second reply', function (): void {
    Http::fakeSequence()
        ->push(claudeReply('Beginne deinen Tag'))
        ->push(claudeReply('ابدأ يومك'));

    expect(app(ClaudeTranslationDriver::class)->translate('Start your day', 'en', 'ar'))->toBe('ابدأ يومك');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request['system'], 'from English (en) to Arabic (ar)'));
    Http::assertSent(fn (Request $request): bool => str_contains($request['system'], 'An earlier attempt was not written in Arabic (ar).'));
});

it('accepts wording that legitimately stays in the source script', function (string $reply, int $requests): void {
    Http::fake(['*' => Http::response(claudeReply($reply))]);

    expect(app(ClaudeTranslationDriver::class)->translate('Fitbit Charge', 'en', 'ar'))->toBe($reply);

    Http::assertSentCount($requests);
})->with([
    'unchanged product name' => ['Fitbit Charge', 1],
    'still latin after asking again' => ['Fitbit Charge 5', 2],
]);

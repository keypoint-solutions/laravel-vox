<?php

namespace KeypointSolutions\LaravelVox\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use KeypointSolutions\LaravelVox\Ai\AiAvailability;
use KeypointSolutions\LaravelVox\Translation\Locales\LocaleProvisioner;
use KeypointSolutions\LaravelVox\Translation\Locales\VoxLocaleCatalog;
use KeypointSolutions\LaravelVox\Translation\Locales\VoxLocaleResolver;
use Throwable;

class ProvisionLocaleController
{
    /**
     * Add a language. AI translation is not run here: the page is told which locale to translate and repeats short
     * translation requests, so the work survives proxy and PHP time limits.
     */
    public function __invoke(
        Request $request,
        VoxLocaleResolver $localeResolver,
        VoxLocaleCatalog $localeCatalog,
        LocaleProvisioner $provisioner,
        AiAvailability $ai,
    ): RedirectResponse {
        $validated = $request->validate([
            'locale' => ['required', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/D'],
            'auto_translate' => ['sometimes', 'boolean'],
            'use_default' => ['sometimes', 'boolean'],
        ], [
            'locale.regex' => 'Enter a locale code such as de, pt_BR, or zh_Hant.',
        ]);
        $locale = $localeResolver->normalizeLocaleCode($validated['locale']);

        if (! $localeResolver->canProvision($locale)) {
            throw ValidationException::withMessages([
                'locale' => "Locale [{$locale}] is already defined.",
            ]);
        }

        $useDefault = (bool) ($validated['use_default'] ?? false);
        $autoTranslate = ! $useDefault && (bool) ($validated['auto_translate'] ?? false);

        if ($autoTranslate && ! $ai->available()) {
            throw ValidationException::withMessages([
                'auto_translate' => 'Configure an AI translation driver before using automatic translation.',
            ]);
        }

        try {
            $result = $provisioner->provision($locale, false, $useDefault);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->back()->withErrors(['locale' => $exception->getMessage()]);
        }

        $name = $localeCatalog->displayName($result->locale);
        $warning = $localeResolver->isDeclared($result->locale) ? '' : ' '.$localeCatalog->warning($result->locale);

        if ($useDefault) {
            return Inertia::flash('success', "Added {$name} ({$result->locale}) using default language wording. Publish to create its language files.{$warning}")->back();
        }

        if ($autoTranslate) {
            return Inertia::flash(
                'success',
                "Added {$name} ({$result->locale}) with {$result->values} values marked for translation. "
                    .'AI translation runs from this page and saves drafts for review.'.$warning
            )->flash('translate_locale', $result->locale)->back();
        }

        return Inertia::flash(
            'success',
            "Added {$name} ({$result->locale}) with {$result->values} values marked for translation.{$warning}"
        )->back();
    }
}

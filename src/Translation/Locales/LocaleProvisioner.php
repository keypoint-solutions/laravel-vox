<?php

namespace KeypointSolutions\LaravelVox\Translation\Locales;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use KeypointSolutions\LaravelVox\Models\VoxTranslation;
use KeypointSolutions\LaravelVox\Models\VoxTranslationRule;
use KeypointSolutions\LaravelVox\Models\VoxTranslationValue;
use KeypointSolutions\LaravelVox\Support\VoxAuditLogger;
use KeypointSolutions\LaravelVox\Support\VoxConfig;
use KeypointSolutions\LaravelVox\Support\VoxMutationLock;
use KeypointSolutions\LaravelVox\Support\VoxSettingsRepository;
use KeypointSolutions\LaravelVox\Translation\Drivers\TranslationBatcher;
use KeypointSolutions\LaravelVox\Translation\Drivers\TranslationDriver;
use KeypointSolutions\LaravelVox\Translation\Drivers\TranslationDriverFactory;
use KeypointSolutions\LaravelVox\Translation\Files\TranslationFileRepository;
use KeypointSolutions\LaravelVox\Translation\Files\TranslationFileTransaction;
use KeypointSolutions\LaravelVox\Translation\Files\TranslationGroupFormat;
use KeypointSolutions\LaravelVox\Translation\Publishing\FrontendTranslationArtifacts;
use KeypointSolutions\LaravelVox\Translation\Sync\TranslationDatabaseSynchronizer;
use KeypointSolutions\LaravelVox\Translation\TranslationEligibility;
use KeypointSolutions\LaravelVox\Translation\TranslationFallbackRules;
use RuntimeException;
use Throwable;

class LocaleProvisioner
{
    /**
     * The provider failure that stopped AI translation part-way; later values are flagged for translation instead.
     */
    private ?Throwable $translationFailure = null;

    public function __construct(
        private TranslationFileRepository $files,
        private TranslationDatabaseSynchronizer $synchronizer,
        private TranslationDriverFactory $driverFactory,
        private FrontendTranslationArtifacts $frontendArtifacts,
        private VoxLocaleResolver $localeResolver,
        private VoxSettingsRepository $settings,
        private VoxAuditLogger $auditLogger,
        private TranslationBatcher $batcher,
    ) {}

    public function provision(string $locale, bool $autoTranslate = false, bool $useDefault = false): LocaleProvisionResult
    {
        return app(VoxMutationLock::class)->run(
            fn (): LocaleProvisionResult => $this->provisionUsing($locale, $autoTranslate, $useDefault),
            'adding locale '.$locale
        );
    }

    private function provisionUsing(string $locale, bool $autoTranslate, bool $useDefault): LocaleProvisionResult
    {
        $locale = $this->localeResolver->normalizeLocaleCode($locale);

        if ($locale === '') {
            throw new RuntimeException('Enter a valid locale code such as de, pt_BR, or zh_Hant.');
        }

        if (! $this->localeResolver->canProvision($locale)) {
            throw new RuntimeException("Locale [{$locale}] is already defined.");
        }

        $locales = $this->localeResolver->managedLocales();
        $baseLocale = $this->localeResolver->resolveBaseLocale($locales);
        $groups = $this->files->groups($baseLocale);
        $jsonNamespaces = $this->files->jsonNamespaces($baseLocale);

        if ($groups === [] && $jsonNamespaces === []) {
            throw new RuntimeException("The source locale [{$baseLocale}] does not contain any PHP or JSON translation files.");
        }

        $this->assertTargetIsEmpty($locale, $groups, $jsonNamespaces);

        if ($useDefault) {
            return app(TranslationFileTransaction::class)->run(fn (): LocaleProvisionResult => VoxConfig::connection()->transaction(function () use ($locale, $baseLocale): LocaleProvisionResult {
                $clearedRules = $this->clearStaleFallbackRules($locale);
                if (! $this->synchronizer->coversLocale($baseLocale)) {
                    $this->synchronizer->sync();
                }
                if (! $this->settings->save(['provisioned_locales' => array_values(array_unique([...$this->settings->provisionedLocales(), $locale]))])) {
                    throw new RuntimeException('Settings storage is unavailable. Run the Laravel Vox migrations and try again.');
                }
                app(TranslationFallbackRules::class)->save($locale, 'locale', 'default');
                $count = $this->createFollowingValues($locale);
                $this->auditLogger->record('locale-provisioned', ['locale' => $locale, 'source_locale' => $baseLocale, 'use_default' => true, 'values' => $count, 'cleared_fallback_rules' => $clearedRules]);

                return new LocaleProvisionResult($locale, 0, $count, 0);
            }));
        }

        $stagingPath = storage_path('vox/provision-'.Str::uuid());
        $stagedFiles = $this->files->forPath($stagingPath);
        $driver = $autoTranslate ? $this->driverFactory->make() : null;
        $this->translationFailure = null;
        $valueCount = 0;
        $translatedValueCount = 0;
        $installedFiles = [];
        $runtimeArtifactPath = $this->frontendArtifacts->pathForLocale($locale);
        $previousRuntimeArtifact = File::isFile($runtimeArtifactPath)
            ? File::get($runtimeArtifactPath)
            : null;

        File::ensureDirectoryExists($stagingPath);

        try {
            foreach ($groups as $group) {
                $values = $this->prepareValues(
                    $this->files->loadGroup($baseLocale, $group),
                    $group,
                    $baseLocale,
                    $locale,
                    $driver,
                    $valueCount,
                    $translatedValueCount,
                );

                $stagedFiles->saveGroup(
                    $locale,
                    $group,
                    app(TranslationGroupFormat::class)->normalize($values),
                    [],
                    $this->files->loadLineComments($baseLocale, $group),
                    array_values($this->files->loadObsoleteComments($baseLocale, $group))
                );
            }

            foreach ($jsonNamespaces as $namespace) {
                $label = $namespace === null ? 'json' : $namespace.'::json';
                $values = $this->prepareValues(
                    $this->files->loadJson($baseLocale, $namespace),
                    $label,
                    $baseLocale,
                    $locale,
                    $driver,
                    $valueCount,
                    $translatedValueCount,
                );

                $stagedFiles->saveJson($locale, $values, $namespace);
            }

            $stagedPaths = collect(File::allFiles($stagingPath))
                ->map(fn (\SplFileInfo $file): string => $file->getPathname())
                ->values()
                ->all();

            app(TranslationFileTransaction::class)->run(fn () => VoxConfig::connection()
                ->transaction(function () use (
                    $stagedPaths,
                    $stagingPath,
                    $locale,
                    $baseLocale,
                    $autoTranslate,
                    $valueCount,
                    $translatedValueCount,
                    &$installedFiles,
                ): void {
                    $clearedRules = $this->clearStaleFallbackRules($locale);

                    foreach ($stagedPaths as $stagedPath) {
                        $relativePath = substr(
                            $stagedPath,
                            strlen(rtrim($stagingPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
                        );
                        $destination = $this->files->langPath().DIRECTORY_SEPARATOR.$relativePath;

                        if (File::exists($destination)) {
                            throw new RuntimeException("Locale file [{$relativePath}] already exists.");
                        }

                        app(TranslationFileTransaction::class)->replace($destination, File::get($stagedPath));

                        $installedFiles[] = $destination;
                    }

                    $provisionedLocales = array_values(array_unique(array_merge(
                        $this->settings->provisionedLocales(),
                        [$locale]
                    )));

                    if (! $this->settings->save(['provisioned_locales' => $provisionedLocales])) {
                        throw new RuntimeException(
                            'Settings storage is unavailable. Run the Laravel Vox migrations and try again.'
                        );
                    }

                    $imported = $this->synchronizer->importLocale($locale);

                    $this->auditLogger->record('locale-provisioned', [
                        'locale' => $locale,
                        'source_locale' => $baseLocale,
                        'files' => count($stagedPaths),
                        'values' => $valueCount,
                        'translated_values' => $translatedValueCount,
                        'auto_translated' => $autoTranslate,
                        'full_sync' => $imported === null,
                        'cleared_fallback_rules' => $clearedRules,
                    ]);
                }));

            return new LocaleProvisionResult(
                $locale,
                count($stagedPaths),
                $valueCount,
                $translatedValueCount,
                $this->translationFailure?->getMessage(),
            );
        } catch (Throwable $exception) {
            File::delete($installedFiles);
            $this->removeTargetDirectories($locale, $groups);

            if ($previousRuntimeArtifact === null) {
                File::delete($runtimeArtifactPath);
            } else {
                File::ensureDirectoryExists(dirname($runtimeArtifactPath));
                File::put($runtimeArtifactPath, $previousRuntimeArtifact);
            }

            throw $exception;
        } finally {
            File::deleteDirectory($stagingPath);
        }
    }

    /**
     * Give every active translation an empty, approved value in a locale that follows the base language, keeping
     * values the locale already has.
     *
     * @return int The number of active translations.
     */
    private function createFollowingValues(string $locale): int
    {
        $existing = VoxTranslationValue::query()->where('locale', $locale)->toBase()->pluck('translation_id')->flip();
        $timestamp = now()->toDateTimeString();
        $count = 0;

        VoxTranslation::query()
            ->where('is_pending_delete', false)
            ->where('is_orphan', false)
            ->toBase()
            ->select('id')
            ->chunkById(200, function ($translations) use ($existing, $locale, $timestamp, &$count): void {
                $rows = [];

                foreach ($translations as $translation) {
                    $count++;

                    if (! $existing->has($translation->id)) {
                        $rows[] = [
                            'translation_id' => $translation->id,
                            'locale' => $locale,
                            'value' => '',
                            'is_approved' => true,
                            'is_pending_publish' => false,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ];
                    }
                }

                if ($rows !== []) {
                    VoxTranslationValue::query()->insert($rows);
                }
            });

        return $count;
    }

    /**
     * Flag every source value for translation, then replace the flags with AI translations, batch by batch, until the
     * values are done or a batch fails.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function prepareValues(
        array $values,
        string $group,
        string $sourceLocale,
        string $targetLocale,
        ?TranslationDriver $driver,
        int &$valueCount,
        int &$translatedValueCount,
    ): array {
        $items = [];
        $paths = [];
        $prepared = $this->flagValues($values, $group, $targetLocale, $driver !== null, $valueCount, $items, $paths);

        if ($driver === null) {
            return $prepared;
        }

        foreach ($this->batcher->chunk($items) as $batch) {
            if ($this->translationFailure !== null) {
                break;
            }

            foreach ($this->batcher->translate($driver, $batch, $sourceLocale) as $index => $result) {
                if ($result instanceof Throwable) {
                    $this->translationFailure ??= $result;

                    continue;
                }

                $target = &$prepared;

                foreach ($paths[$index] as $segment) {
                    $target = &$target[$segment];
                }

                $target = $result;
                unset($target);
                $translatedValueCount++;
            }
        }

        return $prepared;
    }

    /**
     * Copy the values with each string flagged as missing, collecting the ones AI can translate with their paths.
     *
     * @param  array<string, mixed>  $values
     * @param  array<int, array{text: string, target: string, context: array<string, string>}>  $items
     * @param  array<int, array<int, string>>  $paths
     * @param  array<int, string>  $parentPath
     * @return array<string, mixed>
     */
    private function flagValues(
        array $values,
        string $group,
        string $targetLocale,
        bool $translate,
        int &$valueCount,
        array &$items,
        array &$paths,
        array $parentPath = [],
    ): array {
        $prepared = [];
        $missingPrefix = VoxConfig::missingPrefix();

        foreach ($values as $key => $value) {
            $key = (string) $key;
            $path = [...$parentPath, $key];

            if (is_array($value)) {
                $prepared[$key] = $this->flagValues($value, $group, $targetLocale, $translate, $valueCount, $items, $paths, $path);

                continue;
            }

            if (! is_string($value) || $value === '') {
                $prepared[$key] = $value;

                continue;
            }

            $valueCount++;
            $prepared[$key] = Str::startsWith($value, $missingPrefix) ? $value : $missingPrefix.$value;
            $fullKey = implode('.', $path);

            if ($translate && app(TranslationEligibility::class)->canTranslateSource($fullKey, $value)) {
                $items[] = ['text' => $value, 'target' => $targetLocale, 'context' => ['context' => "Translation key: {$group}.{$fullKey}"]];
                $paths[] = $path;
            }
        }

        return $prepared;
    }

    /**
     * Drop fallback rules left behind for a locale Vox no longer manages, so a stale "follow the default language"
     * choice cannot replace the new locale's flagged values with base language wording.
     */
    private function clearStaleFallbackRules(string $locale): int
    {
        $cleared = VoxTranslationRule::query()->where('locale', $locale)->delete();
        app(TranslationFallbackRules::class)->clear();

        return $cleared;
    }

    /**
     * @param  array<int, string>  $groups
     * @param  array<int, string|null>  $jsonNamespaces
     */
    private function assertTargetIsEmpty(string $locale, array $groups, array $jsonNamespaces): void
    {
        $localePath = $this->files->langPath().DIRECTORY_SEPARATOR.$locale;

        if (File::exists($localePath) || File::exists($this->files->jsonPath($locale))) {
            throw new RuntimeException("Locale [{$locale}] already has language files.");
        }

        foreach ($groups as $group) {
            if (File::exists($this->files->groupPath($locale, $group))) {
                throw new RuntimeException("Locale [{$locale}] already has language files.");
            }
        }

        foreach ($jsonNamespaces as $namespace) {
            if (File::exists($this->files->jsonPath($locale, $namespace))) {
                throw new RuntimeException("Locale [{$locale}] already has language files.");
            }
        }
    }

    /**
     * @param  array<int, string>  $groups
     */
    private function removeTargetDirectories(string $locale, array $groups): void
    {
        $localePath = $this->files->langPath().DIRECTORY_SEPARATOR.$locale;

        if (File::isDirectory($localePath)) {
            File::deleteDirectory($localePath);
        }

        foreach ($groups as $group) {
            if (! str_contains($group, '::')) {
                continue;
            }

            [$namespace] = explode('::', $group, 2);
            $path = $this->files->langPath().DIRECTORY_SEPARATOR.'vendor'
                .DIRECTORY_SEPARATOR.$namespace.DIRECTORY_SEPARATOR.$locale;

            if (File::isDirectory($path)) {
                File::deleteDirectory($path);
            }
        }
    }
}

<?php

namespace KeypointSolutions\LaravelVox\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use KeypointSolutions\LaravelVox\Models\VoxAudit;
use KeypointSolutions\LaravelVox\Models\VoxTranslation;
use KeypointSolutions\LaravelVox\Models\VoxTranslationRule;
use KeypointSolutions\LaravelVox\Support\VoxAuditLogger;
use KeypointSolutions\LaravelVox\Support\VoxConfig;
use KeypointSolutions\LaravelVox\Translation\Locales\VoxLocaleResolver;
use KeypointSolutions\LaravelVox\Translation\Publishing\TranslationPublisher;
use KeypointSolutions\LaravelVox\Translation\Scanning\VoxDynamicKeyRegistry;
use KeypointSolutions\LaravelVox\Translation\TranslationEligibility;
use KeypointSolutions\LaravelVox\Translation\TranslationFallbackRules;

class PublishController
{
    public function __construct(
        private VoxLocaleResolver $localeResolver,
        private VoxDynamicKeyRegistry $dynamicKeys,
        private TranslationEligibility $eligibility,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Publish', [
            'stats' => $this->stats(),
            'pendingRules' => VoxTranslationRule::query()->whereColumn('mode', '!=', 'published_mode')->get(['locale', 'scope', 'group', 'key', 'mode', 'published_mode']),
            'lastPublishAt' => VoxAudit::query()
                ->where('action', 'publish')
                ->latest('created_at')
                ->first()?->created_at?->toIso8601String(),
        ]);
    }

    public function store(TranslationPublisher $publisher, VoxAuditLogger $auditLogger): RedirectResponse
    {
        try {
            $result = $publisher->publish();
        } catch (\RuntimeException $exception) {
            return redirect()->back()->withErrors(['publish' => $exception->getMessage()]);
        }

        $auditLogger->record('publish', [
            'deleted_keys' => $result->deletedKeys(),
            'values' => $result->values(),
            'files' => $result->fileCount(),
            'skipped_translations' => $result->skippedTranslations(),
            'incomplete_translations' => $result->incompleteTranslations(),
            'orphan_translations' => $result->orphanTranslations(),
            'frontend_files' => $result->frontendFileCount(),
        ]);

        $message = "Published {$result->values()} translation values across {$result->fileCount()} files.";

        if ($result->deletedKeys() !== []) {
            $message .= ' Applied '.count($result->deletedKeys()).' pending deletions.';
        }

        if ($result->frontendFileCount() > 0) {
            $message .= " Refreshed {$result->frontendFileCount()} frontend locale bundles.";
        }

        return Inertia::flash('success', $message)
            ->flash('publish_result', [
                'deleted_keys' => $result->deletedKeys(),
                'values' => $result->values(),
                'files' => $result->fileCount(),
                'skipped_translations' => $result->skippedTranslations(),
                'incomplete_translations' => $result->incompleteTranslations(),
                'orphan_translations' => $result->orphanTranslations(),
                'frontend_files' => $result->frontendFileCount(),
            ])
            ->back();
    }

    /**
     * Counts are gathered from plain rows read in chunks, so the page stays light however many values are approved.
     *
     * @return array{pending_deletions: int, approved: int, publishable: int, publishable_values: int, pending: int, incomplete: int, dynamic: int, orphan: int}
     */
    private function stats(): array
    {
        return $this->dynamicKeys->memoized(function (): array {
            [$locales] = $this->localeResolver->managedLocalesWithBase();
            $rules = app(TranslationFallbackRules::class);
            $rows = VoxConfig::connection()
                ->table('vox_translation_values as v')
                ->join('vox_translations as t', 't.id', '=', 'v.translation_id')
                ->where('t.is_pending_delete', false)
                ->where('v.is_approved', true)
                ->whereIn('v.locale', $locales)
                ->select([
                    'v.id', 'v.translation_id', 'v.locale', 'v.value', 'v.file_value', 'v.published_override',
                    'v.is_pending_publish', 'v.is_obsolete', 't.group', 't.key', 't.is_orphan',
                ])
                ->lazyById(1000, 'v.id', 'id');

            /** @var array<int, int> $translations Bit 1: has a publishable value. Bit 2: has an incomplete value. */
            $translations = [];
            $orphan = 0;
            $dynamic = 0;
            $publishableValues = 0;

            foreach ($rows as $row) {
                $isNew = ! isset($translations[$row->translation_id]);
                $translations[$row->translation_id] ??= 0;

                if ($row->is_orphan) {
                    $orphan += (int) $isNew;

                    continue;
                }

                if ($isNew && $this->dynamicKeys->matches($row->key, $row->group === 'json' ? null : $row->group)) {
                    $dynamic++;
                }

                $hasApprovedChange = ! $row->is_obsolete
                    && ($row->is_pending_publish || $row->value !== ($row->published_override ?? $row->file_value));

                if (! $hasApprovedChange || $rules->usesDefault($row->locale, $row->group, $row->key)) {
                    continue;
                }

                if ($this->eligibility->isMissing($row->value)) {
                    $translations[$row->translation_id] |= 2;

                    continue;
                }

                $translations[$row->translation_id] |= 1;
                $publishableValues++;
            }

            return [
                'pending_deletions' => VoxTranslation::query()->where('is_pending_delete', true)->count(),
                'approved' => count($translations),
                'publishable' => count(array_filter($translations, fn (int $state): bool => ($state & 1) === 1)),
                'publishable_values' => $publishableValues,
                'pending' => VoxTranslation::query()->where('status', 'pending')->count(),
                'incomplete' => count(array_filter($translations, fn (int $state): bool => ($state & 2) === 2)),
                'dynamic' => $dynamic,
                'orphan' => $orphan,
            ];
        });
    }
}

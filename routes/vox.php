<?php

use Illuminate\Support\Facades\Route;
use KeypointSolutions\LaravelVox\Http\Controllers\AuditController;
use KeypointSolutions\LaravelVox\Http\Controllers\CheckpointController;
use KeypointSolutions\LaravelVox\Http\Controllers\ChooseRemoteTranslationController;
use KeypointSolutions\LaravelVox\Http\Controllers\DashboardController;
use KeypointSolutions\LaravelVox\Http\Controllers\DownloadTranslationArchiveController;
use KeypointSolutions\LaravelVox\Http\Controllers\ImportTranslationArchiveController;
use KeypointSolutions\LaravelVox\Http\Controllers\ManageController;
use KeypointSolutions\LaravelVox\Http\Controllers\ManageTranslationAiController;
use KeypointSolutions\LaravelVox\Http\Controllers\ManageTranslationController;
use KeypointSolutions\LaravelVox\Http\Controllers\ProvisionLocaleController;
use KeypointSolutions\LaravelVox\Http\Controllers\PublishController;
use KeypointSolutions\LaravelVox\Http\Controllers\PullRemoteTranslationsController;
use KeypointSolutions\LaravelVox\Http\Controllers\ReconcileRemoteTranslationsController;
use KeypointSolutions\LaravelVox\Http\Controllers\RemoveLocaleController;
use KeypointSolutions\LaravelVox\Http\Controllers\ResetController;
use KeypointSolutions\LaravelVox\Http\Controllers\SettingsController;
use KeypointSolutions\LaravelVox\Http\Controllers\SyncController;
use KeypointSolutions\LaravelVox\Http\Controllers\SyncEnvironmentController;
use KeypointSolutions\LaravelVox\Http\Controllers\SyncLocalTranslationsController;
use KeypointSolutions\LaravelVox\Http\Controllers\SyncPageController;
use KeypointSolutions\LaravelVox\Http\Controllers\TranslationCleanupController;
use KeypointSolutions\LaravelVox\Http\Controllers\TranslationRuleController;
use KeypointSolutions\LaravelVox\Http\Controllers\UseApplicationTranslationController;
use KeypointSolutions\LaravelVox\Http\Middleware\Authorize;
use KeypointSolutions\LaravelVox\Http\Middleware\EnsureVoxRuntimeLimits;
use KeypointSolutions\LaravelVox\Http\Middleware\SerializeVoxWrites;

$configMiddleware = config('vox.system.middleware', []);

require __DIR__.'/translations.php';

Route::post('/sync', SyncController::class)
    ->middleware([...config('vox.sync.middleware', []), EnsureVoxRuntimeLimits::class])
    ->name('sync.remote');

Route::middleware([...$configMiddleware, EnsureVoxRuntimeLimits::class, SerializeVoxWrites::class])
    ->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');

        Route::get('/sync', SyncPageController::class)->name('sync');
        Route::post('/sync/local', SyncLocalTranslationsController::class)->name('sync.local');
        Route::post('/sync/choose', ChooseRemoteTranslationController::class)->middleware('throttle:30,1')->name('sync.choose');
        Route::post('/sync/reconcile', ReconcileRemoteTranslationsController::class)->name('sync.reconcile');
        Route::post('/sync/locales', ProvisionLocaleController::class)->name('sync.locales.store');
        Route::delete('/sync/locales', RemoveLocaleController::class)->name('sync.locales.destroy');
        Route::get('/sync/archive', DownloadTranslationArchiveController::class)->name('sync.archive.download');
        Route::post('/sync/archive', ImportTranslationArchiveController::class)->name('sync.archive.import');
        Route::post('/sync/environments', [SyncEnvironmentController::class, 'store'])
            ->name('sync.environments.store');
        Route::put('/sync/environments/{environment}', [SyncEnvironmentController::class, 'update'])
            ->name('sync.environments.update');
        Route::delete('/sync/environments/{environment}', [SyncEnvironmentController::class, 'destroy'])
            ->name('sync.environments.destroy');
        Route::post('/sync/environments/{environment}/pull', PullRemoteTranslationsController::class)
            ->name('sync.environments.pull');

        Route::get('/manage', ManageController::class)->name('manage');
        Route::post('/manage/fallback', TranslationRuleController::class)->name('manage.fallback');

        Route::post('/manage/translations/cleanup', TranslationCleanupController::class)->name('manage.translations.cleanup');

        Route::post('/manage/translations', [ManageTranslationController::class, 'store'])
            ->name('manage.translations.store');
        Route::post('/manage/translations/translate-draft', [ManageTranslationAiController::class, 'translateDraft'])
            ->name('manage.translations.translate-draft');
        Route::patch('/manage/translations/{translation}', [ManageTranslationController::class, 'update'])
            ->name('manage.translations.update');
        Route::post('/manage/translations/{translation}/use-application', UseApplicationTranslationController::class)
            ->name('manage.translations.use-application');
        Route::post('/manage/translations/{translation}/toggle-approval',
            [ManageTranslationController::class, 'toggleApproval'])
            ->name('manage.translations.toggle-approval');
        Route::post('/manage/translations/bulk-approval', [ManageTranslationController::class, 'bulkApproval'])
            ->name('manage.translations.bulk-approval');
        Route::post('/manage/translations/bulk-translate', [ManageTranslationAiController::class, 'bulkTranslate'])
            ->name('manage.translations.bulk-translate');
        Route::post('/manage/translations/translate-locale', [ManageTranslationAiController::class, 'translateLocale'])
            ->name('manage.translations.translate-locale');
        Route::post('/manage/translations/{translation}/translate', [ManageTranslationAiController::class, 'translate'])
            ->name('manage.translations.translate');

        Route::get('/publish', [PublishController::class, 'index'])->name('publish');
        Route::post('/publish', [PublishController::class, 'store'])->name('publish.store');

        Route::get('/checkpoints', [CheckpointController::class, 'index'])->name('checkpoints');
        Route::post('/checkpoints', [CheckpointController::class, 'store'])->name('checkpoints.store');
        Route::post('/checkpoints/{checkpoint}/restore', [CheckpointController::class, 'restore'])->whereNumber('checkpoint')->name('checkpoints.restore');

        Route::get('/audit', AuditController::class)->name('audit');

        Route::middleware(Authorize::class.':manageVoxSettings')->group(function (): void {
            Route::post('/settings/reset', ResetController::class)->name('settings.reset');
            Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
            Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
            Route::post('/settings/ai/models', [SettingsController::class, 'refreshModels'])
                ->name('settings.ai.models.refresh');
        });
    });

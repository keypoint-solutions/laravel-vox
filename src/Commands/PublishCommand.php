<?php

namespace KeypointSolutions\LaravelVox\Commands;

use Illuminate\Console\Command;
use KeypointSolutions\LaravelVox\Commands\Concerns\RecordsTranslationCheckpoint;
use KeypointSolutions\LaravelVox\Models\VoxTranslationValue;
use KeypointSolutions\LaravelVox\Support\VoxAuditLogger;
use KeypointSolutions\LaravelVox\Translation\Publishing\PublishResult;
use KeypointSolutions\LaravelVox\Translation\Publishing\TranslationPublisher;
use Throwable;

class PublishCommand extends Command
{
    use RecordsTranslationCheckpoint;

    public $signature = 'vox:publish {--published-only : Rewrite recorded defaults and custom wording without publishing pending edits or deletions}';

    public $description = 'Publish approved translation edits, or rewrite only previously published wording.';

    public function handle(TranslationPublisher $publisher, VoxAuditLogger $auditLogger): int
    {
        try {
            if ($this->option('published-only')) {
                $result = $publisher->regenerate();
                $this->info('Published translation files rewritten. Pending edits and deletions were preserved.');
            } else {
                $result = $publisher->publish();
                $this->info($result->values() === 0 && $result->deletedKeys() === []
                    ? 'Nothing to publish: no approved translation edits or pending deletions were waiting.'
                    : 'Approved translation edits and pending deletions published.');
            }

            $this->reportResult($result);

            $auditLogger->record('publish', [
                'published_only' => (bool) $this->option('published-only'),
                'values' => $result->values(),
                'files' => $result->fileCount(),
                'frontend_files' => $result->frontendFileCount(),
                'deleted_keys' => $result->deletedKeys(),
            ]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Say what was written and what was left out, so a publish that changed nothing explains itself.
     */
    private function reportResult(PublishResult $result): void
    {
        $this->line("Values written: {$result->values()} across {$result->fileCount()} language ".($result->fileCount() === 1 ? 'file' : 'files').'.');

        if ($result->deletedKeys() !== []) {
            $this->line('Pending deletions applied: '.count($result->deletedKeys()).'.');
        }

        if ($result->frontendFileCount() > 0) {
            $this->line("Frontend locale bundles refreshed: {$result->frontendFileCount()}.");
        }

        if ($result->incompleteTranslations() > 0) {
            $this->warn("Not published: {$result->incompleteTranslations()} approved ".($result->incompleteTranslations() === 1 ? 'translation has a value' : 'translations have values').' still flagged as missing.');
        }

        if ($result->orphanTranslations() > 0) {
            $this->warn("Not published: {$result->orphanTranslations()} orphan ".($result->orphanTranslations() === 1 ? 'translation' : 'translations').'.');
        }

        if ($this->option('published-only')) {
            return;
        }

        $drafts = VoxTranslationValue::query()
            ->where('is_pending_publish', true)
            ->where('is_approved', false)
            ->whereHas('translation', fn ($query) => $query->where('is_pending_delete', false))
            ->count();

        if ($drafts > 0) {
            $this->warn("Not published: {$drafts} draft ".($drafts === 1 ? 'value is' : 'values are').' waiting for approval in Manage.');
        }
    }
}

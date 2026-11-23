<?php

namespace KeypointSolutions\LaravelVox\Support;

use Closure;
use Illuminate\Support\Facades\File;
use KeypointSolutions\LaravelVox\Translation\TranslationCheckpoints;
use RuntimeException;

class VoxMutationLock
{
    private int $depth = 0;

    public function run(Closure $callback, string $label = 'translation changes'): mixed
    {
        if ($this->depth > 0) {
            return $callback();
        }

        $path = (string) config('vox.deployment.lock_path', storage_path('vox/publish.lock'));
        File::ensureDirectoryExists(dirname($path));
        $handle = fopen($path, 'c');

        if ($handle === false) {
            throw new RuntimeException('Unable to open the Vox publishing lock.');
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new VoxMutationConflict('Vox is publishing or deploying translations. Please retry shortly.');
            }

            app(VoxRuntimeLimits::class)->ensure(strict: true);
            $this->removeAbandonedStaging();
            $this->depth++;

            return app(TranslationCheckpoints::class)->run($label, $callback);
        } finally {
            $this->depth = 0;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Staging directories are only created under this lock, so any still present were left by a request that died.
     */
    private function removeAbandonedStaging(): void
    {
        $root = storage_path('vox');

        foreach (File::isDirectory($root) ? File::directories($root) : [] as $directory) {
            if (preg_match('/^(?:publish|provision|deploy)-/', basename($directory)) === 1 && ! is_link($directory)) {
                File::deleteDirectory($directory);
            }
        }
    }
}

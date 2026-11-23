<?php

namespace KeypointSolutions\LaravelVox\Support;

use RuntimeException;

/**
 * Gives Vox work the memory and execution time it needs, whatever the host application's PHP settings are.
 * Limits are only ever raised: a higher or unlimited PHP setting is kept.
 */
class VoxRuntimeLimits
{
    /**
     * Raise the memory and execution time limits to the configured minimums.
     *
     * @param  bool  $strict  Report an invalid setting or a refused memory increase instead of carrying on.
     */
    public function ensure(bool $strict = false): void
    {
        try {
            $this->ensureMemoryLimit();
            $this->ensureTimeLimit();
        } catch (RuntimeException $exception) {
            if ($strict) {
                throw $exception;
            }
        }
    }

    /**
     * Restart the execution timer with at least the given seconds, for one long step such as an AI request.
     * Runtimes without a limit, such as the CLI, are left unlimited.
     */
    public function extendTime(int $seconds): void
    {
        $current = (int) ini_get('max_execution_time');

        if ($current > 0 && function_exists('set_time_limit')) {
            @set_time_limit(max($current, $seconds));
        }
    }

    private function ensureMemoryLimit(): void
    {
        $configured = config('vox.memory_limit', '256M');
        if ($configured === null || $configured === false || $configured === '') {
            return;
        }

        if ((! is_string($configured) && ! is_int($configured))
            || preg_match('/^(?:-1|[1-9][0-9]*[KMG]?)$/iD', (string) $configured) !== 1) {
            throw new RuntimeException('Invalid vox.memory_limit. Use a value such as 256M, -1 for unlimited, or null to keep the PHP limit.');
        }

        $limit = (string) $configured;
        $requested = ini_parse_quantity($limit);
        if ($requested !== -1 && $requested <= 0) {
            throw new RuntimeException('Invalid vox.memory_limit: the configured size is out of range.');
        }
        $current = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($current === -1 || ($requested !== -1 && $current >= $requested)) {
            return;
        }

        if (! function_exists('ini_set') || @ini_set('memory_limit', $limit) === false
            || ini_parse_quantity((string) ini_get('memory_limit')) !== $requested) {
            throw new RuntimeException("Unable to raise PHP memory_limit to {$limit}. Adjust your PHP configuration or vox.memory_limit.");
        }
    }

    private function ensureTimeLimit(): void
    {
        $configured = config('vox.time_limit', 300);
        if ($configured === null || $configured === false || $configured === '') {
            return;
        }

        if ((! is_string($configured) && ! is_int($configured)) || preg_match('/^(?:0|[1-9][0-9]*)$/D', (string) $configured) !== 1) {
            throw new RuntimeException('Invalid vox.time_limit. Use a number of seconds such as 300, 0 for unlimited, or null to keep the PHP limit.');
        }

        $requested = (int) $configured;
        $current = (int) ini_get('max_execution_time');
        if ($current === 0 || ($requested !== 0 && $current >= $requested)) {
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit($requested);
        }
    }
}

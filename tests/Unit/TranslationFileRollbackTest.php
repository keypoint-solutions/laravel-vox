<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Run a file transaction in a separate PHP process that dies part-way, the way a request does when it exceeds a
 * PHP limit, where no catch or finally block runs.
 */
function runDyingFileTransaction(string $root, string $death): Process
{
    $script = <<<'PHP'
require $argv[1];
$app = new Illuminate\Foundation\Application($argv[2]);
$app->instance('config', new Illuminate\Config\Repository([]));
$app->instance('files', new Illuminate\Filesystem\Filesystem);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->singleton(KeypointSolutions\LaravelVox\Translation\TranslationCheckpoints::class);
$transaction = new KeypointSolutions\LaravelVox\Translation\Files\TranslationFileTransaction;
$transaction->run(function () use ($transaction, $argv): void {
    $transaction->replace($argv[3].'/lang/en/messages.php', "<?php return ['greeting' => 'Changed'];\n");
    $transaction->replace($argv[3].'/lang/el/nested/messages.php', "<?php return ['greeting' => 'New'];\n");

    if ($argv[4] === 'memory') {
        ini_set('memory_limit', '32M');
        $waste = str_repeat('x', 64 * 1024 * 1024);
    }

    if ($argv[4] === 'time') {
        set_time_limit(1);
        while (true) {
            hash('sha256', 'x');
        }
    }

    exit(3);
});
PHP;
    $process = new Process([
        PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script,
        dirname(__DIR__, 2).'/vendor/autoload.php', dirname(__DIR__, 2), $root, $death,
    ]);
    $process->run();

    return $process;
}

beforeEach(function (): void {
    $this->rollbackRoot = sys_get_temp_dir().'/vox-rollback-test-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->rollbackRoot.'/lang/en', 0755, true);
    File::put($this->rollbackRoot.'/lang/en/messages.php', "<?php return ['greeting' => 'Original'];\n");
});

afterEach(function (): void {
    File::deleteDirectory($this->rollbackRoot);
});

it('puts language files back when the process dies inside a transaction', function (string $death, string $error): void {
    $process = runDyingFileTransaction($this->rollbackRoot, $death);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain($error)
        ->and(File::get($this->rollbackRoot.'/lang/en/messages.php'))->toBe("<?php return ['greeting' => 'Original'];\n")
        ->and(File::exists($this->rollbackRoot.'/lang/el'))->toBeFalse();
})->with([
    'memory limit' => ['memory', 'Allowed memory size'],
    'time limit' => ['time', 'Maximum execution time'],
    'exit' => ['exit', ''],
]);

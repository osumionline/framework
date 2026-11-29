<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use JsonException;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Verify profiler persistence for exits and bootstrap failures in separate PHP processes.
 */
final class OProfilerShutdownIntegrationTest extends TestCase {
    /**
     * Execute a disposable OFW application in a separate PHP process.
     *
     * @param string $scenario Scenario: 404, 405, options or bootstrap-failure.
     * @param bool $enabled Whether profiler measurements are enabled.
     *
     * @return array{
     *     exit_code: int,
     *     stdout: string,
     *     stderr: string,
     *     records: list<array<string, mixed>>
     * } Process output and persisted profiler records.
     *
     * @throws RuntimeException If a fixture cannot be written or a process cannot be read.
     * @throws JsonException If a stored record is not valid JSON.
     */
    private static function execute(string $scenario, bool $enabled): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required.');
        }

        $root = dirname(__DIR__, 2);
        $project = new TemporaryProject();

        try {
            foreach ([
                'src/Core/OCore.php' => 'vendor/osumionline/framework/src/Core/OCore.php',
                'src/Assets/locale/es.po' => 'vendor/osumionline/framework/src/Assets/locale/es.po',
                'src/Tools/functions.php' => 'vendor/osumionline/framework/src/Tools/functions.php',
                'composer.json' => 'vendor/osumionline/framework/composer.json'
            ] as $source => $destination) {
                $content = file_get_contents($root . '/' . $source);
                if ($content === false) {
                    throw new RuntimeException("Cannot read fixture source '{$source}'.");
                }
                self::writeFile($project, $destination, $content);
            }

            self::writeFile(
                $project,
                'vendor/osumionline/framework/src/Assets/template/error.php',
                <<<'TEMPLATE'
<?php

declare(strict_types=1);

echo '<h1>' . $values['mode'] . '</h1>';
TEMPLATE
            );

            $project->writeConfig([
                'lang' => 'es',
                'log' => ['name' => 'profiler-shutdown-test'],
                'profiler' => [
                    'enabled' => $enabled,
                    'output' => 'file'
                ]
            ]);

            if ($scenario !== 'bootstrap-failure') {
                self::writeFile(
                    $project,
                    'src/Routes/TestRoutes.php',
                    <<<'ROUTES'
<?php

declare(strict_types=1);

\Osumi\OsumiFramework\Routing\ORoute::get('/known', 'Bench\\Component');
ROUTES
                );
            }

            self::writeFile(
                $project,
                'worker.php',
                <<<'WORKER'
<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Core\OCore;

$root = $argv[1] ?? null;
$scenario = $argv[2] ?? null;

if (!is_string($root) || !is_string($scenario)) {
    throw new RuntimeException('Missing worker arguments.');
}

require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/vendor/osumionline/framework/src/Core/OCore.php';

$core = new OCore();
$GLOBALS['core'] = $core;

if ($scenario === 'bootstrap-failure') {
    try {
        $core->load(true);
    } catch (RuntimeException) {
        echo 'BOOTSTRAP_ERROR';
        exit(0);
    }
    exit(2);
}

$core->load(true);

$_SERVER['REQUEST_METHOD'] = $scenario === '405'
    ? 'POST'
    : ($scenario === 'options' ? 'OPTIONS' : 'GET');
$_SERVER['REQUEST_URI'] = $scenario === '404' ? '/missing' : '/known';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_GET = [];
$_POST = [];
$_FILES = [];

$core->run();
echo 'END';
WORKER
            );

            $command = [
                PHP_BINARY,
                $project->getPath('worker.php'),
                $root,
                $scenario
            ];

            $process = proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w']
            ], $pipes);

            if (!is_resource($process)) {
                throw new RuntimeException('Could not start profiler shutdown worker.');
            }

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit_code = proc_close($process);

            if (!is_string($stdout) || !is_string($stderr)) {
                throw new RuntimeException('Could not read profiler shutdown worker output.');
            }

            $records = [];
            $log_file = $project->getPath('ofw/logs/profiler.jsonl');
            if (is_file($log_file)) {
                $lines = file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if ($lines === false) {
                    throw new RuntimeException('Could not read profiler JSON Lines file.');
                }

                foreach ($lines as $line) {
                    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($record)) {
                        throw new RuntimeException('Profiler JSON record is not an object.');
                    }
                    $records[] = $record;
                }
            }

            return [
                'exit_code' => $exit_code,
                'stdout' => $stdout,
                'stderr' => $stderr,
                'records' => $records
            ];
        } finally {
            $project->remove();
        }
    }

    /**
     * Write one fixture file, creating its directory when necessary.
     *
     * @param TemporaryProject $project Disposable OFW project.
     * @param string $relative_path Project-relative destination.
     * @param string $content File contents.
     *
     * @return void
     *
     * @throws RuntimeException If a directory or file cannot be created.
     */
    private static function writeFile(
        TemporaryProject $project,
        string $relative_path,
        string $content
    ): void {
        $path = $project->getPath($relative_path);
        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create directory '{$directory}'.");
        }

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException("Could not write fixture file '{$path}'.");
        }
    }

    /**
     * Check that a 404 exit persists a complete request report exactly once.
     *
     * @return void
     */
    public function testNotFoundExitPersistsCompleteReport(): void {
        $result = self::execute('404', true);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertSame('<h1>404</h1>', $result['stdout']);
        self::assertCount(1, $result['records']);
        self::assertTrue($result['records'][0]['report']['complete']);
        self::assertSame(
            ['core.routes.load', 'core.bootstrap.after_config', 'request.routing', 'request.total'],
            array_column($result['records'][0]['report']['measurements'], 'name')
        );
    }

    /**
     * Check that a 405 exit retains the original response and one report.
     *
     * @return void
     */
    public function testMethodNotAllowedExitPersistsCompleteReport(): void {
        $result = self::execute('405', true);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertSame('<h1>405</h1>', $result['stdout']);
        self::assertCount(1, $result['records']);
        self::assertTrue($result['records'][0]['report']['complete']);
        self::assertContains(
            'request.total',
            array_column($result['records'][0]['report']['measurements'], 'name')
        );
    }

    /**
     * Check that a disabled profiler writes nothing during an early exit.
     *
     * @return void
     */
    public function testDisabledProfilerDoesNotPersistOnExit(): void {
        $result = self::execute('404', false);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertSame('<h1>404</h1>', $result['stdout']);
        self::assertSame([], $result['records']);
    }

    /**
     * Check that normal request completion is not persisted twice at shutdown.
     *
     * @return void
     */
    public function testNormalRequestDoesNotDuplicateReport(): void {
        $result = self::execute('options', true);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertSame('END', $result['stdout']);
        self::assertCount(1, $result['records']);
        self::assertTrue($result['records'][0]['report']['complete']);
        self::assertContains(
            'request.total',
            array_column($result['records'][0]['report']['measurements'], 'name')
        );
    }

    /**
     * Check that a failure after configuration still persists bootstrap spans.
     *
     * @return void
     */
    public function testBootstrapFailurePersistsCompletedMeasurements(): void {
        $result = self::execute('bootstrap-failure', true);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertSame('BOOTSTRAP_ERROR', $result['stdout']);
        self::assertCount(1, $result['records']);
        self::assertTrue($result['records'][0]['report']['complete']);
        self::assertSame(
            ['core.routes.load', 'core.bootstrap.after_config'],
            array_column($result['records'][0]['report']['measurements'], 'name')
        );
    }
}

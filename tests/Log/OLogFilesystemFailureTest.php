<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;
use Osumi\OsumiFramework\Log\OLogFilesystemFailureProbe;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use stdClass;

final class OLogFilesystemFailureTest extends TestCase {
    private const int LIMIT = 1048576;

    private TemporaryProject $project;
    private OConfig $config;
    private bool $core_existed;
    private mixed $previous_core;

    /**
     * Configure an isolated project and preserve the original global state.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->core_existed = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->project = new TemporaryProject();
        self::assertTrue(mkdir($this->project->getPath('logs'), 0700));

        $this->config = new OConfig($this->project->getBasePath());
        $this->config->setDir('ofw', $this->project->getBasePath());
        $this->config->setDir('ofw_logs', $this->project->getPath('logs') . '/');
        $this->config->setLog('name', 'olog-fs');
        $this->config->setLog('level', 'ALL');
        $this->config->setLog('max_file_size', 1);
        $this->config->setLog('max_num_files', 3);

        $core = new stdClass();
        $core->config = $this->config;
        $GLOBALS['core'] = $core;
    }

    /**
     * Restore the original global state and remove all test files.
     */
    protected function tearDown(): void {
        if ($this->core_existed) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Provide failed operations, exact snapshots and recovery expectations.
     *
     * Keys 0..3 represent active log and histories. A..D are distinct seed
     * contents; R is the new record, AR an append and TAILR a single-file
     * rewrite retaining the available suffix. Late failures characterize
     * the existing non-transactional rotation, not an atomic rollback.
     *
     * @return iterable<string, array{
     *     int, int, array<int,string>, string, int,
     *     array<int,string>, array<int,string>
     * }>
     */
    public static function failureScenarios(): iterable {
        $active = [0 => 'A'];
        $full = [0 => 'A', 1 => 'B', 2 => 'C', 3 => 'D'];
        $rotated = [0 => 'R', 1 => 'A', 2 => 'B', 3 => 'C'];

        yield 'initial-write' => [
            3, 100, [], 'file_put_contents', 0, [], [0 => 'R']
        ];
        yield 'append' => [
            3, 100, $active, 'file_put_contents', 0, $active, [0 => 'AR']
        ];
        yield 'size-query' => [
            3, 300000, $full, 'filesize', 0, $full, $rotated
        ];
        yield 'single-file-read' => [
            1, 300000, $active, 'file_get_contents', 0, $active, [0 => 'TAILR']
        ];
        yield 'single-file-rewrite' => [
            1, 300000, $active, 'file_put_contents', 0, $active, [0 => 'TAILR']
        ];
        yield 'oldest-history-deletion' => [
            3, 300000, $full, 'unlink', 3, $full, $rotated
        ];
        yield 'oldest-history-rename' => [
            3, 300000, $full, 'rename', 2,
            [0 => 'A', 1 => 'B', 2 => 'C'], $rotated
        ];
        yield 'newer-history-rename' => [
            3, 300000, $full, 'rename', 1,
            [0 => 'A', 1 => 'B', 3 => 'C'],
            [0 => 'R', 1 => 'A', 2 => 'B']
        ];
        yield 'active-rename' => [
            3, 300000, $full, 'rename', 0,
            [0 => 'A', 2 => 'B', 3 => 'C'],
            [0 => 'R', 1 => 'A', 3 => 'B']
        ];
        yield 'write-after-rotation' => [
            3, 300000, $full, 'file_put_contents', 0,
            [1 => 'A', 2 => 'B', 3 => 'C'], $rotated
        ];
    }

    /**
     * Verify false results, absence of further filesystem operations,
     * exact surviving bytes, released lock and successful retry.
     *
     * @param array<int,string> $seed Initial file contents by symbolic name.
     * @param array<int,string> $after_failure Expected interrupted state.
     * @param array<int,string> $after_retry Expected state after retry.
     */
    #[DataProvider('failureScenarios')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFilesystemFailureStopsTheWrite(
        int $max_files,
        int $payload_size,
        array $seed,
        string $operation,
        int $failed_index,
        array $after_failure,
        array $after_retry
    ): void {
        require_once dirname(__DIR__) . '/Fixtures/Log/OLogFilesystemFailureFunctions.php';

        $this->config->setLog('max_num_files', $max_files);
        $this->seedLogs($seed);

        $log = new OLog('OLogFilesystemFailureTest');
        $filename = $this->filename($failed_index);
        OLogFilesystemFailureProbe::arm($operation, $filename);

        self::assertFalse($log->info('FAILED=' . str_repeat('F', $payload_size)));
        self::assertSame(1, OLogFilesystemFailureProbe::getFailures());

        $calls = OLogFilesystemFailureProbe::getCalls();
        self::assertNotEmpty($calls);
        self::assertSame($operation . ':' . $filename, $calls[count($calls) - 1]);

        $this->assertSnapshot($after_failure);
        $this->assertLockAvailable();

        $message = 'RECOVERY=' . str_repeat('R', $payload_size);
        self::assertTrue($log->info($message));
        $this->assertRecovery($after_retry, $message);
        $this->assertLockAvailable();
    }

    /**
     * Provide native creation and rename destination obstructions.
     *
     * @return iterable<string, array{bool}>
     */
    public static function nativeScenarios(): iterable {
        yield 'initial-write' => [false];
        yield 'active-rename' => [true];
    }

    /**
     * Verify native warnings and false returns without converting warnings
     * into exceptions. No PHP function replacement is loaded here.
     */
    #[DataProvider('nativeScenarios')]
    public function testNativeFilesystemWarningReturnsFalse(bool $rotation): void {
        $seed = $rotation ? [0 => 'A'] : [];
        $this->seedLogs($seed);
        $log = new OLog('OLogFilesystemFailureTest');
        $obstruction = $this->path($rotation ? 1 : 0);
        self::assertTrue(mkdir($obstruction, 0700));

        $warnings = [];

        try {
            set_error_handler(
                static function (int $severity, string $message) use (&$warnings): bool {
                    if ($severity !== E_WARNING) {
                        return false;
                    }

                    $warnings[] = $message;
                    return true;
                }
            );

            try {
                $accepted = $log->info('FAILED=' . str_repeat('F', 300000));
            } finally {
                restore_error_handler();
            }

            self::assertFalse($accepted);
            self::assertNotEmpty($warnings);
            self::assertStringContainsString(
                $rotation ? 'rename' : 'file_put_contents',
                implode("\n", $warnings)
            );
            self::assertDirectoryExists($obstruction);
            $this->assertLockAvailable();
        } finally {
            if (is_dir($obstruction)) {
                rmdir($obstruction);
            }
        }

        $this->assertSnapshot($seed);
        $message = 'RECOVERY=' . str_repeat('R', 300000);
        self::assertTrue($log->info($message));
        $this->assertRecovery($rotation ? [0 => 'R', 1 => 'A'] : [0 => 'R'], $message);
    }

    /**
     * Return the filename for the active log or a numbered history.
     */
    private function filename(int $index): string {
        return 'olog-fs' . ($index === 0 ? '' : '_' . $index) . '.log';
    }

    /**
     * Return the full path of a log file.
     */
    private function path(int $index): string {
        return $this->project->getPath('logs/' . $this->filename($index));
    }

    /**
     * Return distinct deterministic seed bytes.
     */
    private function seedContent(string $name): string {
        return str_repeat($name, $name === 'A' ? 899999 : 1023) . "\n";
    }

    /**
     * Seed exact filesystem contents before arming fault injection.
     *
     * @param array<int,string> $seed Symbolic file contents.
     */
    private function seedLogs(array $seed): void {
        foreach ($seed as $index => $name) {
            $content = $this->seedContent($name);
            self::assertSame(strlen($content), file_put_contents($this->path($index), $content));
        }
    }

    /**
     * Verify the exact set of log filenames and their full contents.
     *
     * @param array<int,string> $expected Symbolic file contents.
     */
    private function assertSnapshot(array $expected, ?string $record = null): void {
        clearstatcache();

        $files = glob($this->project->getPath('logs/*.log'));
        self::assertIsArray($files);

        $actual_names = array_map('basename', $files);
        $expected_names = [];

        foreach ($expected as $index => $name) {
            $expected_names[] = $this->filename($index);
            $content = match ($name) {
                'R' => $record,
                'AR' => $this->seedContent('A') . $record,
                'TAILR' => substr(
                    $this->seedContent('A'),
                    -(self::LIMIT - strlen($record ?? ''))
                ) . $record,
                default => $this->seedContent($name)
            };

            self::assertIsString($content);
            self::assertFileExists($this->path($index));
            self::assertSame($content, file_get_contents($this->path($index)));
        }

        sort($actual_names);
        sort($expected_names);
        self::assertSame($expected_names, $actual_names);
    }

    /**
     * Validate the recovered record and the complete recovered file layout.
     *
     * @param array<int,string> $expected Expected symbolic contents.
     */
    private function assertRecovery(array $expected, string $message): void {
        $content = file_get_contents($this->path(0));
        self::assertIsString($content);

        // Seed data consists only of repeated letters and a newline.
        $start = strpos($content, '[');
        self::assertNotFalse($start);
        $record = substr($content, $start);

        self::assertStringEndsWith('] - ' . $message . "\n", $record);
        self::assertStringContainsString('] - [INFO] - [OLogFilesystemFailureTest] - [', $record);
        self::assertSame(1, substr_count($record, "\n"));

        $this->assertSnapshot($expected, $record);
    }

    /**
     * Verify that the stable sidecar is available without blocking.
     */
    private function assertLockAvailable(): void {
        $path = $this->path(0) . '.lock';
        clearstatcache(true, $path);
        self::assertFileExists($path);

        $handle = fopen($path, 'r+b');
        self::assertIsResource($handle);

        try {
            self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            self::assertTrue(flock($handle, LOCK_UN));
        } finally {
            fclose($handle);
        }
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class OLogStatCacheTest extends TestCase {
    private const int MAX_FILE_BYTES = 1048576;
    private const int CHILD_TIMEOUT_NS = 15000000000;
    private const int STOP_TIMEOUT_NS = 3000000000;

    private TemporaryProject $project;
    private bool $core_existed;
    private mixed $previous_core;

    /**
     * Preserve global state and create an isolated logger configuration.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->core_existed = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->project = new TemporaryProject();

        self::assertTrue(mkdir($this->project->getPath('logs'), 0700));

        $config = new OConfig($this->project->getBasePath());
        $config->setDir('ofw', $this->project->getBasePath());
        $config->setDir('ofw_logs', $this->project->getPath('logs') . '/');
        $config->setLog('name', 'olog-stat');
        $config->setLog('level', 'ALL');
        $config->setLog('max_file_size', 1);
        $config->setLog('max_num_files', 3);

        $core = new stdClass();
        $core->config = $config;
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
     * Provide external append and external rotation workloads.
     *
     * @return iterable<string, array{int, int, int, bool}>
     */
    public static function externalWriteScenarios(): iterable {
        yield 'external-append-requires-rotation' => [700000, 200000, 200000, false];
        yield 'external-rotation-allows-append' => [900000, 300000, 200000, true];
    }

    /**
     * The next parent write must use the current size of the active log,
     * even if another process changed it after the parent cached its metadata.
     *
     * @param int $seed_size Seed payload size.
     * @param int $child_size Child payload size.
     * @param int $parent_size Final parent payload size.
     * @param bool $child_rotates Whether the child should trigger rotation.
     */
    #[DataProvider('externalWriteScenarios')]
    public function testExternalWriteUsesCurrentFileSize(
        int $seed_size,
        int $child_size,
        int $parent_size,
        bool $child_rotates
    ): void {
        $log = new OLog('OLogStatCacheTest');
        $seed_message = 'STAT seed payload=' . str_repeat('S', $seed_size);
        $child_message = 'STAT child payload=' . str_repeat('C', $child_size);
        $parent_message = 'STAT parent payload=' . str_repeat('P', $parent_size);

        self::assertTrue($log->info($seed_message));

        $active = $this->project->getPath('logs/olog-stat.log');
        $stdout_path = $this->project->getPath('stat-writer-stdout.txt');
        $stderr_path = $this->project->getPath('stat-writer-stderr.txt');

        $command = [
            PHP_BINARY,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            dirname(__DIR__) . '/Fixtures/Log/OLogStatCacheWriter.php',
            rtrim($this->project->getBasePath(), '/\\'),
            (string) $child_size
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdout_path, 'w'],
            2 => ['file', $stderr_path, 'w']
        ];

        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            null,
            ['bypass_shell' => true]
        );

        self::assertIsResource($process);

        try {
            // Do not call PHPUnit assertions, inspect other paths or clear
            // the stat cache between this snapshot and the final OLog write.
            clearstatcache(true, $active);
            $initial_size = filesize($active);

            if ($initial_size === false) {
                throw new RuntimeException('Could not cache the seed file size.');
            }

            if (fwrite($pipes[0], "go\n") !== 3) {
                throw new RuntimeException('Could not release the child writer.');
            }

            fclose($pipes[0]);
            unset($pipes[0]);

            $exit_code = $this->waitForChild($process);

            if ($exit_code !== 0) {
                throw new RuntimeException(
                    'Stat-cache child failed: ' . file_get_contents($stderr_path)
                );
            }

            // This read intentionally uses the parent's existing stat cache.
            // A platform that refreshes it automatically is also supported.
            $observed_size = filesize($active);

            // The child has exited; there is no concurrent write or rotation.
            // OLog itself must obtain current metadata for this operation.
            $accepted = $log->info($parent_message);
        } finally {
            if (isset($pipes[0])) {
                fclose($pipes[0]);
            }

            $this->stopChild($process);
        }

        $stderr = file_get_contents($stderr_path);
        $stdout = file_get_contents($stdout_path);

        self::assertSame('', $stderr);
        self::assertIsString($stdout);

        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($result);
        self::assertIsInt($result['pid'] ?? null);
        self::assertNotSame(getmypid(), $result['pid']);
        self::assertIsInt($result['size_after_write'] ?? null);

        $child_active_size = $result['size_after_write'];
        $diagnostic = sprintf(
            'Parent initial size: %d bytes; parent cached observation: %s bytes; '
            . 'child fresh size: %d bytes; child expected to rotate: %s.',
            $initial_size,
            $observed_size === false ? 'unavailable' : (string) $observed_size,
            $child_active_size,
            $child_rotates ? 'yes' : 'no'
        );

        if ($child_rotates) {
            self::assertLessThan($initial_size, $child_active_size, $diagnostic);
        } else {
            self::assertGreaterThan($initial_size, $child_active_size, $diagnostic);
        }

        self::assertTrue($accepted, $diagnostic);

        clearstatcache();

        $files = glob($this->project->getPath('logs/*.log'));

        self::assertIsArray($files);

        $names = array_map('basename', $files);
        sort($names);

        self::assertSame(
            ['olog-stat.log', 'olog-stat_1.log'],
            $names,
            $diagnostic
        );

        $history = $this->project->getPath('logs/olog-stat_1.log');

        if ($child_rotates) {
            $this->assertFileRecords($history, [$seed_message], $diagnostic);
            $this->assertFileRecords($active, [$child_message, $parent_message], $diagnostic);
        } else {
            $this->assertFileRecords($history, [$seed_message, $child_message], $diagnostic);
            $this->assertFileRecords($active, [$parent_message], $diagnostic);
        }
    }

    /**
     * Poll the child without inspecting filesystem metadata in the parent.
     *
     * @param resource $process Child process handle.
     * @return int Child exit code.
     */
    private function waitForChild($process): int {
        $deadline = hrtime(true) + self::CHILD_TIMEOUT_NS;

        do {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return $status['exitcode'];
            }

            usleep(1000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Stat-cache writer execution timed out.');
    }

    /**
     * Stop and reap the child on all execution paths.
     *
     * @param resource $process Child process handle.
     */
    private function stopChild($process): void {
        if (proc_get_status($process)['running']) {
            proc_terminate($process);

            $deadline = hrtime(true) + self::STOP_TIMEOUT_NS;

            while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
                usleep(10000);
            }
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);

            $deadline = hrtime(true) + self::STOP_TIMEOUT_NS;

            while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
                usleep(10000);
            }
        }

        if (proc_get_status($process)['running']) {
            throw new RuntimeException('Could not stop the stat-cache writer.');
        }

        proc_close($process);
    }

    /**
     * Verify the exact ordered messages and file size in one log file.
     *
     * @param string $path Log path.
     * @param list<string> $messages Expected messages in chronological order.
     * @param string $diagnostic Stat cache diagnostic context.
     */
    private function assertFileRecords(
        string $path,
        array $messages,
        string $diagnostic
    ): void {
        $content = file_get_contents($path);

        self::assertIsString($content, $diagnostic);
        self::assertLessThanOrEqual(self::MAX_FILE_BYTES, strlen($content), $diagnostic);
        self::assertStringEndsWith("\n", $content, $diagnostic);

        $lines = explode("\n", $content);
        array_pop($lines);

        self::assertCount(count($messages), $lines, $diagnostic);

        foreach ($messages as $index => $message) {
            $line = rtrim($lines[$index], "\r");

            self::assertTrue(
                str_ends_with($line, '] - ' . $message),
                basename($path) . ': invalid record at line ' . ($index + 1)
                . '. ' . $diagnostic
            );
        }
    }
}

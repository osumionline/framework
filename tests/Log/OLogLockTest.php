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

final class OLogLockTest extends TestCase {
    private const int CHILD_TIMEOUT_NS = 15000000000;
    private const int STOP_TIMEOUT_NS = 3000000000;
    private const int BLOCK_INTERVAL_US = 250000;

    private TemporaryProject $project;
    private bool $core_existed;
    private mixed $previous_core;

    /**
     * Preserve global state and configure an isolated log directory.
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
        $config->setLog('name', 'olog-lock');
        $config->setLog('level', 'ALL');
        $config->setLog('max_file_size', 1);
        $config->setLog('max_num_files', 3);

        $core = new stdClass();
        $core->config = $config;
        $GLOBALS['core'] = $core;
    }

    /**
     * Restore global state and remove all test files.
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
     * The lock must survive multiple rotations without being replaced or truncated.
     */
    public function testLockFileRemainsStableAcrossRotations(): void {
        $log = new OLog('OLogLockTest');
        $lock_path = $this->project->getPath('logs/olog-lock.log.lock');

        self::assertFileDoesNotExist($lock_path);
        self::assertTrue($log->info(str_repeat('A', 700000)));

        clearstatcache(true, $lock_path);
        self::assertFileExists($lock_path);
        self::assertSame(0, filesize($lock_path));

        // Keep the original file open while OLog performs several rotations.
        $handle = fopen($lock_path, 'r+b');
        self::assertIsResource($handle);

        try {
            // A test-only token detects truncation or replacement with an empty file.
            $token = random_bytes(32);

            self::assertTrue(flock($handle, LOCK_EX));
            self::assertSame(strlen($token), fwrite($handle, $token));
            self::assertTrue(fflush($handle));

            $original = fstat($handle);
            self::assertIsArray($original);
            self::assertTrue(flock($handle, LOCK_UN));

            for ($round = 2; $round <= 6; $round++) {
                self::assertTrue(
                    $log->info(str_repeat(chr(64 + $round), 700000)),
                    "Rotation {$round} failed."
                );

                clearstatcache(true, $lock_path);

                self::assertFileExists($lock_path);
                self::assertSame($token, file_get_contents($lock_path));

                $current = stat($lock_path);
                $opened = fstat($handle);

                self::assertIsArray($current);
                self::assertIsArray($opened);
                self::assertSame($original['size'], $current['size']);
                self::assertSame($original['size'], $opened['size']);

                // Some Windows filesystems do not expose usable inode numbers.
                // Compare native identity whenever PHP supplies it.
                if ($original['ino'] !== 0) {
                    self::assertSame($original['dev'], $current['dev']);
                    self::assertSame($original['ino'], $current['ino']);
                    self::assertSame($original['dev'], $opened['dev']);
                    self::assertSame($original['ino'], $opened['ino']);
                }

                self::assertTrue(rewind($handle));
                self::assertSame($token, fread($handle, strlen($token)));

                $files = glob($this->project->getPath('logs/*.log'));
                self::assertIsArray($files);
                self::assertCount(min($round, 4), $files);

                // A successful write must not leave the sidecar locked.
                self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
                self::assertTrue(flock($handle, LOCK_UN));
            }
        } finally {
            fclose($handle);
        }

        self::assertFileExists($lock_path);
    }

    /**
     * Provide initial creation and rotation scenarios for an occupied lock.
     *
     * @return iterable<string, array{bool, int}>
     */
    public static function occupiedLockScenarios(): iterable {
        yield 'initial-creation' => [false, 8192];
        yield 'rotation' => [true, 300000];
    }

    /**
     * A child must not create or rotate the active log while its sidecar is locked.
     *
     * @param bool $seed_log Whether to prepare a nearly full active log.
     * @param int $payload_size Payload to be written by the child.
     */
    #[DataProvider('occupiedLockScenarios')]
    public function testWriterWaitsForStableLock(
        bool $seed_log,
        int $payload_size
    ): void {
        $log = new OLog('OLogLockTest');

        $active = $this->project->getPath('logs/olog-lock.log');
        $history = $this->project->getPath('logs/olog-lock_1.log');
        $lock_path = $this->project->getPath('logs/olog-lock.log.lock');
        $attempt_path = $this->project->getPath('lock-writer-attempt');
        $stdout_path = $this->project->getPath('lock-writer-stdout.txt');
        $stderr_path = $this->project->getPath('lock-writer-stderr.txt');

        $seed_message = 'LOCK seed payload=' . str_repeat('S', 900000);
        $seed_content = null;

        if ($seed_log) {
            self::assertTrue($log->info($seed_message));
            $seed_content = file_get_contents($active);
            self::assertIsString($seed_content);
        } else {
            self::assertFileDoesNotExist($active);
        }

        $handle = fopen($lock_path, 'c+b');
        self::assertIsResource($handle);

        $process = null;

        try {
            self::assertTrue(flock($handle, LOCK_EX));

            $command = [
                PHP_BINARY,
                '-d', 'display_errors=stderr',
                '-d', 'log_errors=0',
                dirname(__DIR__) . '/Fixtures/Log/OLogLockWriter.php',
                rtrim($this->project->getBasePath(), '/\\'),
                (string) $payload_size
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
            fclose($pipes[0]);

            $this->waitForAttempt($process, $attempt_path);

            // Give the initialized child an opportunity to enter OLog.
            usleep(self::BLOCK_INTERVAL_US);

            self::assertTrue(
                proc_get_status($process)['running'],
                'The child completed while the parent held the stable lock.'
            );

            clearstatcache();

            if ($seed_log) {
                self::assertSame(
                    $seed_content,
                    file_get_contents($active),
                    'The active log changed while the parent held the lock.'
                );
            } else {
                self::assertFileDoesNotExist($active);
            }

            self::assertFileDoesNotExist($history);

            $files = glob($this->project->getPath('logs/*.log'));
            self::assertIsArray($files);
            self::assertCount($seed_log ? 1 : 0, $files);

            self::assertTrue(flock($handle, LOCK_UN));

            $exit_code = $this->waitForExit($process);

            self::assertSame(
                0,
                $exit_code,
                'Child diagnostics: ' . file_get_contents($stderr_path)
            );

            self::assertSame('', file_get_contents($stderr_path));

            $stdout = file_get_contents($stdout_path);
            self::assertIsString($stdout);

            $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

            self::assertIsArray($result);
            self::assertTrue($result['accepted'] ?? false);
            self::assertIsInt($result['pid'] ?? null);
            self::assertNotSame(getmypid(), $result['pid']);

            clearstatcache();

            $content = file_get_contents($active);
            self::assertIsString($content);
            self::assertStringEndsWith(
                '] - LOCK child payload=' . str_repeat('C', $payload_size) . "\n",
                $content
            );
            self::assertSame(1, substr_count($content, "\n"));

            if ($seed_log) {
                self::assertSame($seed_content, file_get_contents($history));
            } else {
                self::assertFileDoesNotExist($history);
            }

            $files = glob($this->project->getPath('logs/*.log'));
            self::assertIsArray($files);
            self::assertCount($seed_log ? 2 : 1, $files);
            self::assertFileExists($lock_path);

            self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            self::assertTrue(flock($handle, LOCK_UN));
        } finally {
            // Always release the parent lock before stopping or reaping the child.
            fclose($handle);

            if (is_resource($process)) {
                $this->stopChild($process);
            }
        }
    }

    /**
     * Wait for the child to finish initialization and reach the write attempt.
     *
     * @param resource $process Child process handle.
     * @param string $path Attempt marker path.
     */
    private function waitForAttempt($process, string $path): void {
        $deadline = hrtime(true) + self::CHILD_TIMEOUT_NS;

        do {
            clearstatcache(true, $path);

            if (is_file($path)) {
                return;
            }

            if (!proc_get_status($process)['running']) {
                throw new RuntimeException(
                    'Lock writer exited before signaling its attempt: '
                    . file_get_contents($this->project->getPath('lock-writer-stderr.txt'))
                );
            }

            usleep(1000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Lock writer readiness timed out.');
    }

    /**
     * Wait for the child to exit after the parent releases its lock.
     *
     * @param resource $process Child process handle.
     * @return int Child exit code.
     */
    private function waitForExit($process): int {
        $deadline = hrtime(true) + self::CHILD_TIMEOUT_NS;

        do {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return $status['exitcode'];
            }

            usleep(1000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Lock writer execution timed out.');
    }

    /**
     * Stop and reap only the child owned by this test.
     *
     * @param resource $process Child process handle.
     */
    private function stopChild($process): void {
        foreach ([15, 9] as $signal) {
            if (!proc_get_status($process)['running']) {
                proc_close($process);
                return;
            }

            proc_terminate($process, $signal);
            $deadline = hrtime(true) + self::STOP_TIMEOUT_NS;

            while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
                usleep(10000);
            }
        }

        if (proc_get_status($process)['running']) {
            throw new RuntimeException('Could not stop the lock writer.');
        }

        proc_close($process);
    }
}

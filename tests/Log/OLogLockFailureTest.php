<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;
use Osumi\OsumiFramework\Log\OLogLockFailureProbe;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use stdClass;

final class OLogLockFailureTest extends TestCase {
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
        $config->setLog('name', 'olog-lock-failure');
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
     * Provide initial creation and rotation workloads.
     *
     * @return iterable<string, array{bool}>
     */
    public static function writeScenarios(): iterable {
        yield 'initial-creation' => [false];
        yield 'rotation' => [true];
    }

    /**
     * A native lock-file opening failure must not create or rotate the log.
     *
     * @param bool $seed_log Whether to prepare a nearly full active log.
     */
    #[DataProvider('writeScenarios')]
    public function testLockOpenFailureLeavesLogsUntouched(bool $seed_log): void {
        $log = new OLog('OLogLockFailureTest');
        $seed_content = $this->prepareActiveLog($log, $seed_log);
        $lock_path = $this->project->getPath('logs/olog-lock-failure.log.lock');

        // No other writer is running. Deliberately obstruct the lock path
        // with a directory so native fopen() fails on Windows and Linux.
        if ($seed_log) {
            self::assertTrue(unlink($lock_path));
        }

        self::assertTrue(mkdir($lock_path, 0700));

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
                $accepted = $log->info($this->nextMessage());
            } finally {
                restore_error_handler();
            }

            self::assertFalse($accepted);
            self::assertNotEmpty($warnings);
            self::assertTrue(
                str_contains(implode("\n", $warnings), 'fopen'),
                'The native warning should originate from fopen().'
            );

            $this->assertLogsUntouched($seed_content);
        } finally {
            // Restore the lock path for the recovery write and fixture cleanup.
            if (is_dir($lock_path)) {
                rmdir($lock_path);
            }
        }

        $this->assertRecoveredWrite($log, $seed_content);
    }

    /**
     * An acquisition returning false must close the stream without touching logs.
     *
     * The namespaced fault injection is loaded only within a separate process,
     * so other tests continue to exercise the real native flock() function.
     *
     * @param bool $seed_log Whether to prepare a nearly full active log.
     */
    #[DataProvider('writeScenarios')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLockAcquisitionFailureClosesTheStream(bool $seed_log): void {
        require_once dirname(__DIR__) . '/Fixtures/Log/OLogLockFailureFunctions.php';

        $log = new OLog('OLogLockFailureTest');
        $seed_content = $this->prepareActiveLog($log, $seed_log);

        OLogLockFailureProbe::failNextAcquisition();

        self::assertFalse($log->info($this->nextMessage()));
        self::assertSame(1, OLogLockFailureProbe::getFailedCalls());
        self::assertTrue(
            OLogLockFailureProbe::capturedStreamWasClosed(),
            'OLog did not close the stream after acquisition failed.'
        );

        $this->assertLogsUntouched($seed_content);
        $this->assertRecoveredWrite($log, $seed_content);
    }

    /**
     * Create an optional seed that will require rotation on the next write.
     *
     * @param OLog $log Configured logger.
     * @param bool $seed_log Whether to create the seed.
     * @return string|null Original file contents, or null when absent.
     */
    private function prepareActiveLog(OLog $log, bool $seed_log): ?string {
        $active = $this->project->getPath('logs/olog-lock-failure.log');

        if (!$seed_log) {
            self::assertFileDoesNotExist($active);

            return null;
        }

        self::assertTrue($log->info('LOCK seed payload=' . str_repeat('S', 900000)));

        $content = file_get_contents($active);

        self::assertIsString($content);
        self::assertGreaterThan(900000, strlen($content));

        return $content;
    }

    /**
     * Return a message that would force rotation when the seed exists.
     */
    private function nextMessage(): string {
        return 'LOCK retry payload=' . str_repeat('R', 300000);
    }

    /**
     * Verify that no active or historical log was modified after a failed lock.
     *
     * @param string|null $seed_content Original active file contents.
     */
    private function assertLogsUntouched(?string $seed_content): void {
        clearstatcache();

        $active = $this->project->getPath('logs/olog-lock-failure.log');
        $files = glob($this->project->getPath('logs/*.log'));

        self::assertIsArray($files);

        if ($seed_content === null) {
            self::assertFileDoesNotExist($active);
            self::assertSame([], $files);
        } else {
            self::assertCount(1, $files);
            self::assertSame('olog-lock-failure.log', basename($files[0]));
            self::assertSame($seed_content, file_get_contents($active));
        }

        self::assertFileDoesNotExist(
            $this->project->getPath('logs/olog-lock-failure_1.log')
        );
    }

    /**
     * Verify that a subsequent write succeeds and preserves the seed.
     *
     * @param OLog $log Configured logger.
     * @param string|null $seed_content Original active file contents.
     */
    private function assertRecoveredWrite(OLog $log, ?string $seed_content): void {
        self::assertTrue($log->info($this->nextMessage()));

        clearstatcache();

        $active = $this->project->getPath('logs/olog-lock-failure.log');
        $history = $this->project->getPath('logs/olog-lock-failure_1.log');
        $lock_path = $this->project->getPath('logs/olog-lock-failure.log.lock');

        $content = file_get_contents($active);
        self::assertIsString($content);
        self::assertStringEndsWith('] - ' . $this->nextMessage() . "\n", $content);
        self::assertSame(1, substr_count($content, "\n"));

        if ($seed_content === null) {
            self::assertFileDoesNotExist($history);
        } else {
            self::assertSame($seed_content, file_get_contents($history));
        }

        $files = glob($this->project->getPath('logs/*.log'));
        self::assertIsArray($files);
        self::assertCount($seed_content === null ? 1 : 2, $files);
        self::assertFileExists($lock_path);
    }
}

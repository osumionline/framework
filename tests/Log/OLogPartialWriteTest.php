<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;
use Osumi\OsumiFramework\Log\OLogPartialWriteProbe;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use stdClass;

final class OLogPartialWriteTest extends TestCase {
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
        $this->config->setLog('name', 'olog-partial');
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
     * Cover every file_put_contents() branch in OLog.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function writeScenarios(): iterable {
        yield 'initial-creation' => ['create', 3, 100];
        yield 'append' => ['append', 3, 100];
        yield 'single-file-rewrite' => ['rewrite', 1, 150000];
        yield 'single-file-oversized-entry' => ['oversized', 1, 530000];
        yield 'write-after-rotation' => ['rotation', 3, 150000];
    }

    /**
     * Provide positive short writes and zero-byte results for every branch.
     *
     * @return iterable<string, array{string, int, int, string}>
     */
    public static function partialScenarios(): iterable {
        foreach (self::writeScenarios() as $name => $scenario) {
            foreach (['short', 'zero'] as $mode) {
                yield $name . '-' . $mode => [...$scenario, $mode];
            }
        }
    }

    /**
     * Complete writes, including UTF-8 and retained old bytes, must succeed.
     */
    #[DataProvider('writeScenarios')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCompleteWriteIsAccepted(
        string $branch,
        int $max_files,
        int $characters
    ): void {
        self::assertTrue($this->exerciseWrite($branch, $max_files, $characters, 'full'));
    }

    /**
     * OLog must reject every numeric byte count below the requested length.
     */
    #[DataProvider('partialScenarios')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPartialWriteIsRejected(
        string $branch,
        int $max_files,
        int $characters,
        string $mode
    ): void {
        $accepted = $this->exerciseWrite($branch, $max_files, $characters, $mode);

        // Verify the public result only after proving the actual short write
        // and checking the released lock.
        self::assertFalse(
            $accepted,
            sprintf(
                'OLog accepted an incomplete write: %d of %d requested bytes.',
                OLogPartialWriteProbe::getResult(),
                strlen(OLogPartialWriteProbe::getRequested() ?? '')
            )
        );
    }

    /**
     * Exercise one write and verify the actual native byte count and file bytes.
     *
     * The old file is not rolled back; these tests characterize the existing
     * file_put_contents() behavior and test truthful success reporting.
     */
    private function exerciseWrite(
        string $branch,
        int $max_files,
        int $characters,
        string $mode
    ): bool {
        require_once dirname(__DIR__) . '/Fixtures/Log/OLogPartialWriteFunctions.php';

        $this->config->setLog('max_num_files', $max_files);
        $active = $this->project->getPath('logs/olog-partial.log');
        $history = $this->project->getPath('logs/olog-partial_1.log');
        $seed = str_repeat('A', 899999) . "\n";

        if ($branch !== 'create') {
            self::assertSame(strlen($seed), file_put_contents($active, $seed));
        }

        // Two bytes per character: the write count must be measured in bytes.
        $message = 'PAYLOAD=' . str_repeat("\xC3\xA9", $characters);
        $log = new OLog('OLogPartialWriteTest');

        OLogPartialWriteProbe::arm($active, $mode);
        $accepted = $log->info($message);

        self::assertSame(1, OLogPartialWriteProbe::getCalls());

        $requested = OLogPartialWriteProbe::getRequested();
        self::assertIsString($requested);
        self::assertStringEndsWith('] - ' . $message . "\n", $requested);
        self::assertStringContainsString('] - [INFO] - [OLogPartialWriteTest] - [', $requested);

        $flags = $branch === 'append' ? FILE_APPEND | LOCK_EX : LOCK_EX;
        self::assertSame($flags, OLogPartialWriteProbe::getFlags());

        $record_start = strpos($requested, '[');
        self::assertNotFalse($record_start);
        $record = substr($requested, $record_start);
        self::assertSame(1, substr_count($record, "\n"));

        if ($branch === 'rewrite') {
            self::assertLessThan(self::LIMIT, strlen($record));
            self::assertGreaterThan(self::LIMIT, strlen($seed) + strlen($record));
            $retained = substr($seed, -(self::LIMIT - strlen($record)));
            self::assertSame($retained . $record, $requested);
            self::assertSame(self::LIMIT, strlen($requested));
        } else {
            self::assertSame($record, $requested);

            if ($branch === 'oversized') {
                self::assertGreaterThan(self::LIMIT, strlen($record));
            } elseif ($branch === 'rotation') {
                self::assertGreaterThan(self::LIMIT, strlen($seed) + strlen($record));
            } elseif ($branch === 'append') {
                self::assertLessThanOrEqual(self::LIMIT, strlen($seed) + strlen($record));
            }
        }

        $expected_count = match ($mode) {
            'full' => strlen($requested),
            'short' => strlen($requested) - 2,
            'zero' => 0
        };

        self::assertSame($expected_count, OLogPartialWriteProbe::getResult());

        if ($mode === 'short') {
            self::assertGreaterThan(0, $expected_count);
        }

        $prefix = substr($requested, 0, $expected_count);
        $expected_active = $branch === 'append' ? $seed . $prefix : $prefix;

        clearstatcache();
        self::assertFileExists($active);
        self::assertSame($expected_active, file_get_contents($active));

        if ($branch === 'rotation') {
            self::assertSame($seed, file_get_contents($history));
        } else {
            self::assertFileDoesNotExist($history);
        }

        $files = glob($this->project->getPath('logs/*.log'));
        self::assertIsArray($files);
        self::assertCount($branch === 'rotation' ? 2 : 1, $files);

        $this->assertLockAvailable($active . '.lock');

        return $accepted;
    }

    /**
     * Acquire the stable sidecar through an independent non-blocking handle.
     */
    private function assertLockAvailable(string $path): void {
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

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Tests\Support\OLogProcessRunner;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OLogConcurrencyTest extends TestCase {
    private TemporaryProject $project;
    private OLogProcessRunner $runner;

    /**
     * Create an isolated project with an existing logging directory.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
        $this->runner = new OLogProcessRunner();

        self::assertTrue(mkdir($this->project->getPath('logs'), 0700));
    }

    /**
     * Remove the fixture after all writer processes have been reaped.
     */
    protected function tearDown(): void {
        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Validate the process harness with a seeded log and concurrent appends.
     *
     * This is a control scenario, not a proof of rotation safety.
     */
    public function testProcessWavesPreserveRecordsWithoutRotation(): void {
        $payload_size = 128;
        $seed_workers = [0 => 2];
        $workers = [1 => 4, 2 => 4, 3 => 4, 4 => 4];

        $seed_results = $this->runner->runWave(
            $this->project,
            $seed_workers,
            $payload_size
        );

        $this->assertWriterWave($seed_workers, $seed_results);

        $writer_results = $this->runner->runWave(
            $this->project,
            $workers,
            $payload_size
        );

        $this->assertWriterWave($workers, $writer_results);
        $this->assertLogRecords($seed_workers + $workers, $payload_size);
    }

    /**
     * Provide repeatable cold-start workloads below the rotation threshold.
     *
     * Each data set receives its own isolated project through setUp().
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function coldCreationScenarios(): iterable {
        for ($round = 1; $round <= 2; $round++) {
            yield "four-writers-round-{$round}" => [4, 16, 8192];
            yield "eight-writers-round-{$round}" => [8, 4, 8192];
            yield "eight-single-writes-round-{$round}" => [8, 1, 32768];
        }
    }

    /**
     * Concurrent first writes must not overwrite previously accepted records.
     *
     * @param int $writer_count Number of independent processes.
     * @param int $messages_per_writer Number of messages per process.
     * @param int $payload_size Number of payload bytes per message.
     */
    #[DataProvider('coldCreationScenarios')]
    public function testConcurrentCreationPreservesEveryRecord(
        int $writer_count,
        int $messages_per_writer,
        int $payload_size
    ): void {
        $path = $this->project->getPath('logs/olog-test.log');

        self::assertFileDoesNotExist($path);

        $workers = array_fill(
            1,
            $writer_count,
            $messages_per_writer
        );

        $results = $this->runner->runWave(
            $this->project,
            $workers,
            $payload_size
        );

        $this->assertWriterWave($workers, $results);
        $this->assertLogRecords($workers, $payload_size);
    }

    /**
     * Provide concurrent append workloads below the rotation threshold.
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function concurrentAppendScenarios(): iterable {
        yield 'four-writers-large-payload' => [4, 16, 8192];
        yield 'eight-writers-more-records' => [8, 16, 4096];
    }

    /**
     * Preserve seeded records and all concurrent appends without rotation.
     *
     * @param int $writer_count Number of independent processes.
     * @param int $messages_per_writer Number of messages per process.
     * @param int $payload_size Number of payload bytes per message.
     */
    #[DataProvider('concurrentAppendScenarios')]
    public function testConcurrentAppendsPreserveEveryRecord(
        int $writer_count,
        int $messages_per_writer,
        int $payload_size
    ): void {
        $seed_workers = [0 => 4];
        $workers = array_fill(1, $writer_count, $messages_per_writer);

        $seed_results = $this->runner->runWave(
            $this->project,
            $seed_workers,
            $payload_size
        );

        $this->assertWriterWave($seed_workers, $seed_results);
        $this->assertLogRecords($seed_workers, $payload_size);

        $results = $this->runner->runWave(
            $this->project,
            $workers,
            $payload_size
        );

        $this->assertWriterWave($workers, $results);
        $this->assertLogRecords($seed_workers + $workers, $payload_size);
    }

    /**
     * Verify the outcome of every process and its independent identity.
     *
     * @param array<int, int> $workers Expected worker message counts.
     * @param array<int, array{
     *     pid: int,
     *     worker: int,
     *     attempted: int,
     *     accepted: int,
     *     rejected: int,
     *     warnings: list<string>,
     *     exceptions: list<string>
     * }> $results Actual writer results.
     */
    private function assertWriterWave(array $workers, array $results): void {
        self::assertSame(array_keys($workers), array_keys($results));

        $pids = array_column($results, 'pid');
        self::assertCount(count($workers), array_unique($pids));
        self::assertNotContains(getmypid(), $pids);

        foreach ($workers as $worker => $count) {
            $result = $results[$worker];
            $message = "Worker {$worker}: ";

            self::assertSame($worker, $result['worker'], $message . 'identity');
            self::assertSame($count, $result['attempted'], $message . 'attempted');
            self::assertSame([], $result['warnings'], $message . 'warnings');
            self::assertSame([], $result['exceptions'], $message . 'exceptions');
            self::assertSame(0, $result['rejected'], $message . 'rejected');
            self::assertSame($count, $result['accepted'], $message . 'accepted');
        }
    }

    /**
     * Verify all stored records, payloads and per-worker sequence order.
     *
     * Only the active log is expected in these non-rotation scenarios.
     * Lock files and other non-log fixtures are not counted as historical logs.
     *
     * @param array<int, int> $workers Expected worker message counts.
     * @param int $payload_size Expected payload size in bytes.
     */
    private function assertLogRecords(array $workers, int $payload_size): void {
        $expected = [];

        foreach ($workers as $worker => $count) {
            for ($sequence = 1; $sequence <= $count; $sequence++) {
                $expected["{$worker}:{$sequence}"] = str_repeat(
                    chr(65 + ($worker % 26)),
                    $payload_size
                );
            }
        }

        clearstatcache();

        $path = $this->project->getPath('logs/olog-test.log');
        $files = glob($this->project->getPath('logs/*.log'));

        self::assertIsArray($files);
        self::assertCount(1, $files, 'Non-rotation scenario created unexpected log files.');
        self::assertFileExists($path);

        $content = file_get_contents($path);

        self::assertIsString($content);
        self::assertNotSame('', $content);
        self::assertLessThanOrEqual(1024 * 1024, strlen($content));
        self::assertStringEndsWith("\n", $content);

        $lines = explode("\n", $content);
        array_pop($lines);

        $observed = [];
        $last_sequences = [];

        foreach ($lines as $line_number => $line) {
            $matched = preg_match(
                '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] - \[INFO\]'
                . ' - \[OLogProcessTest\] - \[OLogWriter\.php - \d+\]'
                . ' - OFW-OLOG worker=(\d+) seq=(\d+) payload=([A-Z]+)\r?$/D',
                $line,
                $matches
            );

            self::assertSame(
                1,
                $matched,
                'Invalid OLog record at line ' . ($line_number + 1)
            );

            $worker = (int) $matches[1];
            $sequence = (int) $matches[2];
            $identity = $matches[1] . ':' . $matches[2];

            self::assertArrayHasKey($identity, $expected, "Unexpected record: {$identity}");
            self::assertArrayNotHasKey($identity, $observed, "Duplicate record: {$identity}");
            self::assertSame($expected[$identity], $matches[3], "Invalid payload: {$identity}");
            self::assertGreaterThan(
                $last_sequences[$worker] ?? 0,
                $sequence,
                "Record out of order: {$identity}"
            );

            $last_sequences[$worker] = $sequence;
            $observed[$identity] = true;
        }

        $missing = array_keys(array_diff_key($expected, $observed));

        self::assertSame(
            [],
            $missing,
            'Missing OLog records: ' . implode(', ', $missing)
        );

        self::assertCount(count($expected), $lines);
        self::assertCount(count($expected), $observed);
    }
}

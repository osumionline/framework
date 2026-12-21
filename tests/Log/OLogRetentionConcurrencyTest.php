<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Tests\Support\OLogProcessRunner;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OLogRetentionConcurrencyTest extends TestCase {
    private const int LIMIT = 1048576;
    private const int PAYLOAD_SIZE = 32768;
    private const int RECORDS_PER_FILE = 31;
    private const string LOG_NAME = 'olog-retention';

    private TemporaryProject $project;
    private OLogProcessRunner $runner;

    /**
     * Create an isolated project for each retention workload.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
        $this->runner = new OLogProcessRunner();

        self::assertTrue(mkdir($this->project->getPath('logs'), 0700));
    }

    /**
     * Remove the project after the process runner has reaped its writers.
     */
    protected function tearDown(): void {
        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Provide distinct history capacities and concurrent writer counts.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function retentionScenarios(): iterable {
        yield 'four-writers-two-histories' => [4, 2];
        yield 'eight-writers-three-histories' => [8, 3];
    }

    /**
     * Verify exact retirement and displacement of previously observed files.
     *
     * Each wave writes two full files. Later waves may discard only the
     * oldest files required by the configured history capacity.
     */
    #[DataProvider('retentionScenarios')]
    public function testConcurrentWavesRetireOnlyOldestFiles(
        int $writer_count,
        int $history_count
    ): void {
        $previous = [];
        $capacity = $history_count + 1;
        $records_per_wave = self::RECORDS_PER_FILE * 2;

        for ($wave = 0; $wave < 3; $wave++) {
            $workers = $this->makeWorkers($wave, $writer_count, $records_per_wave);
            $this->runWave($workers, $history_count);

            $file_count = min(($wave + 1) * 2, $capacity);
            $files = $this->readFiles($file_count);

            // The new wave fills exactly two files, without guessing the
            // schedule of workers within either of those files.
            $old_count = min(count($previous), $capacity - 2);

            $expected_old = $old_count === 0
                ? []
                : array_slice($previous, -$old_count);

            $actual_old = array_slice($files, 0, $old_count);

            foreach ($expected_old as $index => $content) {
                self::assertSame(
                    hash('sha256', $content),
                    hash('sha256', $actual_old[$index]),
                    "Wave {$wave}: retained history {$index} changed."
                );
            }

            $new_files = array_slice($files, $old_count);

            self::assertCount(2, $new_files);

            foreach ($new_files as $content) {
                self::assertSame(self::RECORDS_PER_FILE, substr_count($content, "\n"));
            }

            $this->assertRecords(implode('', $new_files), $workers, true, $records_per_wave);
            $previous = $files;
        }
    }

    /**
     * Exhaust retention several times within a single synchronized wave.
     *
     * The scheduler's global order is not known. The retained files must
     * contain exactly the expected number of valid, unique records and each
     * represented worker must retain a contiguous suffix of its sequence.
     */
    public function testSustainedConcurrentRotationRetainsValidSuffixes(): void {
        $workers = array_fill(1, 8, 62);

        $this->runWave($workers, 3);
        $files = $this->readFiles(4);

        foreach ($files as $content) {
            self::assertSame(self::RECORDS_PER_FILE, substr_count($content, "\n"));
        }

        $this->assertRecords(
            implode('', $files),
            $workers,
            false,
            self::RECORDS_PER_FILE * 4
        );
    }

    /**
     * Verify byte-based single-file retention under concurrent appends.
     *
     * The existing single-file policy may cut the oldest record in the
     * middle. Every new record must still be preserved in the expected
     * suffix of the previous file plus the new wave.
     */
    public function testConcurrentSingleFileRetainsExactByteSuffix(): void {
        $previous = '';

        for ($wave = 0; $wave < 3; $wave++) {
            $workers = $this->makeWorkers($wave, 4, self::RECORDS_PER_FILE);
            $this->runWave($workers, 1);

            $files = $this->readFiles(1);
            $content = $files[0];

            $lines = explode("\n", $content);
            self::assertSame('', array_pop($lines));
            self::assertGreaterThanOrEqual(self::RECORDS_PER_FILE, count($lines));

            $new_records = implode(
                "\n",
                array_slice($lines, -self::RECORDS_PER_FILE)
            ) . "\n";

            $this->assertRecords(
                $new_records,
                $workers,
                true,
                self::RECORDS_PER_FILE
            );

            $combined = $previous . $new_records;
            $expected = strlen($combined) > self::LIMIT
                ? substr($combined, -self::LIMIT)
                : $combined;

            self::assertSame(strlen($expected), strlen($content));
            self::assertSame(
                hash('sha256', $expected),
                hash('sha256', $content),
                "Wave {$wave}: unexpected single-file byte retention."
            );

            if ($wave > 0) {
                self::assertSame(self::LIMIT, strlen($content));
            }

            $previous = $content;
        }
    }

    /**
     * Distribute records between workers using distinct IDs per wave.
     *
     * @return array<int, int>
     */
    private function makeWorkers(int $wave, int $writer_count, int $total): array {
        $workers = [];
        $per_writer = intdiv($total, $writer_count);
        $remainder = $total % $writer_count;

        for ($index = 0; $index < $writer_count; $index++) {
            $worker = $wave * 100 + $index + 1;
            $workers[$worker] = $per_writer + ($index < $remainder ? 1 : 0);
        }

        return $workers;
    }

    /**
     * Require successful native writes from every independent process.
     *
     * @param array<int, int> $workers Expected writer record counts.
     */
    private function runWave(array $workers, int $history_count): void {
        // Even with variable metadata lengths, 31 records fit and 32 cannot.
        self::assertLessThanOrEqual(
            self::LIMIT,
            self::RECORDS_PER_FILE * (self::PAYLOAD_SIZE + 256)
        );
        self::assertGreaterThan(
            self::LIMIT,
            (self::RECORDS_PER_FILE + 1) * (self::PAYLOAD_SIZE + 1)
        );

        $results = $this->runner->runWave(
            $this->project,
            $workers,
            self::PAYLOAD_SIZE,
            1,
            $history_count,
            self::LOG_NAME
        );

        self::assertSame(array_keys($workers), array_keys($results));

        $pids = array_column($results, 'pid');
        self::assertCount(count($workers), array_unique($pids));
        self::assertNotContains(getmypid(), $pids);

        foreach ($workers as $worker => $count) {
            $result = $results[$worker];
            $label = "Worker {$worker}: ";

            self::assertSame($count, $result['attempted'], $label . 'attempted');
            self::assertSame([], $result['warnings'], $label . 'warnings');
            self::assertSame([], $result['exceptions'], $label . 'exceptions');
            self::assertSame(0, $result['rejected'], $label . 'rejected');
            self::assertSame($count, $result['accepted'], $label . 'accepted');
        }
    }

    /**
     * Read exact expected files in chronological order, oldest first.
     *
     * @return list<string>
     */
    private function readFiles(int $expected_count): array {
        clearstatcache();

        $paths = glob($this->project->getPath('logs/*.log'));
        self::assertIsArray($paths);

        $expected_names = [];
        $contents = [];

        for ($index = $expected_count - 1; $index >= 0; $index--) {
            $name = self::LOG_NAME . ($index === 0 ? '' : '_' . $index) . '.log';
            $expected_names[] = $name;
            $path = $this->project->getPath('logs/' . $name);

            self::assertFileExists($path);
            $content = file_get_contents($path);

            self::assertIsString($content);
            self::assertNotSame('', $content);
            self::assertLessThanOrEqual(self::LIMIT, strlen($content), $name);
            self::assertStringEndsWith("\n", $content, $name);

            $contents[] = $content;
        }

        $actual_names = array_map('basename', $paths);
        sort($expected_names);
        sort($actual_names);

        self::assertSame($expected_names, $actual_names);
        self::assertFileExists(
            $this->project->getPath('logs/' . self::LOG_NAME . '.log.lock')
        );

        return $contents;
    }

    /**
     * Verify complete records, payload, uniqueness and per-worker suffixes.
     *
     * @param array<int, int> $workers Expected maximum worker sequences.
     * @param bool $require_all Require every record from the given wave.
     */
    private function assertRecords(
        string $content,
        array $workers,
        bool $require_all,
        int $expected_count
    ): void {
        $lines = explode("\n", $content);
        self::assertSame('', array_pop($lines));
        self::assertCount($expected_count, $lines);

        $sequences = [];

        foreach ($lines as $offset => $line) {
            self::assertLessThanOrEqual(self::PAYLOAD_SIZE + 256, strlen($line) + 1);

            $matched = preg_match(
                '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] - \[INFO\]'
                . ' - \[OLogProcessTest\] - \[OLogWriter\.php - \d+\]'
                . ' - OFW-OLOG worker=(\d+) seq=(\d+) payload=([A-Z]+)$/D',
                $line,
                $matches
            );

            self::assertSame(1, $matched, 'Invalid record at line ' . ($offset + 1));

            $worker = (int) $matches[1];
            $sequence = (int) $matches[2];
            $identity = "{$worker}:{$sequence}";

            self::assertArrayHasKey($worker, $workers, "Unexpected worker {$worker}.");
            self::assertGreaterThanOrEqual(1, $sequence, $identity);
            self::assertLessThanOrEqual($workers[$worker], $sequence, $identity);
            self::assertSame(self::PAYLOAD_SIZE, strlen($matches[3]), $identity);
            self::assertSame(
                str_repeat(chr(65 + ($worker % 26)), self::PAYLOAD_SIZE),
                $matches[3],
                $identity
            );

            $sequences[$worker][] = $sequence;
        }

        foreach ($workers as $worker => $count) {
            $observed = $sequences[$worker] ?? [];

            if (!$require_all && $observed === []) {
                // All records of this worker may precede the retention boundary.
                continue;
            }

            self::assertNotEmpty($observed, "Missing worker {$worker}.");
            $first = $require_all ? 1 : $observed[0];

            self::assertSame(
                range($first, $count),
                $observed,
                "Worker {$worker}: missing, duplicate or out-of-order records."
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Tests\Support\OLogProcessRunner;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OLogRotationConcurrencyTest extends TestCase {
    private const int MAX_FILE_BYTES = 1048576;
    private const int MAX_HISTORY = 3;
    private const int PAYLOAD_SIZE = 8192;
    private const int SEED_COUNT = 120;
    private const string LOG_NAME = 'olog-rotation';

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
     * Verify the original sequential rotation workload as a control.
     */
    public function testSequentialRotationPreservesEveryRecord(): void {
        $this->runRotationScenario([1 => 128], 2);
    }

    /**
     * Provide repeated native OLog rotation workloads.
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function concurrentRotationScenarios(): iterable {
        for ($round = 1; $round <= 3; $round++) {
            yield "four-writers-round-{$round}" => [4, 32, 2];
        }

        for ($round = 1; $round <= 2; $round++) {
            yield "eight-writers-round-{$round}" => [8, 24, 3];
        }
    }

    /**
     * Preserve every record when concurrent writers trigger rotations.
     *
     * @param int $writer_count Number of independent processes.
     * @param int $messages_per_writer Number of records per process.
     * @param int $expected_files Expected active and historical log count.
     */
    #[DataProvider('concurrentRotationScenarios')]
    public function testConcurrentRotationPreservesEveryRecord(
        int $writer_count,
        int $messages_per_writer,
        int $expected_files
    ): void {
        $this->runRotationScenario(
            array_fill(1, $writer_count, $messages_per_writer),
            $expected_files
        );
    }

    /**
     * Seed a nearly full active log, then run a second writer wave.
     *
     * Retention is deliberately not exhausted in these scenarios.
     *
     * @param array<int, int> $workers Expected concurrent writer counts.
     * @param int $expected_files Expected final active and historical log count.
     */
    private function runRotationScenario(array $workers, int $expected_files): void {
        $seed_workers = [0 => self::SEED_COUNT];

        // Reserve 256 bytes for formatting and the record newline.
        $safe_records_per_file = intdiv(
            self::MAX_FILE_BYTES,
            self::PAYLOAD_SIZE + 256
        );

        self::assertLessThanOrEqual(
            $safe_records_per_file * $expected_files,
            self::SEED_COUNT + array_sum($workers),
            'Workload must fit in the expected number of log files.'
        );

        $seed_results = $this->runWave($seed_workers);

        $this->assertScenario($seed_workers, $seed_results, 1);

        $active_path = $this->project->getPath('logs/' . self::LOG_NAME . '.log');
        $seed_size = filesize($active_path);

        self::assertIsInt($seed_size);
        self::assertGreaterThan(
            (int) (self::MAX_FILE_BYTES * 0.9),
            $seed_size,
            'Seed should fill more than 90 percent of the active log.'
        );
        self::assertLessThan(self::MAX_FILE_BYTES, $seed_size);

        $writer_results = $this->runWave($workers);

        $this->assertScenario(
            $seed_workers + $workers,
            $seed_results + $writer_results,
            $expected_files
        );
    }

    /**
     * Run a writer wave with the original 1 MiB rotation configuration.
     *
     * @param array<int, int> $workers Expected writer message counts.
     *
     * @return array<int, array{
     *     pid: int,
     *     worker: int,
     *     attempted: int,
     *     accepted: int,
     *     rejected: int,
     *     warnings: list<string>,
     *     exceptions: list<string>
     * }>
     */
    private function runWave(array $workers): array {
        $results = $this->runner->runWave(
            $this->project,
            $workers,
            self::PAYLOAD_SIZE,
            1,
            self::MAX_HISTORY,
            self::LOG_NAME
        );

        self::assertSame(array_keys($workers), array_keys($results));

        $pids = array_column($results, 'pid');
        self::assertCount(count($workers), array_unique($pids));
        self::assertNotContains(getmypid(), $pids);

        return $results;
    }

    /**
     * Check writer outcomes and recover all records from active and historical logs.
     *
     * Collect deviations before asserting so rejected writes, warnings,
     * missing records and oversized files can be diagnosed together.
     *
     * @param array<int, int> $workers Expected writer message counts.
     * @param array<int, array{
     *     pid: int,
     *     worker: int,
     *     attempted: int,
     *     accepted: int,
     *     rejected: int,
     *     warnings: list<string>,
     *     exceptions: list<string>
     * }> $results Writer outcomes.
     * @param int $expected_files Expected active and historical log count.
     */
    private function assertScenario(
        array $workers,
        array $results,
        int $expected_files
    ): void {
        $expected = [];
        $problems = [];
        $warnings = [];
        $exceptions = [];
        $attempted = 0;
        $accepted = 0;
        $rejected = 0;

        foreach ($workers as $worker => $count) {
            for ($sequence = 1; $sequence <= $count; $sequence++) {
                $expected["{$worker}:{$sequence}"] = str_repeat(
                    chr(65 + ($worker % 26)),
                    self::PAYLOAD_SIZE
                );
            }

            $result = $results[$worker];

            $attempted += $result['attempted'];
            $accepted += $result['accepted'];
            $rejected += $result['rejected'];

            foreach ($result['warnings'] as $warning) {
                $warnings[] = "Worker {$worker}: {$warning}";
            }

            foreach ($result['exceptions'] as $exception) {
                $exceptions[] = "Worker {$worker}: {$exception}";
            }

            if ($result['attempted'] !== $count || $result['accepted'] !== $count) {
                $problems[] = sprintf(
                    'Worker %d: expected=%d attempted=%d accepted=%d rejected=%d',
                    $worker,
                    $count,
                    $result['attempted'],
                    $result['accepted'],
                    $result['rejected']
                );
            }
        }

        clearstatcache();

        $files = glob($this->project->getPath('logs/*.log'));

        self::assertIsArray($files);

        $expected_names = [self::LOG_NAME . '.log'];

        for ($index = 1; $index < $expected_files; $index++) {
            $expected_names[] = self::LOG_NAME . '_' . $index . '.log';
        }

        $actual_names = array_map('basename', $files);

        sort($expected_names);
        sort($actual_names);

        if ($expected_names !== $actual_names) {
            $problems[] = 'Expected files: ' . implode(', ', $expected_names);
            $problems[] = 'Actual files: ' . implode(', ', $actual_names);
        }

        // Scan the oldest retained file first, ending with the active log.
        $ordered_files = [];
        $unexpected_files = [];

        foreach ($files as $path) {
            $name = basename($path);

            if ($name === self::LOG_NAME . '.log') {
                $ordered_files[0] = $path;
                continue;
            }

            if (
                preg_match('/^olog-rotation_([1-9][0-9]*)\.log$/D', $name, $matches) === 1
                && (int) $matches[1] <= self::MAX_HISTORY
            ) {
                $ordered_files[(int) $matches[1]] = $path;
                continue;
            }

            $unexpected_files[] = $name;
        }

        krsort($ordered_files, SORT_NUMERIC);

        $observed = [];
        $last_sequences = [];
        $file_sizes = [];
        $invalid = [];
        $duplicates = [];
        $unexpected = [];
        $oversized_files = [];
        $out_of_order = [];

        foreach ($ordered_files as $path) {
            $name = basename($path);
            $content = file_get_contents($path);

            self::assertIsString($content);

            $file_sizes[] = $name . ': ' . strlen($content) . ' bytes';

            if (strlen($content) > self::MAX_FILE_BYTES) {
                $oversized_files[] = $name;
            }

            if ($content === '') {
                $invalid[] = "{$name}: empty log file";
                continue;
            }

            $lines = explode("\n", $content);
            $tail = array_pop($lines);

            if ($tail !== '') {
                $invalid[] = "{$name}: incomplete final record";
            }

            foreach ($lines as $offset => $line) {
                $location = $name . ':' . ($offset + 1);

                $matched = preg_match(
                    '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] - \[INFO\]'
                    . ' - \[OLogProcessTest\] - \[OLogWriter\.php - \d+\]'
                    . ' - OFW-OLOG worker=(\d+) seq=(\d+) payload=([A-Z]+)\r?$/D',
                    $line,
                    $matches
                );

                if ($matched !== 1) {
                    $invalid[] = "{$location}: invalid format";
                    continue;
                }

                $worker = (int) $matches[1];
                $sequence = (int) $matches[2];
                $identity = $matches[1] . ':' . $matches[2];

                if (!array_key_exists($identity, $expected)) {
                    $unexpected[] = "{$identity} at {$location}";
                    continue;
                }

                if ($matches[3] !== $expected[$identity]) {
                    $invalid[] = "{$location}: invalid payload for {$identity}";
                    continue;
                }

                if (isset($observed[$identity])) {
                    $duplicates[] = "{$identity} at {$location}";
                    continue;
                }

                if ($sequence <= ($last_sequences[$worker] ?? 0)) {
                    $out_of_order[] = "{$identity} at {$location}";
                }

                $last_sequences[$worker] = $sequence;
                $observed[$identity] = true;
            }
        }

        $missing = array_keys(array_diff_key($expected, $observed));

        $details = [
            'Writer warnings' => $warnings,
            'Writer exceptions' => $exceptions,
            'Missing OLog records' => $missing,
            'Duplicate OLog records' => $duplicates,
            'Unexpected OLog records' => $unexpected,
            'Invalid log records' => $invalid,
            'Oversized log files' => $oversized_files,
            'Unexpected log files' => $unexpected_files,
            'Records out of order' => $out_of_order
        ];

        if ($rejected !== 0) {
            $problems[] = "Rejected writes: {$rejected}";
        }

        foreach ($details as $label => $items) {
            if ($items !== []) {
                $problems[] = $label . ': ' . implode('; ', $items);
            }
        }

        $summary = [
            'Expected records: ' . count($expected),
            "Attempted writes: {$attempted}",
            "Accepted writes: {$accepted}",
            "Rejected writes: {$rejected}",
            'Writer warnings: ' . count($warnings),
            'Writer exceptions: ' . count($exceptions),
            'Recovered unique valid records: ' . count($observed),
            'Missing records: ' . count($missing),
            'Duplicate records: ' . count($duplicates),
            'Unexpected records: ' . count($unexpected),
            'Invalid records: ' . count($invalid),
            'Oversized files: ' . count($oversized_files),
            'Unexpected files: ' . count($unexpected_files),
            'Out-of-order records: ' . count($out_of_order),
            ...$file_sizes
        ];

        self::assertSame(
            [],
            $problems,
            implode("\n", $summary) . "\n" . implode("\n", $problems)
        );
    }
}

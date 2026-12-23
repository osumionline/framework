<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ORMResultsCacheBenchmarkTest extends TestCase {
    /**
     * Execute an isolated results cache benchmark process.
     *
     * @param list<string> $arguments Additional CLI arguments.
     * @return array{
     *     exit_code: int,
     *     stdout: string,
     *     stderr: string
     * } Process result.
     */
    private static function execute(array $arguments): array {
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2)
                . '/benchmarks/orm-results-cache.php',
            ...$arguments
        ];

        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w']
            ],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException(
                'Cannot launch results cache benchmark.'
            );
        }

        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit_code = proc_close($process);

        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException(
                'Cannot read results cache benchmark output.'
            );
        }

        return [
            'exit_code' => $exit_code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Verify a timing benchmark mode.
     *
     * @param string $mode Benchmark mode.
     * @param int $expected_queries Expected SQL query count.
     * @param int $expected_entries Expected cached entries.
     * @return void
     */
    #[DataProvider('timingModeProvider')]
    public function testTimingBenchmarkReport(
        string $mode,
        int $expected_queries,
        int $expected_entries
    ): void {
        $result = self::execute([
            '--mode=' . $mode,
            '--iterations=2',
            '--samples=2',
            '--warmup=1',
            '--json'
        ]);

        self::assertSame(
            0,
            $result['exit_code'],
            $result['stderr']
        );

        $report = json_decode(
            $result['stdout'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            'orm-s15-v1',
            $report['scenario_version']
        );

        self::assertSame($mode, $report['mode']);

        self::assertTrue(
            $report['has_results_cache_policy']
        );

        self::assertFalse(
            $report['uses_native_database']
        );

        self::assertSame('UTC', $report['timezone']);

        self::assertSame(
            3,
            $report['timestamp_precision']
        );

        self::assertSame(
            128,
            $report['configured_max_entries']
        );

        self::assertSame(
            65536,
            $report['configured_max_entry_bytes']
        );

        self::assertSame(
            $mode !== 'disabled',
            $report['cache_enabled']
        );

        self::assertNull($report['memory']);

        self::assertCount(3, $report['results']);

        $scenarios = [
            'orm.find_one' => 1,
            'orm.where' => 8,
            'orm.all' => 8
        ];

        foreach ($scenarios as $name => $expected_rows) {
            self::assertArrayHasKey(
                $name,
                $report['results']
            );

            $scenario = $report['results'][$name];

            self::assertSame(
                $expected_rows,
                $scenario['rows_per_operation']
            );

            self::assertSame(
                6,
                $scenario['operations_including_warmup']
            );

            self::assertSame(
                $expected_queries,
                $scenario['sql_queries']
            );

            self::assertSame(
                $expected_queries,
                $scenario['expected_sql_queries']
            );

            self::assertSame(
                $expected_entries,
                $scenario['cache_entries']
            );

            self::assertCount(
                2,
                $scenario['samples_ns_per_op']
            );

            self::assertGreaterThan(
                0,
                $scenario['median_ns_per_op']
            );

            self::assertGreaterThan(
                0,
                $scenario['p95_ns_per_op']
            );
        }
    }

    /**
     * Provide supported timing benchmark modes.
     *
     * @return array<string, array{string, int, int}>
     */
    public static function timingModeProvider(): array {
        return [
            'cache hit' => [
                'hit',
                0,
                1
            ],
            'cache miss' => [
                'miss',
                6,
                1
            ],
            'globally disabled' => [
                'disabled',
                6,
                0
            ],
            'fresh query' => [
                'fresh',
                6,
                0
            ],
            'active transaction' => [
                'transaction',
                6,
                0
            ]
        ];
    }

    /**
     * Verify cache retention during distinct queries.
     *
     * @param string $mode Memory benchmark mode.
     * @param bool $enabled Whether caching is enabled.
     * @param int $expected_entries Expected final entries.
     * @return void
     */
    #[DataProvider('memoryModeProvider')]
    public function testMemoryBenchmarkReport(
        string $mode,
        bool $enabled,
        int $expected_entries
    ): void {
        $result = self::execute([
            '--mode=' . $mode,
            '--memory-iterations=260',
            '--json'
        ]);

        self::assertSame(
            0,
            $result['exit_code'],
            $result['stderr']
        );

        $report = json_decode(
            $result['stdout'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            'orm-s15-v1',
            $report['scenario_version']
        );

        self::assertSame($mode, $report['mode']);

        self::assertTrue(
            $report['has_results_cache_policy']
        );

        self::assertSame(
            $enabled,
            $report['cache_enabled']
        );

        self::assertSame([], $report['results']);

        self::assertIsArray($report['memory']);

        $memory = $report['memory'];

        self::assertSame(
            260,
            $memory['iterations']
        );

        self::assertSame(
            260,
            $memory['sql_queries']
        );

        self::assertSame(
            $enabled,
            $memory['cache_enabled']
        );

        self::assertSame(
            128,
            $memory['configured_max_entries']
        );

        self::assertCount(
            6,
            $memory['checkpoints']
        );

        self::assertSame(
            0,
            $memory['initial']['cache_entries']
        );

        self::assertSame(
            260,
            $memory['final']['operations']
        );

        self::assertSame(
            $expected_entries,
            $memory['final']['cache_entries']
        );

        foreach ($memory['checkpoints'] as $checkpoint) {
            $expected = $enabled
                ? min(
                    $checkpoint['operations'],
                    128
                )
                : 0;

            self::assertSame(
                $expected,
                $checkpoint['cache_entries']
            );

            self::assertGreaterThan(
                0,
                $checkpoint['memory_usage_bytes']
            );

            self::assertGreaterThanOrEqual(
                $checkpoint['memory_usage_bytes'],
                $checkpoint['memory_allocated_bytes']
            );
        }

        self::assertSame(
            0,
            $memory['after_invalidation']['cache_entries']
        );

        self::assertIsInt(
            $memory['retained_memory_delta_bytes']
        );

        self::assertIsInt(
            $memory['allocated_memory_delta_bytes']
        );

        self::assertIsInt(
            $memory['memory_released_by_invalidation_bytes']
        );
    }

    /**
     * Provide supported memory benchmark modes.
     *
     * @return array<string, array{string, bool, int}>
     */
    public static function memoryModeProvider(): array {
        return [
            'bounded result cache' => [
                'memory-enabled',
                true,
                128
            ],
            'disabled result cache' => [
                'memory-disabled',
                false,
                0
            ]
        ];
    }

    /**
     * Verify that invalid options prevent execution.
     *
     * @param string $argument Invalid CLI argument.
     * @return void
     */
    #[DataProvider('invalidOptionProvider')]
    public function testRejectsInvalidBenchmarkOptions(
        string $argument
    ): void {
        $result = self::execute([
            $argument,
            '--json'
        ]);

        self::assertNotSame(
            0,
            $result['exit_code']
        );
    }

    /**
     * Provide invalid benchmark options.
     *
     * @return array<string, array{string}>
     */
    public static function invalidOptionProvider(): array {
        return [
            'unknown mode' => [
                '--mode=unknown'
            ],
            'zero iterations' => [
                '--iterations=0'
            ],
            'zero samples' => [
                '--samples=0'
            ],
            'negative warmup' => [
                '--warmup=-1'
            ],
            'zero memory iterations' => [
                '--memory-iterations=0'
            ],
            'invalid memory iterations' => [
                '--memory-iterations=abc'
            ],
            'invalid revision' => [
                '--revision=invalid'
            ],
            'invalid framework directory' => [
                '--framework-dir=invalid-ofw-directory'
            ]
        ];
    }
}

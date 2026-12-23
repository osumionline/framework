<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ORMTimestampBenchmarkTest extends TestCase {
    /**
     * Execute an isolated timestamp benchmark process.
     *
     * @param list<string> $arguments Additional CLI arguments.
     *
     * @return array{
     *     exit_code: int,
     *     stdout: string,
     *     stderr: string
     * }
     */
    private static function execute(array $arguments): array {
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/benchmarks/orm-timestamp.php',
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
                'Cannot launch timestamp benchmark process.'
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
                'Cannot read timestamp benchmark output.'
            );
        }

        return [
            'exit_code' => $exit_code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Verify all timestamp benchmark scenarios and report metadata.
     *
     * @param int $precision Timestamp precision.
     *
     * @return void
     */
    #[DataProvider('precisionProvider')]
    public function testTimestampBenchmarkReport(
        int $precision
    ): void {
        $result = self::execute([
            '--precision=' . $precision,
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
            'orm-s01-v1',
            $report['scenario_version']
        );

        self::assertTrue(
            $report['has_timestamp_precision']
        );

        self::assertFalse(
            $report['uses_native_database']
        );

        self::assertSame(
            $precision,
            $report['timestamp_precision']
        );

        self::assertSame('UTC', $report['timezone']);

        self::assertCount(8, $report['results']);

        $expected = [
            'orm.create_warm',
            'orm.from_warm',
            'orm.create_and_insert',
            'orm.update',
            'orm.unchanged_save',
            'orm.from_and_soft_delete',
            'orm.get_model',
            'orm.to_sql'
        ];

        foreach ($expected as $name) {
            self::assertArrayHasKey(
                $name,
                $report['results']
            );

            $scenario = $report['results'][$name];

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
     * Provide timestamp precisions used by the benchmark comparison.
     *
     * @return array<string, array{int}>
     */
    public static function precisionProvider(): array {
        return [
            'seconds' => [0],
            'milliseconds' => [3],
            'microseconds' => [6]
        ];
    }

    /**
     * Verify that invalid options prevent benchmark execution.
     *
     * @param string $argument Invalid CLI argument.
     *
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
            'negative precision' => ['--precision=-1'],
            'excess precision' => ['--precision=7'],
            'invalid precision' => ['--precision=abc'],
            'zero iterations' => ['--iterations=0'],
            'invalid directory' => ['--framework-dir=invalid-ofw-directory']
        ];
    }
}

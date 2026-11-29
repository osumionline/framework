<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RoutingCacheBenchmarkTest extends TestCase {
    /**
     * Execute the routing cache benchmark in a separate PHP process.
     *
     * @param list<string> $arguments Benchmark CLI arguments.
     *
     * @return array{exit_code: int, stdout: string, stderr: string} Process result.
     *
     * @throws RuntimeException If the child process cannot be launched or read.
     */
    private static function execute(array $arguments): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required.');
        }

        $process = proc_open(
            [
                PHP_BINARY,
                dirname(__DIR__, 2) . '/benchmarks/routing-cache.php',
                ...$arguments
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w']
            ],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot launch routing cache benchmark.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException('Cannot read routing cache benchmark output.');
        }

        return [
            'exit_code' => $exit_code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Validate the JSON report and every expected cold/warm routing scenario.
     *
     * @return void
     *
     * @throws JsonException If the benchmark emits invalid JSON.
     */
    public function testMinimalJsonReportContainsColdAndWarmLookups(): void {
        $result = self::execute([
            '--route-counts=10',
            '--iterations=1',
            '--samples=1',
            '--warmup=0',
            '--json'
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('routing-cache-b1.2-v1', $report['scenario_version']);
        self::assertSame([10], $report['route_counts']);
        self::assertSame(1, $report['iterations_per_sample']);
        self::assertSame(1, $report['sample_count']);
        self::assertTrue($report['cold_cache_reset_outside_timing']);
        self::assertTrue($report['warm_cache_primed_before_timing']);
        self::assertCount(16, $report['results']);

        foreach (['cold', 'warm'] as $mode) {
            foreach (['static', 'parameterized'] as $kind) {
                foreach (['first', 'middle', 'last', 'missing'] as $position) {
                    $key = "routing.cache.{$mode}.{$kind}.{$position}.10";
                    self::assertArrayHasKey($key, $report['results']);
                    self::assertCount(1, $report['results'][$key]['samples_ns_per_op']);
                    self::assertGreaterThan(0, $report['results'][$key]['median_ns_per_op']);
                }
            }
        }
    }

    /**
     * Reject a zero iterations value.
     *
     * @return void
     */
    public function testRejectsZeroIterations(): void {
        $result = self::execute(['--iterations=0']);
        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject a non-numeric number of samples.
     *
     * @return void
     */
    public function testRejectsInvalidSampleCount(): void {
        $result = self::execute(['--samples=invalid']);
        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject duplicate route counts.
     *
     * @return void
     */
    public function testRejectsDuplicateRouteCounts(): void {
        $result = self::execute(['--route-counts=100,100']);
        self::assertNotSame(0, $result['exit_code']);
    }
}

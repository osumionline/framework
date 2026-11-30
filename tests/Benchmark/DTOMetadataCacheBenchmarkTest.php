<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DTOMetadataCacheBenchmarkTest extends TestCase {
    /**
     * Execute the DTO metadata cache benchmark in a child PHP process.
     *
     * @param list<string> $arguments Additional CLI arguments.
     *
     * @return array{exit_code: int, stdout: string, stderr: string} Process output.
     *
     * @throws RuntimeException If the process cannot be executed or read.
     */
    private static function execute(array $arguments): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required.');
        }

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/benchmarks/dto-cache.php', ...$arguments],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w']
            ],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot launch DTO cache benchmark.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException('Cannot read DTO cache benchmark output.');
        }

        return [
            'exit_code' => $exit_code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Verify warm and cold modes and the expected timing metadata.
     *
     * @return void
     *
     * @throws JsonException If the JSON benchmark report is invalid.
     */
    public function testMinimalJsonContainsColdAndWarmDtoConstruction(): void {
        $result = self::execute([
            '--iterations=1',
            '--samples=1',
            '--warmup=0',
            '--json'
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('dto-cache-b2.1c-v1', $report['scenario_version']);
        self::assertSame(1, $report['iterations_per_sample']);
        self::assertSame(1, $report['sample_count']);
        self::assertTrue($report['cold_cache_reset_outside_timing']);
        self::assertTrue($report['warm_cache_primed_before_timing']);

        foreach (['dto.construct.cold', 'dto.construct.warm'] as $name) {
            self::assertArrayHasKey($name, $report['results']);
            self::assertCount(1, $report['results'][$name]['samples_ns_per_op']);
            self::assertGreaterThan(0, $report['results'][$name]['median_ns_per_op']);
        }
    }

    /**
     * Reject a zero number of benchmark iterations.
     *
     * @return void
     */
    public function testRejectsZeroIterations(): void {
        $result = self::execute(['--iterations=0']);
        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject an invalid sample count before executing the benchmark.
     *
     * @return void
     */
    public function testRejectsInvalidSampleCount(): void {
        $result = self::execute(['--samples=incorrect']);
        self::assertNotSame(0, $result['exit_code']);
    }
}

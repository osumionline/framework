<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProfilerBenchmarkTest extends TestCase {
    /**
     * Execute the CLI profiler benchmark in an independent PHP process.
     *
     * @param list<string> $arguments Additional CLI arguments.
     *
     * @return array{exit_code: int, stdout: string, stderr: string} Process output.
     *
     * @throws RuntimeException If the child process cannot be executed.
     */
    private static function execute(array $arguments): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required.');
        }

        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/benchmarks/profiler.php',
            ...$arguments
        ];

        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot launch profiler benchmark process.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException('Cannot read profiler benchmark output.');
        }

        return [
            'exit_code' => $exit_code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Validate scenario names, timings, and the file-output fixture.
     *
     * @return void
     *
     * @throws JsonException If the benchmark does not return valid JSON.
     */
    public function testMinimalJsonReportHasThreeProfilerModes(): void {
        $result = self::execute([
            '--iterations=1',
            '--samples=1',
            '--warmup=0',
            '--json'
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('profiler-a2-v1', $report['scenario_version']);
        self::assertSame(1, $report['iterations_per_sample']);
        self::assertSame(1, $report['sample_count']);
        self::assertFalse($report['includes_bootstrap']);
        self::assertGreaterThan(0, $report['file_bytes_after']);

        foreach (['request.disabled', 'request.enabled', 'request.file'] as $mode) {
            self::assertArrayHasKey($mode, $report['results']);
            self::assertCount(1, $report['results'][$mode]['samples_ns_per_op']);
            self::assertGreaterThan(0, $report['results'][$mode]['median_ns_per_op']);
        }

        self::assertIsFloat($report['comparison']['enabled_vs_disabled_percent']);
        self::assertIsFloat($report['comparison']['file_vs_enabled_percent']);
    }

    /**
     * Reject zero benchmark iterations before doing any measurements.
     *
     * @return void
     */
    public function testRejectsZeroIterations(): void {
        $result = self::execute(['--iterations=0']);
        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject an invalid sample count.
     *
     * @return void
     */
    public function testRejectsInvalidSampleCount(): void {
        $result = self::execute(['--samples=invalid']);
        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject negative warmup batches.
     *
     * @return void
     */
    public function testRejectsNegativeWarmup(): void {
        $result = self::execute(['--warmup=-1']);
        self::assertNotSame(0, $result['exit_code']);
    }
}

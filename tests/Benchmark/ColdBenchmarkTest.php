<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ColdBenchmarkTest extends TestCase {
    /**
     * Execute the standalone CLI benchmark and capture its result.
     *
     * @param list<string> $args CLI options.
     *
     * @return array{exit_code: int, stdout: string, stderr: string} Process result.
     *
     * @throws RuntimeException If the PHP process cannot be started or read.
     */
    private static function execute(array $args): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is unavailable.');
        }

        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/benchmarks/cold.php',
            ...$args
        ];

        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the cold benchmark process.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $code = proc_close($process);
        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException('Could not read the cold benchmark output.');
        }

        return [
            'exit_code' => $code,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];
    }

    /**
     * Confirm that the no-op worker returns a valid baseline measurement.
     *
     * @return void
     *
     * @throws \JsonException If the worker output is not JSON.
     */
    public function testNoopWorkerReturnsMemoryWithoutInternalDuration(): void {
        $result = self::execute(['--worker=noop']);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $data = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($data['internal_ns']);
        self::assertGreaterThan(0, $data['peak_bytes']);
    }

    /**
     * Ensure unsupported child scenarios fail rather than producing timings.
     *
     * @return void
     */
    public function testUnknownWorkerScenarioIsRejected(): void {
        $result = self::execute(['--worker=unknown']);

        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Reject invalid sampling options instead of running accidental workloads.
     *
     * @return void
     */
    public function testRejectsZeroSamples(): void {
        $result = self::execute(['--samples=0', '--warmup=0']);

        self::assertNotSame(0, $result['exit_code']);
    }

    /**
     * Verify a complete small benchmark report, including isolated bootstrap.
     *
     * @return void
     *
     * @throws \JsonException If the report is not valid JSON.
     */
    public function testColdReportContainsAllScenarios(): void {
        $result = self::execute(['--samples=1', '--warmup=0', '--json']);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        $report = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('cold-a1.3b-v1', $report['scenario_version']);
        self::assertSame(1, $report['sample_count']);

        foreach (
            ['noop', 'autoload', 'dto.first', 'orm.first',
             'bootstrap.0', 'bootstrap.100', 'bootstrap.500'] as $scenario
        ) {
            self::assertArrayHasKey($scenario, $report['results']);
            self::assertCount(1, $report['results'][$scenario]['wall']['samples_ns']);
            self::assertGreaterThan(
                0.0,
                $report['results'][$scenario]['wall']['median_ns']
            );
        }

        self::assertNull($report['results']['noop']['internal']);
        self::assertGreaterThan(
            0.0,
            $report['results']['bootstrap.100']['internal']['median_ns']
        );
    }
}

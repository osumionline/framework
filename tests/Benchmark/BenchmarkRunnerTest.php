<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use InvalidArgumentException;
use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/benchmarks/BenchmarkRunner.php';

final class BenchmarkRunnerTest extends TestCase {
    /**
     * Verify warmup and measured batches invoke the operation correctly.
     *
     * @return void
     */
    public function testRunsWarmupAndMeasuredOperations(): void {
        $calls = 0;

        $result = BenchmarkRunner::run(
            static function () use (&$calls): void {
                $calls++;
            },
            4,
            3,
            2
        );

        self::assertSame(20, $calls);
        self::assertSame(4, $result['iterations_per_sample']);
        self::assertSame(3, $result['sample_count']);
        self::assertSame(2, $result['warmup_batches']);
        self::assertCount(3, $result['samples_ns_per_op']);
        self::assertGreaterThan(0.0, $result['median_ns_per_op']);
        self::assertGreaterThanOrEqual(
            $result['median_ns_per_op'],
            $result['p95_ns_per_op']
        );
        self::assertGreaterThan(0.0, $result['operations_per_second']);
    }

    /**
     * Verify zero warmup and one sample are accepted.
     *
     * @return void
     */
    public function testAcceptsSingleSampleWithoutWarmup(): void {
        $calls = 0;

        $result = BenchmarkRunner::run(
            static function () use (&$calls): void {
                $calls++;
            },
            2,
            1,
            0
        );

        self::assertSame(2, $calls);
        self::assertSame(
            $result['median_ns_per_op'],
            $result['p95_ns_per_op']
        );
    }

    /**
     * Reject an invalid iteration count.
     *
     * @return void
     */
    public function testRejectsZeroIterations(): void {
        $this->expectException(InvalidArgumentException::class);

        BenchmarkRunner::run(static function (): void {}, 0);
    }

    /**
     * Reject an invalid sample count.
     *
     * @return void
     */
    public function testRejectsZeroSamples(): void {
        $this->expectException(InvalidArgumentException::class);

        BenchmarkRunner::run(static function (): void {}, 1, 0);
    }

    /**
     * Reject a negative warmup count.
     *
     * @return void
     */
    public function testRejectsNegativeWarmup(): void {
        $this->expectException(InvalidArgumentException::class);

        BenchmarkRunner::run(static function (): void {}, 1, 1, -1);
    }

    /**
     * Propagate operation failures rather than reporting invalid timings.
     *
     * @return void
     */
    public function testPropagatesOperationExceptions(): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Scenario failed');

        BenchmarkRunner::run(
            static function (): void {
                throw new RuntimeException('Scenario failed');
            },
            1,
            1,
            0
        );
    }
}
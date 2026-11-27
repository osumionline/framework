<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Debug;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\Debug\OProfiler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OProfilerTest extends TestCase {
    /**
     * Verify that profiling is disabled by default.
     *
     * @return void
     */
    public function testDisabledByDefault(): void {
        $profiler = new OProfiler();

        self::assertFalse($profiler->isEnabled());
        $profiler->start('bootstrap');
        $profiler->stop('bootstrap');
        self::assertSame([], $profiler->getMeasurements());
    }

    /**
     * Verify the elapsed time and the consistency of memory snapshots.
     *
     * @return void
     */
    public function testRecordsTimeAndMemory(): void {
        $profiler = new OProfiler(true);
        $profiler->start('bootstrap');
        $value = str_repeat('a', 1024);
        $profiler->stop('bootstrap');

        $measurements = $profiler->getMeasurements();
        self::assertCount(1, $measurements);
        self::assertSame('bootstrap', $measurements[0]['name']);
        self::assertSame(0, $measurements[0]['depth']);
        self::assertGreaterThan(0, $measurements[0]['duration_ns']);
        self::assertSame(
            $measurements[0]['memory_end_bytes'] - $measurements[0]['memory_start_bytes'],
            $measurements[0]['memory_delta_bytes']
        );
        self::assertSame(1024, strlen($value));
    }

    /**
     * Verify repeated names produce separate measurements.
     *
     * @return void
     */
    public function testSupportsRepeatedNames(): void {
        $profiler = new OProfiler(true);
        $profiler->start('middleware');
        $profiler->stop('middleware');
        $profiler->start('middleware');
        $profiler->stop('middleware');

        self::assertCount(2, $profiler->getMeasurements());
        self::assertSame(
            'middleware',
            $profiler->getMeasurements()[1]['name']
        );
    }

    /**
     * Verify nesting records completion order and depth.
     *
     * @return void
     */
    public function testNestedMeasurements(): void {
        $profiler = new OProfiler(true);
        $profiler->start('request');
        $profiler->start('routing');
        $profiler->stop('routing');
        $profiler->stop('request');

        $measurements = $profiler->getMeasurements();

        self::assertSame(
            ['routing', 'request'],
            array_column($measurements, 'name')
        );
        self::assertSame(
            [1, 0],
            array_column($measurements, 'depth')
        );
        self::assertGreaterThanOrEqual(
            $measurements[0]['duration_ns'],
            $measurements[1]['duration_ns']
        );
    }

    /**
     * Verify an invalid close does not destroy the active stack.
     *
     * @return void
     */
    public function testRejectsOutOfOrderStopAndPreservesStack(): void {
        $profiler = new OProfiler(true);
        $profiler->start('parent');
        $profiler->start('child');

        try {
            $profiler->stop('parent');
            self::fail(
                'Expected LogicException for out-of-order profiler stop.'
            );
        } catch (LogicException) {
            self::assertSame([], $profiler->getMeasurements());
        }

        $profiler->stop('child');
        $profiler->stop('parent');

        self::assertCount(2, $profiler->getMeasurements());
    }

    /**
     * Verify stopping without a started measurement fails.
     *
     * @return void
     */
    public function testRejectsStopWithoutStart(): void {
        $this->expectException(LogicException::class);

        (new OProfiler(true))->stop('not-started');
    }

    /**
     * Verify blank names are not accepted when profiling is enabled.
     *
     * @return void
     */
    public function testRejectsBlankNames(): void {
        $this->expectException(InvalidArgumentException::class);

        (new OProfiler(true))->start('  ');
    }

    /**
     * Verify a measured operation returns its original result.
     *
     * @return void
     */
    public function testMeasureReturnsOriginalValue(): void {
        $profiler = new OProfiler(true);

        $result = $profiler->measure(
            'calculate',
            static fn (): int => 42
        );

        self::assertSame(42, $result);
        self::assertSame(
            'calculate',
            $profiler->getMeasurements()[0]['name']
        );
    }

    /**
     * Verify an operation exception is rethrown and its timing is recorded.
     *
     * @return void
     */
    public function testMeasureStopsOnException(): void {
        $profiler = new OProfiler(true);
        $failure = new RuntimeException('Original failure');

        try {
            $profiler->measure(
                'failed',
                static function () use ($failure): void {
                    throw $failure;
                }
            );

            self::fail('Expected the operation exception.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertCount(1, $profiler->getMeasurements());
        self::assertSame(
            'failed',
            $profiler->getMeasurements()[0]['name']
        );
    }

    /**
     * Verify a disabled profiler executes the operation without recording it.
     *
     * @return void
     */
    public function testDisabledMeasureStillExecutesCallback(): void {
        $profiler = new OProfiler();
        $calls = 0;

        $result = $profiler->measure(
            'test',
            static function () use (&$calls): string {
                $calls++;
                return 'done';
            }
        );

        self::assertSame('done', $result);
        self::assertSame(1, $calls);
        self::assertSame([], $profiler->getMeasurements());
    }

    /**
     * Verify reset clears both completed and unfinished measurements.
     *
     * @return void
     */
    public function testResetClearsActiveAndCompletedMeasurements(): void {
        $profiler = new OProfiler(true);

        $profiler->start('finished');
        $profiler->stop('finished');
        $profiler->start('unfinished');
        $profiler->reset();

        self::assertSame([], $profiler->getMeasurements());

        $profiler->start('new');
        $profiler->stop('new');

        self::assertSame(
            ['new'],
            array_column($profiler->getMeasurements(), 'name')
        );
    }
}

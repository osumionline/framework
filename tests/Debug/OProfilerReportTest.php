<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Debug;

use Osumi\OsumiFramework\Debug\OProfiler;
use PHPUnit\Framework\TestCase;

final class OProfilerReportTest extends TestCase {
    /**
     * Verify a disabled profiler produces an empty, complete report.
     *
     * @return void
     */
    public function testDisabledProfilerReturnsEmptyReport(): void {
        $profiler = new OProfiler();

        self::assertSame([
            'format_version' => 1,
            'enabled' => false,
            'complete' => true,
            'active_count' => 0,
            'measurement_count' => 0,
            'measurements' => [],
            'summary' => []
        ], $profiler->getReport());
    }

    /**
     * Verify repeated spans share one summary while retaining their samples.
     *
     * @return void
     */
    public function testReportGroupsRepeatedMeasurements(): void {
        $profiler = new OProfiler(true);
        $profiler->start('request.routing');
        $profiler->stop('request.routing');
        $profiler->start('request.routing');
        $profiler->stop('request.routing');

        $report = $profiler->getReport();
        $durations = array_column(
            $report['measurements'],
            'duration_ns'
        );
        $summary = $report['summary'][0];

        self::assertSame(2, $report['measurement_count']);
        self::assertCount(2, $durations);
        self::assertCount(1, $report['summary']);
        self::assertSame('request.routing', $summary['name']);
        self::assertSame(2, $summary['count']);
        self::assertSame(
            array_sum($durations),
            $summary['total_duration_ns']
        );
        self::assertSame(
            min($durations),
            $summary['min_duration_ns']
        );
        self::assertSame(
            max($durations),
            $summary['max_duration_ns']
        );
        self::assertSame(
            (float) array_sum($durations) / 2,
            $summary['average_duration_ns']
        );
    }

    /**
     * Verify nested spans retain their inclusive times and completion order.
     *
     * @return void
     */
    public function testReportPreservesNestedMeasurements(): void {
        $profiler = new OProfiler(true);
        $profiler->start('request.total');
        $profiler->start('request.routing');
        $profiler->stop('request.routing');
        $profiler->stop('request.total');

        $report = $profiler->getReport();

        self::assertTrue($report['complete']);
        self::assertSame(
            ['request.routing', 'request.total'],
            array_column($report['measurements'], 'name')
        );
        self::assertSame(
            [1, 0],
            array_column($report['measurements'], 'depth')
        );
        self::assertGreaterThanOrEqual(
            $report['measurements'][0]['duration_ns'],
            $report['measurements'][1]['duration_ns']
        );
        self::assertCount(2, $report['summary']);
    }

    /**
     * Verify incomplete reports do not implicitly close active measurements.
     *
     * @return void
     */
    public function testReportMarksActiveMeasurementsAsIncomplete(): void {
        $profiler = new OProfiler(true);
        $profiler->start('request.total');

        $during = $profiler->getReport();

        self::assertFalse($during['complete']);
        self::assertSame(1, $during['active_count']);
        self::assertSame(0, $during['measurement_count']);

        $profiler->stop('request.total');

        $after = $profiler->getReport();

        self::assertTrue($after['complete']);
        self::assertSame(0, $after['active_count']);
        self::assertSame(1, $after['measurement_count']);

        $profiler->reset();

        self::assertSame(
            0,
            $profiler->getReport()['measurement_count']
        );
    }

    /**
     * Verify JSON serialization preserves the report and its number types.
     *
     * @return void
     *
     * @throws \JsonException If JSON serialization fails.
     */
    public function testJsonMatchesStructuredReport(): void {
        $profiler = new OProfiler(true);

        $result = $profiler->measure(
            'request.component.render',
            static fn(): int => 42
        );

        self::assertSame(42, $result);

        $decoded = json_decode(
            $profiler->toJson(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            $profiler->getReport(),
            $decoded
        );
        self::assertSame(
            'request.component.render',
            $decoded['summary'][0]['name']
        );
    }
}

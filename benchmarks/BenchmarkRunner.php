<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Benchmarks;

use Closure;
use InvalidArgumentException;

/**
 * Measure repeatable operations without depending on the framework runtime.
 */
final class BenchmarkRunner {
    /**
     * Execute warmup batches and collect per-operation timings.
     *
     * Each sample measures a batch of operations to reduce timer overhead.
     * Garbage collection is performed before, not during, each sample.
     *
     * @param Closure():void $operation Operation to measure.
     * @param int $iterations Number of operations per sample.
     * @param int $samples Number of measured samples.
     * @param int $warmup Number of unmeasured warmup batches.
     *
     * @return array{
     *     iterations_per_sample: int,
     *     sample_count: int,
     *     warmup_batches: int,
     *     samples_ns_per_op: list<float>,
     *     median_ns_per_op: float,
     *     p95_ns_per_op: float,
     *     min_ns_per_op: float,
     *     max_ns_per_op: float,
     *     operations_per_second: float
     * } Benchmark measurements.
     *
     * @throws InvalidArgumentException If the sampling configuration is invalid.
     */
    public static function run(
        Closure $operation,
        int $iterations = 200,
        int $samples = 15,
        int $warmup = 2
    ): array {
        if ($iterations < 1 || $samples < 1 || $warmup < 0) {
            throw new InvalidArgumentException(
                'Iterations and samples must be positive; warmup must not be negative.'
            );
        }

        for ($batch = 0; $batch < $warmup; $batch++) {
            for ($i = 0; $i < $iterations; $i++) {
                $operation();
            }
        }

        /** @var list<float> $durations */
        $durations = [];

        for ($sample = 0; $sample < $samples; $sample++) {
            gc_collect_cycles();
            $start = hrtime(true);

            for ($i = 0; $i < $iterations; $i++) {
                $operation();
            }

            $elapsed = max(1, hrtime(true) - $start);
            $durations[] = $elapsed / $iterations;
        }

        $sorted = $durations;
        sort($sorted, SORT_NUMERIC);

        $middle = intdiv($samples, 2);
        $median = $samples % 2 === 1
            ? $sorted[$middle]
            : ($sorted[$middle - 1] + $sorted[$middle]) / 2;

        $p95_index = (int) ceil($samples * 0.95) - 1;
        $p95 = $sorted[$p95_index];

        return [
            'iterations_per_sample' => $iterations,
            'sample_count' => $samples,
            'warmup_batches' => $warmup,
            'samples_ns_per_op' => $durations,
            'median_ns_per_op' => $median,
            'p95_ns_per_op' => $p95,
            'min_ns_per_op' => $sorted[0],
            'max_ns_per_op' => $sorted[$samples - 1],
            'operations_per_second' => 1_000_000_000 / $median
        ];
    }
}
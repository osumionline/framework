<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Debug;

use InvalidArgumentException;
use LogicException;

/**
 * Collect request-local timing and memory measurements.
 *
 * Measurements are recorded in completion order. Nested spans include the
 * execution time of their children; they must be closed in LIFO order.
 */
final class OProfiler {
    /**
     * @var list<array{name: string, started_ns: int, memory_start_bytes: int}>
     */
    private array $active = [];

    /**
     * @var list<array{
     *     name: string,
     *     depth: int,
     *     duration_ns: int,
     *     memory_start_bytes: int,
     *     memory_end_bytes: int,
     *     memory_delta_bytes: int
     * }>
     */
    private array $measurements = [];

    /**
     * Create a profiler, disabled by default.
     *
     * @param bool $enabled Whether to collect measurements.
     */
    public function __construct(
        private readonly bool $enabled = false
    ) {
    }

    /**
     * Check whether the profiler collects measurements.
     *
     * @return bool True when profiling is enabled.
     */
    public function isEnabled(): bool {
        return $this->enabled;
    }

    /**
     * Start a named measurement.
     *
     * @param string $name Measurement name.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an enabled measurement has an empty name.
     */
    public function start(string $name): void {
        if (!$this->enabled) {
            return;
        }

        $name = self::normalizeName($name);

        $this->active[] = [
            'name' => $name,
            'started_ns' => hrtime(true),
            'memory_start_bytes' => memory_get_usage(false)
        ];
    }

    /**
     * Stop the most recently started measurement.
     *
     * @param string $name Name of the measurement to close.
     *
     * @return void
     *
     * @throws InvalidArgumentException If an enabled measurement has an empty name.
     * @throws LogicException If no matching measurement is active at the top of the stack.
     */
    public function stop(string $name): void {
        if (!$this->enabled) {
            return;
        }

        $name = self::normalizeName($name);
        $depth = count($this->active);

        if ($depth === 0) {
            throw new LogicException(
                "No active profiler measurement to stop: '{$name}'."
            );
        }

        $active = $this->active[$depth - 1];

        if ($active['name'] !== $name) {
            throw new LogicException(
                "Profiler measurement '{$name}' cannot close while '{$active['name']}' is active."
            );
        }

        $ended_ns = hrtime(true);
        $memory_end_bytes = memory_get_usage(false);

        array_pop($this->active);

        $this->measurements[] = [
            'name' => $name,
            'depth' => $depth - 1,
            'duration_ns' => max(0, $ended_ns - $active['started_ns']),
            'memory_start_bytes' => $active['memory_start_bytes'],
            'memory_end_bytes' => $memory_end_bytes,
            'memory_delta_bytes' => $memory_end_bytes - $active['memory_start_bytes']
        ];
    }

    /**
     * Execute and time an operation, closing the measurement on exceptions.
     *
     * @template TResult
     *
     * @param string $name Measurement name.
     * @param callable():TResult $operation Operation to execute.
     *
     * @return TResult Value returned by the operation.
     *
     * @throws InvalidArgumentException If an enabled measurement has an empty name.
     * @throws LogicException If the measurement stack becomes inconsistent.
     */
    public function measure(string $name, callable $operation): mixed {
        if (!$this->enabled) {
            return $operation();
        }

        $this->start($name);

        try {
            return $operation();
        } finally {
            $this->stop($name);
        }
    }

    /**
     * Get completed measurements, including the time spent in nested spans.
     *
     * Memory deltas are snapshots, not per-span peak memory measurements.
     *
     * @return list<array{
     *     name: string,
     *     depth: int,
     *     duration_ns: int,
     *     memory_start_bytes: int,
     *     memory_end_bytes: int,
     *     memory_delta_bytes: int
     * }> Completed measurements in completion order.
     */
    public function getMeasurements(): array {
        return $this->measurements;
    }

    /**
     * Export completed measurements and an inclusive summary grouped by name.
     *
     * Measurements are kept in completion order. Timings include nested spans,
     * so totals from different groups must not be added together.
     *
     * @return array{
     *     format_version: int,
     *     enabled: bool,
     *     complete: bool,
     *     active_count: int,
     *     measurement_count: int,
     *     measurements: list<array{
     *         name: string,
     *         depth: int,
     *         duration_ns: int,
     *         memory_start_bytes: int,
     *         memory_end_bytes: int,
     *         memory_delta_bytes: int
     *     }>,
     *     summary: list<array{
     *         name: string,
     *         count: int,
     *         total_duration_ns: int,
     *         min_duration_ns: int,
     *         max_duration_ns: int,
     *         average_duration_ns: float
     *     }>
     * } Profiler report.
     */
    public function getReport(): array {
        /**
         * @var array<string, array{
         *     name: string,
         *     count: int,
         *     total_duration_ns: int,
         *     min_duration_ns: int,
         *     max_duration_ns: int,
         *     average_duration_ns: float
         * }>
         */
        $grouped = [];

        foreach ($this->measurements as $measurement) {
            $name = $measurement['name'];
            $duration_ns = $measurement['duration_ns'];

            if (!array_key_exists($name, $grouped)) {
                $grouped[$name] = [
                    'name' => $name,
                    'count' => 1,
                    'total_duration_ns' => $duration_ns,
                    'min_duration_ns' => $duration_ns,
                    'max_duration_ns' => $duration_ns,
                    'average_duration_ns' => (float) $duration_ns
                ];
                continue;
            }

            $grouped[$name]['count']++;
            $grouped[$name]['total_duration_ns'] += $duration_ns;
            $grouped[$name]['min_duration_ns'] = min(
                $grouped[$name]['min_duration_ns'],
                $duration_ns
            );
            $grouped[$name]['max_duration_ns'] = max(
                $grouped[$name]['max_duration_ns'],
                $duration_ns
            );
        }

        foreach ($grouped as &$group) {
            $group['average_duration_ns'] =
                (float) $group['total_duration_ns'] / $group['count'];
        }
        unset($group);

        return [
            'format_version' => 1,
            'enabled' => $this->enabled,
            'complete' => $this->active === [],
            'active_count' => count($this->active),
            'measurement_count' => count($this->measurements),
            'measurements' => $this->measurements,
            'summary' => array_values($grouped)
        ];
    }

    /**
     * Serialize the profiler report to JSON.
     *
     * @return string JSON representation of the report.
     *
     * @throws \JsonException If report serialization fails.
     */
    public function toJson(): string {
        return json_encode(
            $this->getReport(),
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_SLASHES |
                JSON_PRESERVE_ZERO_FRACTION |
                JSON_THROW_ON_ERROR
        );
    }

    /**
     * Discard completed and unfinished measurements.
     *
     * @return void
     */
    public function reset(): void {
        $this->active = [];
        $this->measurements = [];
    }

    /**
     * Normalize a measurement name.
     *
     * @param string $name Raw measurement name.
     *
     * @return string Nonempty trimmed name.
     *
     * @throws InvalidArgumentException If the name is blank.
     */
    private static function normalizeName(string $name): string {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException(
                'Profiler measurement name cannot be empty.'
            );
        }

        return $name;
    }
}

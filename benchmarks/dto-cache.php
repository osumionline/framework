<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkDTO;
use Osumi\OsumiFramework\DTO\ODTOMetadataCache;
use Osumi\OsumiFramework\Web\ORequest;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('DTO cache benchmarks require PHP CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/Fixtures/BenchmarkDTO.php';

/**
 * Read a strictly numeric CLI benchmark option.
 *
 * @param array<string, string|false> $options Parsed CLI options.
 * @param string $name Option name.
 * @param int $default Value used when omitted.
 * @param int $minimum Smallest accepted value.
 * @param int $maximum Largest accepted value.
 *
 * @return int Validated integer value.
 *
 * @throws InvalidArgumentException If the option is not a valid integer.
 */
function dtoCacheOption(
    array $options,
    string $name,
    int $default,
    int $minimum,
    int $maximum
): int {
    if (!array_key_exists($name, $options)) {
        return $default;
    }

    $raw = $options[$name];
    $value = is_string($raw) && preg_match('/^\d+$/D', $raw) === 1
        ? filter_var($raw, FILTER_VALIDATE_INT)
        : false;

    if ($value === false || $value < $minimum || $value > $maximum) {
        throw new InvalidArgumentException(
            "Option --{$name} must be an integer between {$minimum} and {$maximum}."
        );
    }

    return $value;
}

/**
 * Measure DTO construction with fresh or already-cached class definitions.
 *
 * Cold mode clears metadata before every construction, outside the timed
 * interval. Both modes include ODTO construction and the same two hrtime()
 * calls per operation. This models class metadata reuse, not PHP-FPM itself.
 *
 * @param ORequest $request Reusable request fixture.
 * @param bool $cold Whether metadata must be read from reflection each time.
 * @param int $iterations Number of constructions per sample.
 * @param int $samples Number of timed samples.
 * @param int $warmup Number of untimed sample batches.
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
 * } Timing report.
 */
function dtoCacheMeasure(
    ORequest $request,
    bool $cold,
    int $iterations,
    int $samples,
    int $warmup
): array {
    ODTOMetadataCache::clear();

    if (!$cold) {
        new BenchmarkDTO($request);
    }

    for ($batch = 0; $batch < $warmup; $batch++) {
        for ($i = 0; $i < $iterations; $i++) {
            if ($cold) {
                ODTOMetadataCache::clear();
            }
            new BenchmarkDTO($request);
        }
    }

    /** @var list<float> $durations */
    $durations = [];
    $sink = null;

    for ($sample = 0; $sample < $samples; $sample++) {
        gc_collect_cycles();
        $elapsed_ns = 0;

        for ($i = 0; $i < $iterations; $i++) {
            if ($cold) {
                ODTOMetadataCache::clear();
            }

            $started_at = hrtime(true);
            $sink = new BenchmarkDTO($request);
            $elapsed_ns += hrtime(true) - $started_at;
        }

        $durations[] = $elapsed_ns / $iterations;
    }

    // Keep an observable reference to the final result and validate it.
    if (!$sink instanceof BenchmarkDTO || !$sink->isValid() || $sink->id !== 42) {
        throw new LogicException('Invalid DTO cache benchmark result.');
    }

    $sorted = $durations;
    sort($sorted, SORT_NUMERIC);
    $middle = intdiv($samples, 2);
    $median = $samples % 2 === 1
        ? $sorted[$middle]
        : ($sorted[$middle - 1] + $sorted[$middle]) / 2.0;

    return [
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
        'samples_ns_per_op' => $durations,
        'median_ns_per_op' => $median,
        'p95_ns_per_op' => $sorted[(int) ceil($samples * 0.95) - 1],
        'min_ns_per_op' => $sorted[0],
        'max_ns_per_op' => $sorted[$samples - 1],
        'operations_per_second' => 1_000_000_000 / $median
    ];
}

$options = getopt('', ['iterations:', 'samples:', 'warmup:', 'json']);
if ($options === false) {
    throw new InvalidArgumentException('Cannot parse DTO cache benchmark options.');
}

$iterations = dtoCacheOption($options, 'iterations', 200, 1, 1000);
$samples = dtoCacheOption($options, 'samples', 15, 1, 100);
$warmup = dtoCacheOption($options, 'warmup', 2, 0, 20);

$request = new ORequest([
    'method' => 'POST',
    'headers' => ['X-Request-ID' => 'benchmark-001'],
    'params' => [
        'id' => '42',
        'name' => 'Benchmark',
        'active' => 'true',
        'price' => '12.5',
        'note' => 'present'
    ]
]);

try {
    $verification = new BenchmarkDTO($request);
    if (!$verification->isValid() || $verification->id !== 42) {
        throw new LogicException('Invalid benchmark DTO fixture.');
    }

    $results = [
        'dto.construct.cold' => dtoCacheMeasure($request, true, $iterations, $samples, $warmup),
        'dto.construct.warm' => dtoCacheMeasure($request, false, $iterations, $samples, $warmup)
    ];

    $report = [
        'format_version' => 2,
        'scenario_version' => 'dto-cache-b2.1c-v1',
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
        'cold_cache_reset_outside_timing' => true,
        'warm_cache_primed_before_timing' => true,
        'per_operation_timer_overhead_included' => true,
        'process_peak_memory_bytes' => memory_get_peak_usage(true),
        'results' => $results
    ];

    if (array_key_exists('json', $options)) {
        echo json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES |
            JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
    } else {
        printf(
            "PHP %s | %d constructions/sample | %d samples | %d warmup batches\n\n",
            PHP_VERSION,
            $iterations,
            $samples,
            $warmup
        );

        foreach ($results as $name => $result) {
            printf(
                "%-24s median: %10.3f us | p95: %10.3f us | %12.1f ops/s\n",
                $name,
                $result['median_ns_per_op'] / 1_000,
                $result['p95_ns_per_op'] / 1_000,
                $result['operations_per_second']
            );
        }

        echo "\nCold resets metadata outside timing; warm reuses it.\n";
    }
} finally {
    ODTOMetadataCache::clear();
}

<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\RoutingScenarioFactory;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\ORouteMatcherCache;
use Osumi\OsumiFramework\Routing\OUrl;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Routing cache benchmarks require PHP CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/RoutingScenarioFactory.php';

/**
 * Parse and validate a bounded integer CLI option.
 *
 * @param array<string, string|false> $options CLI options.
 * @param string $name Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum value.
 * @param int $maximum Maximum value.
 *
 * @return int Parsed option.
 *
 * @throws InvalidArgumentException If the value is invalid.
 */
function routingCacheReadOption(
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
    $parsed = is_string($raw) && preg_match('/^\d+$/D', $raw) === 1
        ? filter_var($raw, FILTER_VALIDATE_INT)
        : false;

    if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
        throw new InvalidArgumentException(
            "Option --{$name} must be an integer between {$minimum} and {$maximum}."
        );
    }

    return $parsed;
}

/**
 * Parse unique route counts supported by the existing scenario factory.
 *
 * @param array<string, string|false> $options CLI options.
 *
 * @return list<int> Route counts.
 *
 * @throws InvalidArgumentException If the list is invalid.
 */
function routingCacheReadCounts(array $options): array {
    if (!array_key_exists('route-counts', $options)) {
        return [10, 100, 500];
    }

    $raw = $options['route-counts'];
    if (!is_string($raw) || $raw === '') {
        throw new InvalidArgumentException('Option --route-counts requires a value.');
    }

    $counts = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part === '' || preg_match('/^\d+$/D', $part) !== 1) {
            throw new InvalidArgumentException('Invalid route count.');
        }

        $count = filter_var($part, FILTER_VALIDATE_INT);
        if (
            $count === false || $count < 3 || $count > 1000 ||
            in_array($count, $counts, true)
        ) {
            throw new InvalidArgumentException(
                'Option --route-counts requires unique integers between 3 and 1000.'
            );
        }

        $counts[] = $count;
    }

    return $counts;
}

/**
 * Check that the request fixture resolves to the expected route.
 *
 * @param string $url Request URL.
 * @param bool $parameterized Whether the fixture has dynamic parameters.
 * @param bool $exists Whether the route should exist.
 *
 * @return void
 *
 * @throws LogicException If the fixture is incorrect.
 */
function routingCacheValidateFixture(
    string $url,
    bool $parameterized,
    bool $exists
): void {
    ORouteMatcherCache::clear();
    $result = (new OUrl('GET'))->process($url);

    if ($result['res'] !== $exists) {
        throw new LogicException("Unexpected route result for '{$url}'.");
    }

    if ($exists && (
        $result['component'] !== RoutingScenarioFactory::expectedComponent($parameterized) ||
        ($parameterized && ($result['params']['id'] ?? null) !== '42')
    )) {
        throw new LogicException("Unexpected route parameters for '{$url}'.");
    }
}

/**
 * Measure individual route lookups, excluding cache clearing from timing.
 *
 * Both modes use the same OUrl::process() call and the same pair of hrtime()
 * reads. In cold mode the matcher cache is cleared immediately beforehand,
 * outside the timed section. Warm mode primes the matching patterns first.
 * This is a synthetic request-boundary approximation, not PHP-FPM itself.
 *
 * @param string $url URL to resolve.
 * @param bool $cold Whether each lookup starts without compiled matchers.
 * @param int $iterations Lookups per sample.
 * @param int $samples Measured samples.
 * @param int $warmup Untimed batches.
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
 * } Lookup timings.
 */
function routingCacheMeasure(
    string $url,
    bool $cold,
    int $iterations,
    int $samples,
    int $warmup
): array {
    ORouteMatcherCache::clear();

    if (!$cold) {
        // Populate the cache before the first measured lookup.
        (new OUrl('GET'))->process($url);
    }

    for ($batch = 0; $batch < $warmup; $batch++) {
        for ($i = 0; $i < $iterations; $i++) {
            if ($cold) {
                ORouteMatcherCache::clear();
            }
            (new OUrl('GET'))->process($url);
        }
    }

    /** @var list<float> $durations */
    $durations = [];

    for ($sample = 0; $sample < $samples; $sample++) {
        gc_collect_cycles();
        $elapsed_ns = 0;

        for ($i = 0; $i < $iterations; $i++) {
            if ($cold) {
                ORouteMatcherCache::clear();
            }

            $start_ns = hrtime(true);
            (new OUrl('GET'))->process($url);
            $elapsed_ns += hrtime(true) - $start_ns;
        }

        $durations[] = (float) $elapsed_ns / $iterations;
    }

    $sorted = $durations;
    sort($sorted, SORT_NUMERIC);
    $middle = intdiv($samples, 2);
    $median = ($samples % 2 === 1)
        ? $sorted[$middle]
        : ($sorted[$middle - 1] + $sorted[$middle]) / 2.0;
    $p95 = $sorted[(int) ceil($samples * 0.95) - 1];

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

$options = getopt('', ['iterations:', 'samples:', 'warmup:', 'route-counts:', 'json']);
if ($options === false) {
    throw new InvalidArgumentException('Unable to parse routing cache benchmark options.');
}

$iterations = routingCacheReadOption($options, 'iterations', 20, 1, 1000);
$samples = routingCacheReadOption($options, 'samples', 15, 1, 100);
$warmup = routingCacheReadOption($options, 'warmup', 2, 0, 20);
$route_counts = routingCacheReadCounts($options);

$previous_routes = ORoute::$routes;

try {
    /** @var array<string, array<string, mixed>> $results */
    $results = [];

    foreach ($route_counts as $route_count) {
        foreach ([false, true] as $parameterized) {
            $kind = $parameterized ? 'parameterized' : 'static';
            RoutingScenarioFactory::populate($route_count, $parameterized);

            $urls = [];
            foreach (RoutingScenarioFactory::positions($route_count) as $position => $index) {
                $urls[$position] = RoutingScenarioFactory::requestUrl($index);
            }
            $urls['missing'] = '/bench/not-found';

            foreach ($urls as $position => $url) {
                routingCacheValidateFixture($url, $parameterized, $position !== 'missing');

                foreach ([true, false] as $cold) {
                    $mode = $cold ? 'cold' : 'warm';
                    $name = "routing.cache.{$mode}.{$kind}.{$position}.{$route_count}";
                    $results[$name] = routingCacheMeasure(
                        $url,
                        $cold,
                        $iterations,
                        $samples,
                        $warmup
                    );
                }
            }
        }
    }

    $report = [
        'format_version' => 2,
        'scenario_version' => 'routing-cache-b1.2-v1',
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'php_int_size' => PHP_INT_SIZE,
        'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
        'route_counts' => $route_counts,
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
        'cold_cache_reset_outside_timing' => true,
        'warm_cache_primed_before_timing' => true,
        'per_lookup_timer_overhead_included' => true,
        'process_peak_memory_bytes' => memory_get_peak_usage(true),
        'results' => $results
    ];

    if (array_key_exists('json', $options)) {
        echo json_encode(
            $report,
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_SLASHES |
                JSON_PRESERVE_ZERO_FRACTION |
                JSON_THROW_ON_ERROR
        ) . PHP_EOL;
    } else {
        printf(
            "PHP %s | %d lookups/sample | %d samples | %d warmup batches\n",
            PHP_VERSION,
            $iterations,
            $samples,
            $warmup
        );
        echo "Cold mode clears cache outside timing; warm mode reuses it.\n\n";
        foreach ($results as $name => $result) {
            printf(
                "%-48s median: %10.3f us | p95: %10.3f us\n",
                $name,
                $result['median_ns_per_op'] / 1_000,
                $result['p95_ns_per_op'] / 1_000
            );
        }
        printf(
            "\nPeak process memory: %.2f MiB\n",
            $report['process_peak_memory_bytes'] / 1_048_576
        );
    }
} finally {
    ORoute::$routes = $previous_routes;
    ORouteMatcherCache::clear();
}

<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Benchmarks\RoutingScenarioFactory;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\OUrl;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Benchmarks can only run from the CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/BenchmarkRunner.php';
require_once __DIR__ . '/RoutingScenarioFactory.php';

$options = getopt('', [
    'iterations:',
    'registration-iterations:',
    'samples:',
    'warmup:',
    'route-counts:',
    'json'
]);

if ($options === false) {
    throw new InvalidArgumentException('Could not parse benchmark options.');
}

/**
 * Parse a positive or non-negative integer CLI option.
 *
 * @param array<string, mixed> $options Parsed CLI options.
 * @param string $key Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum accepted value.
 *
 * @return int Validated integer value.
 *
 * @throws InvalidArgumentException If the option is not an accepted integer.
 */
function readBenchmarkOption(
    array $options,
    string $key,
    int $default,
    int $minimum
): int {
    if (!array_key_exists($key, $options)) {
        return $default;
    }

    $value = $options[$key];
    $number = is_string($value)
        ? filter_var($value, FILTER_VALIDATE_INT)
        : false;

    if ($number === false || $number < $minimum) {
        throw new InvalidArgumentException(
            "Option --{$key} must be an integer >= {$minimum}."
        );
    }

    return $number;
}

/**
 * Parse comma-separated route table sizes.
 *
 * @param array<string, mixed> $options Parsed CLI options.
 *
 * @return list<int> Unique route counts in the order requested.
 *
 * @throws InvalidArgumentException If a count is invalid or repeated.
 */
function readBenchmarkRouteCounts(array $options): array {
    if (!array_key_exists('route-counts', $options)) {
        return [10, 100, 500];
    }

    $raw = $options['route-counts'];
    if (!is_string($raw)) {
        throw new InvalidArgumentException('Option --route-counts requires a value.');
    }

    $counts = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        $count = ctype_digit($part)
            ? filter_var($part, FILTER_VALIDATE_INT)
            : false;

        if (
            $count === false ||
            $count < 3 ||
            $count > 1000 ||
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
 * Check a fixture lookup before timing it.
 *
 * @param string $url Request URL.
 * @param bool $parameterized Whether a route with id parameter is expected.
 * @param bool $expected_match Whether the URL is expected to resolve.
 *
 * @return void
 *
 * @throws LogicException If the fixture does not resolve as expected.
 */
function assertRoutingScenario(
    string $url,
    bool $parameterized,
    bool $expected_match
): void {
    $result = (new OUrl('GET'))->process($url);

    if ($result['res'] !== $expected_match) {
        throw new LogicException(
            "Unexpected route lookup result for '{$url}'."
        );
    }

    if (!$expected_match) {
        return;
    }

    if (
        $result['component'] !== RoutingScenarioFactory::expectedComponent($parameterized) ||
        ($parameterized && ($result['params']['id'] ?? null) !== '42')
    ) {
        throw new LogicException(
            "Invalid routing fixture for '{$url}'."
        );
    }
}

$iterations = readBenchmarkOption($options, 'iterations', 30, 1);
$registration_iterations = readBenchmarkOption(
    $options,
    'registration-iterations',
    3,
    1
);
$samples = readBenchmarkOption($options, 'samples', 15, 1);
$warmup = readBenchmarkOption($options, 'warmup', 2, 0);
$route_counts = readBenchmarkRouteCounts($options);

/** @var array<string, array<string, mixed>> $results */
$results = [];

$previous_routes = ORoute::$routes;

try {
    foreach ($route_counts as $route_count) {
        foreach ([false, true] as $parameterized) {
            $kind = $parameterized ? 'parameterized' : 'static';

            // One registration operation rebuilds the entire route table.
            $results["routing.{$kind}.register.{$route_count}"] = BenchmarkRunner::run(
                static function () use ($route_count, $parameterized): void {
                    RoutingScenarioFactory::populate(
                        $route_count,
                        $parameterized
                    );
                },
                $registration_iterations,
                $samples,
                $warmup
            );

            // Lookup measurements reuse the same registered route table.
            RoutingScenarioFactory::populate(
                $route_count,
                $parameterized
            );

            foreach (
                RoutingScenarioFactory::positions($route_count)
                as $position => $index
            ) {
                $url = RoutingScenarioFactory::requestUrl($index);

                assertRoutingScenario($url, $parameterized, true);

                $results["routing.{$kind}.{$position}.{$route_count}"] = BenchmarkRunner::run(
                    static function () use ($url): void {
                        (new OUrl('GET'))->process($url);
                    },
                    $iterations,
                    $samples,
                    $warmup
                );
            }

            $missing_url = '/bench/not-found';

            assertRoutingScenario($missing_url, $parameterized, false);

            $results["routing.{$kind}.missing.{$route_count}"] = BenchmarkRunner::run(
                static function () use ($missing_url): void {
                    (new OUrl('GET'))->process($missing_url);
                },
                $iterations,
                $samples,
                $warmup
            );
        }
    }
} finally {
    ORoute::$routes = $previous_routes;
}

$report = [
    'format_version' => 2,
    'scenario_version' => 'routing-a1.2-v1',
    'php_version' => PHP_VERSION,
    'php_sapi' => PHP_SAPI,
    'os' => PHP_OS_FAMILY,
    'php_int_size' => PHP_INT_SIZE,
    'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
    'route_counts' => $route_counts,
    'iterations_per_sample' => $iterations,
    'registration_iterations_per_sample' => $registration_iterations,
    'sample_count' => $samples,
    'warmup_batches' => $warmup,
    'process_peak_memory_bytes' => memory_get_peak_usage(true),
    'results' => $results
];

if (array_key_exists('json', $options)) {
    echo json_encode(
        $report,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    exit(0);
}

printf(
    "PHP %s | %d lookup iterations/sample | %d registration iterations/sample | %d samples | %d warmup batches\n",
    PHP_VERSION,
    $iterations,
    $registration_iterations,
    $samples,
    $warmup
);

printf(
    "Route counts: %s\n\n",
    implode(', ', $route_counts)
);

foreach ($results as $name => $result) {
    printf(
        "%-38s median: %10.3f us | p95: %10.3f us | %12.1f ops/s\n",
        $name,
        $result['median_ns_per_op'] / 1_000,
        $result['p95_ns_per_op'] / 1_000,
        $result['operations_per_second']
    );
}

printf(
    "\nPeak process memory: %.2f MiB (not per scenario)\n",
    $report['process_peak_memory_bytes'] / 1_048_576
);

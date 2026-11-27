<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Routing\OUrl;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Benchmarks can only run from the CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/BenchmarkRunner.php';

$options = getopt('', ['iterations:', 'samples:', 'warmup:', 'json']);

if ($options === false) {
    throw new InvalidArgumentException('Could not parse benchmark options.');
}

/**
 * Parse a non-negative or positive integer CLI option.
 *
 * @param array<string, string|false> $options Parsed CLI options.
 * @param string $key Option name.
 * @param int $default Default value.
 * @param int $minimum Smallest accepted value.
 *
 * @return int Validated integer value.
 *
 * @throws InvalidArgumentException If the option is not a valid integer.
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

$iterations = readBenchmarkOption($options, 'iterations', 200, 1);
$samples = readBenchmarkOption($options, 'samples', 15, 1);
$warmup = readBenchmarkOption($options, 'warmup', 2, 0);

// Register a stable set of routes before measuring lookup time.
ORoute::$routes = [];

for ($i = 0; $i < 100; $i++) {
    ORoute::get(
        sprintf('/bench/static/%03d', $i),
        'Bench\\StaticComponent'
    );
}

ORoute::get('/bench/user/:id', 'Bench\\UserComponent');

// Verify that the benchmark scenarios resolve correctly before timing them.
$static_result = (new OUrl('GET'))->process('/bench/static/099');
$parameter_result = (new OUrl('GET'))->process('/bench/user/42');

if (
    $static_result['res'] !== true ||
    $static_result['component'] !== 'Bench\\StaticComponent' ||
    $parameter_result['res'] !== true ||
    $parameter_result['component'] !== 'Bench\\UserComponent' ||
    ($parameter_result['params']['id'] ?? null) !== '42'
) {
    throw new LogicException('Routing benchmark setup did not produce the expected results.');
}

/** @var array<string, Closure():void> $scenarios */
$scenarios = [
    'routing.static_last' => static function (): void {
        (new OUrl('GET'))->process('/bench/static/099');
    },
    'routing.parameterized_last' => static function (): void {
        (new OUrl('GET'))->process('/bench/user/42');
    }
];

$results = [];

foreach ($scenarios as $name => $scenario) {
    $results[$name] = BenchmarkRunner::run(
        $scenario,
        $iterations,
        $samples,
        $warmup
    );
}

$report = [
    'format_version' => 1,
    'php_version' => PHP_VERSION,
    'php_sapi' => PHP_SAPI,
    'os' => PHP_OS_FAMILY,
    'php_int_size' => PHP_INT_SIZE,
    'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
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
    "PHP %s | %d iterations/sample | %d samples | %d warmup batches\n\n",
    PHP_VERSION,
    $iterations,
    $samples,
    $warmup
);

foreach ($results as $name => $result) {
    printf(
        "%-30s median: %10.3f us | p95: %10.3f us | %12.1f ops/s\n",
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
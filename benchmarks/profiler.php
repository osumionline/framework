<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Core\OMiddleware;
use Osumi\OsumiFramework\Debug\OProfiler;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Tests\Fixtures\Component\BasicComponent;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Profiler benchmarks require the PHP CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/BenchmarkRunner.php';

/**
 * Parse and bound an integer CLI benchmark option.
 *
 * @param array<string, mixed> $options Parsed command-line options.
 * @param string $name Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum accepted value.
 * @param int $maximum Maximum accepted value.
 *
 * @return int Validated value.
 *
 * @throws InvalidArgumentException If the supplied value is invalid.
 */
function profilerBenchmarkOption(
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
    $number = is_string($raw) && preg_match('/^\d+$/D', $raw) === 1
        ? filter_var($raw, FILTER_VALIDATE_INT)
        : false;

    if ($number === false || $number < $minimum || $number > $maximum) {
        throw new InvalidArgumentException(
            "Option --{$name} must be an integer from {$minimum} to {$maximum}."
        );
    }

    return $number;
}

/**
 * Create a disposable Composer metadata fixture needed by OComponent.
 *
 * @param OConfig $config Test application configuration.
 *
 * @return void
 *
 * @throws RuntimeException If the metadata cannot be created.
 * @throws JsonException If the metadata cannot be JSON encoded.
 */
function profilerPrepareComposerFixture(OConfig $config): void {
    $framework_directory = $config->getDir('ofw_base');
    if (
        !is_dir($framework_directory) &&
        !mkdir($framework_directory, 0755, true) &&
        !is_dir($framework_directory)
    ) {
        throw new RuntimeException('Cannot create profiler benchmark framework directory.');
    }

    $metadata = json_encode(['version' => '9.9.0'], JSON_THROW_ON_ERROR);
    if (file_put_contents($framework_directory . 'composer.json', $metadata, LOCK_EX) === false) {
        throw new RuntimeException('Cannot create profiler benchmark Composer metadata.');
    }
}

/**
 * Run one warm HTTP request in an isolated OCore instance.
 *
 * This intentionally includes core construction, test-only profiler injection,
 * output buffering, and the request pipeline. It excludes OCore::load(), PHP
 * process startup, and HTTP server/network costs. All modes use the same path.
 *
 * @param OConfig $config Configuration for the requested profiler mode.
 * @param ReflectionProperty $profiler_property Cached test-only private property.
 * @param bool $enabled Whether to collect spans.
 *
 * @return string Captured response body.
 *
 * @throws RuntimeException If output buffering fails.
 */
function profilerExecuteRequest(
    OConfig $config,
    ReflectionProperty $profiler_property,
    bool $enabled
): string {
    $core = new OCore();
    $core->config = $config;
    $profiler_property->setValue($core, new OProfiler($enabled));
    $GLOBALS['core'] = $core;

    $buffer_level = ob_get_level();
    if (!ob_start()) {
        throw new RuntimeException('Cannot start profiler benchmark output buffer.');
    }

    try {
        $core->run();
        $output = ob_get_contents();
        if (!is_string($output)) {
            throw new RuntimeException('Cannot read profiler benchmark response.');
        }
        return $output;
    } finally {
        while (ob_get_level() > $buffer_level) {
            ob_end_clean();
        }
    }
}

/**
 * Calculate the percentage difference between two comparable medians.
 *
 * @param float $reference Reference median in nanoseconds.
 * @param float $candidate Comparison median in nanoseconds.
 *
 * @return float Percentage difference, positive for slower execution.
 */
function profilerDeltaPercent(float $reference, float $candidate): float {
    return (($candidate / $reference) - 1.0) * 100.0;
}

$options = getopt('', ['iterations:', 'samples:', 'warmup:', 'json']);
if ($options === false) {
    throw new InvalidArgumentException('Cannot parse profiler benchmark options.');
}

$iterations = profilerBenchmarkOption($options, 'iterations', 50, 1, 1000);
$samples = profilerBenchmarkOption($options, 'samples', 15, 1, 100);
$warmup = profilerBenchmarkOption($options, 'warmup', 2, 0, 20);

if (!class_exists(BasicComponent::class) || !class_exists(TemporaryProject::class)) {
    throw new RuntimeException('Profiler benchmarks require Composer autoload-dev.');
}

$had_core = array_key_exists('core', $GLOBALS);
$previous_core = $GLOBALS['core'] ?? null;
$previous_server = $_SERVER;
$previous_get = $_GET;
$previous_post = $_POST;
$previous_files = $_FILES;
$previous_routes = ORoute::$routes;
$previous_status = http_response_code();
$project = new TemporaryProject();

try {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/bench/profiler';
    $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
    $_GET = [];
    $_POST = [];
    $_FILES = [];

    ORoute::$routes = [];
    OMiddleware::setGlobal([]);
    OMiddleware::reset();
    ORoute::get('/bench/profiler', BasicComponent::class);

    $profiler_property = new ReflectionProperty(OCore::class, 'profiler');

    /** @var array<string, array{enabled: bool, output: string}> $modes */
    $modes = [
        'request.disabled' => ['enabled' => false, 'output' => 'none'],
        'request.enabled' => ['enabled' => true, 'output' => 'none'],
        'request.file' => ['enabled' => true, 'output' => 'file']
    ];

    /** @var array<string, OConfig> $configs */
    $configs = [];
    foreach ($modes as $name => $mode) {
        $config = new OConfig($project->getBasePath());
        $config->setLog('name', 'profiler-benchmark');
        $config->setProfilerEnabled($mode['enabled']);
        $config->setProfilerOutput($mode['output']);
        $configs[$name] = $config;
    }
    profilerPrepareComposerFixture($configs['request.disabled']);

    /** @var array<string, array<string, mixed>> $results */
    $results = [];
    $sink = '';

    foreach ($modes as $name => $mode) {
        $config = $configs[$name];
        $enabled = $mode['enabled'];

        // Verify the response before collecting any timings.
        $verified_body = profilerExecuteRequest($config, $profiler_property, $enabled);
        if (!str_contains($verified_body, 'Default')) {
            throw new LogicException("Profiler fixture returned unexpected body in '{$name}'.");
        }

        $operation = static function () use (
            $config,
            $profiler_property,
            $enabled,
            &$sink
        ): void {
            $sink = profilerExecuteRequest($config, $profiler_property, $enabled);
        };

        $results[$name] = BenchmarkRunner::run(
            $operation,
            $iterations,
            $samples,
            $warmup
        );
    }

    $file_path = $configs['request.file']->getDir('ofw_logs') . 'profiler.jsonl';
    $file_bytes = filesize($file_path);
    if ($file_bytes === false || $file_bytes <= 0) {
        throw new RuntimeException('Profiler file-mode benchmark did not generate its JSONL report.');
    }

    $disabled_median = $results['request.disabled']['median_ns_per_op'];
    $enabled_median = $results['request.enabled']['median_ns_per_op'];
    $file_median = $results['request.file']['median_ns_per_op'];

    $report = [
        'format_version' => 2,
        'scenario_version' => 'profiler-a2-v1',
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
        'includes_core_construction' => true,
        'includes_bootstrap' => false,
        'includes_php_process_startup' => false,
        'file_bytes_after' => $file_bytes,
        'comparison' => [
            'enabled_vs_disabled_percent' => profilerDeltaPercent($disabled_median, $enabled_median),
            'file_vs_enabled_percent' => profilerDeltaPercent($enabled_median, $file_median)
        ],
        'results' => $results
    ];

    if (array_key_exists('json', $options)) {
        echo json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
    } else {
        printf(
            "PHP %s | %d requests/sample | %d samples | %d warmup batches\n\n",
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

        printf(
            "\nEnabled vs disabled: %+.2f%%\nFile vs enabled:    %+.2f%%\n",
            $report['comparison']['enabled_vs_disabled_percent'],
            $report['comparison']['file_vs_enabled_percent']
        );
        echo "\nWarm CLI pipeline; excludes OCore::load(), PHP startup and HTTP transport.\n";
    }
} finally {
    ORoute::$routes = $previous_routes;
    OMiddleware::setGlobal([]);
    OMiddleware::reset();
    $_SERVER = $previous_server;
    $_GET = $previous_get;
    $_POST = $previous_post;
    $_FILES = $previous_files;
    if ($had_core) {
        $GLOBALS['core'] = $previous_core;
    } else {
        unset($GLOBALS['core']);
    }
    if (is_int($previous_status)) {
        http_response_code($previous_status);
    }
    $project->remove();
}

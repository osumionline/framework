<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkDTO;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Fixtures\Component\BasicComponent;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Web\ORequest;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Benchmarks can only run from the CLI.');
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/BenchmarkRunner.php';
require_once __DIR__ . '/Fixtures/BenchmarkDTO.php';

/**
 * Parse a benchmark CLI integer option.
 *
 * @param array<string, string|false> $options Parsed command-line options.
 * @param string $key Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum accepted value.
 *
 * @return int Validated option value.
 *
 * @throws InvalidArgumentException If the supplied value is invalid.
 */
function readDomainBenchmarkOption(
    array $options,
    string $key,
    int $default,
    int $minimum
): int {
    if (!array_key_exists($key, $options)) {
        return $default;
    }

    $raw = $options[$key];
    $parsed = is_string($raw)
        ? filter_var($raw, FILTER_VALIDATE_INT)
        : false;

    if ($parsed === false || $parsed < $minimum) {
        throw new InvalidArgumentException(
            "Option --{$key} must be an integer >= {$minimum}."
        );
    }

    return $parsed;
}

$options = getopt('', ['iterations:', 'samples:', 'warmup:', 'json']);

if ($options === false) {
    throw new InvalidArgumentException('Could not parse benchmark options.');
}

$iterations = readDomainBenchmarkOption($options, 'iterations', 200, 1);
$samples = readDomainBenchmarkOption($options, 'samples', 15, 1);
$warmup = readDomainBenchmarkOption($options, 'warmup', 2, 0);

// Test fixtures rely on Composer's autoload-dev mappings.
if (
    !class_exists(ExampleModel::class) ||
    !class_exists(BasicComponent::class) ||
    !class_exists(TemporaryProject::class)
) {
    throw new RuntimeException(
        'Domain benchmarks require Composer development dependencies and autoload-dev.'
    );
}

$previous_core_exists = array_key_exists('core', $GLOBALS);
$previous_core = $GLOBALS['core'] ?? null;
$project = new TemporaryProject();

try {
    // Components require a global configuration for their logger.
    // Keep every generated file inside a disposable temporary project.
    $config = new OConfig($project->getBasePath());
    $config->setLog('name', 'domain-benchmark');
    $GLOBALS['core'] = (object) ['config' => $config];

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

    /** @var array<string, string> $model_data */
    $model_data = [
        'id' => '42',
        'name' => 'Benchmark',
        'active' => 'true',
        'price' => '12.5',
        'category_id' => '5'
    ];

    $item = (object) ['title' => 'Book'];
    $component_values = [
        'name' => 'Benchmark',
        'text' => 'hello world',
        'json_text' => 'A "quote"',
        'enabled' => true,
        'item' => $item
    ];

    // Fail before measurement if any scenario produces invalid output.
    $dto = new BenchmarkDTO($request);
    if (
        !$dto->isValid() ||
        $dto->id !== 42 ||
        $dto->request_id !== 'benchmark-001'
    ) {
        throw new LogicException('Invalid DTO benchmark fixture.');
    }

    $model = ExampleModel::from($model_data);
    if ($model->id !== 42 || $model->active !== true) {
        throw new LogicException('Invalid ORM benchmark fixture.');
    }

    $component = new BasicComponent($component_values);
    $rendered = $component->render();
    if (
        !is_string($rendered) ||
        !str_contains($rendered, 'Benchmark') ||
        !str_contains($rendered, 'Book')
    ) {
        throw new LogicException('Invalid component benchmark fixture.');
    }

    // Reference assignments keep operations observable without adding
    // verification work to each measured invocation.
    $sink = null;

    /** @var array<string, Closure():void> $scenarios */
    $scenarios = [
        'dto.construct' => static function () use ($request, &$sink): void {
            $sink = new BenchmarkDTO($request);
        },
        'orm.create_warm' => static function () use ($model_data, &$sink): void {
            $sink = ExampleModel::create($model_data);
        },
        'orm.from_warm' => static function () use ($model_data, &$sink): void {
            $sink = ExampleModel::from($model_data);
        },
        'component.construct' => static function () use ($component_values, &$sink): void {
            $sink = new BasicComponent($component_values);
        },
        'component.render' => static function () use ($component, &$sink): void {
            $sink = $component->render();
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
        'format_version' => 2,
        'scenario_version' => 'domain-a1.3-v1',
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
        'iterations_per_sample' => $iterations,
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
    } else {
        printf(
            "PHP %s | %d iterations/sample | %d samples | %d warmup batches\n\n",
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
            "\nPeak process memory: %.2f MiB (not per scenario)\n",
            $report['process_peak_memory_bytes'] / 1_048_576
        );
    }
} finally {
    if ($previous_core_exists) {
        $GLOBALS['core'] = $previous_core;
    } else {
        unset($GLOBALS['core']);
    }

    $project->remove();
}

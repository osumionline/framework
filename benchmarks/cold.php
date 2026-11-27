<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkDTO;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Web\ORequest;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Cold benchmarks require the PHP CLI.');
}

$root = dirname(__DIR__);
$options = getopt('', ['worker:', 'fixture:', 'samples:', 'warmup:', 'json']);
if ($options === false) {
    throw new InvalidArgumentException('Invalid command-line options.');
}

/**
 * Read an integer command-line option, rejecting out-of-range values.
 *
 * @param array<string, string|false> $options CLI options.
 * @param string $name Option name.
 * @param int $default Default value.
 * @param int $min Minimum allowed value.
 * @param int $max Maximum allowed value.
 *
 * @return int Validated value.
 *
 * @throws InvalidArgumentException If the option is invalid.
 */
function coldOption(array $options, string $name, int $default, int $min, int $max): int {
    $raw = $options[$name] ?? null;
    if ($raw === null) {
        return $default;
    }

    $value = is_string($raw) && preg_match('/^\d+$/D', $raw) === 1
        ? filter_var($raw, FILTER_VALIDATE_INT)
        : false;

    if ($value === false || $value < $min || $value > $max) {
        throw new InvalidArgumentException("Option --{$name} must be an integer from {$min} to {$max}.");
    }

    return $value;
}

/**
 * Create a directory, including missing parents.
 *
 * @param string $path Directory to create.
 *
 * @return void
 *
 * @throws RuntimeException If the directory cannot be created.
 */
function coldMkdir(string $path): void {
    if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
        throw new RuntimeException("Cannot create benchmark directory '{$path}'.");
    }
}

/**
 * Write a fixture file or fail before any measurement begins.
 *
 * @param string $path Destination file.
 * @param string $content File contents.
 *
 * @return void
 *
 * @throws RuntimeException If writing fails.
 */
function coldWrite(string $path, string $content): void {
    coldMkdir(dirname($path));
    if (file_put_contents($path, $content, LOCK_EX) === false) {
        throw new RuntimeException("Cannot write benchmark fixture '{$path}'.");
    }
}

/**
 * Prepare a disposable OFW installation with an exact number of routes.
 *
 * The copied OCore.php makes its existing getBaseDir() resolve this fixture
 * rather than the repository checkout. Other classes use the real autoloader.
 *
 * @param TemporaryProject $project Temporary project directory.
 * @param int $routeCount Number of route registrations to generate.
 * @param string $root Framework repository root.
 *
 * @return void
 *
 * @throws RuntimeException If required framework files are unavailable.
 */
function coldPrepareProject(TemporaryProject $project, int $routeCount, string $root): void {
    $files = [
        'src/Core/OCore.php' => 'vendor/osumionline/framework/src/Core/OCore.php',
        'src/Assets/locale/es.po' => 'vendor/osumionline/framework/src/Assets/locale/es.po',
        'src/Tools/functions.php' => 'vendor/osumionline/framework/src/Tools/functions.php'
    ];

    foreach ($files as $source => $destination) {
        $contents = file_get_contents($root . '/' . $source);
        if ($contents === false) {
            throw new RuntimeException("Cannot read framework file '{$source}'.");
        }
        coldWrite($project->getPath($destination), $contents);
    }

    $project->writeConfig(['lang' => 'es', 'log' => ['name' => 'cold-benchmark']]);
    coldMkdir($project->getPath('src/Routes'));

    if ($routeCount === 0) {
        return;
    }

    $lines = ["<?php", '', 'declare(strict_types=1);', ''];
    for ($index = 0; $index < $routeCount; $index++) {
        $url = sprintf('/bench/route/%04d', $index);
        $lines[] = "\\Osumi\\OsumiFramework\\Routing\\ORoute::get('{$url}', 'Bench\\\\RouteComponent');";
    }
    coldWrite($project->getPath('src/Routes/BenchmarkRoutes.php'), implode("\n", $lines) . "\n");
}

/**
 * Summarize recorded timings using the same nearest-rank p95 as BenchmarkRunner.
 *
 * @param list<int> $values Nonempty timing samples in nanoseconds.
 *
 * @return array{samples_ns: list<int>, median_ns: float, p95_ns: int} Statistics.
 *
 * @throws InvalidArgumentException If no values were provided.
 */
function coldStats(array $values): array {
    if ($values === []) {
        throw new InvalidArgumentException('Timing sample list is empty.');
    }

    $sorted = $values;
    sort($sorted, SORT_NUMERIC);
    $count = count($sorted);
    $mid = intdiv($count, 2);
    $median = ($count % 2 === 1)
        ? (float) $sorted[$mid]
        : ($sorted[$mid - 1] + $sorted[$mid]) / 2;

    return [
        'samples_ns' => $values,
        'median_ns' => $median,
        'p95_ns' => $sorted[(int) ceil($count * 0.95) - 1]
    ];
}

/**
 * Spawn an isolated PHP process and collect both wall and internal duration.
 *
 * @param string $scenario Child scenario name.
 * @param string|null $fixture Disposable installation path for bootstrap scenarios.
 *
 * @return array{wall_ns: int, internal_ns: int|null, peak_bytes: int} Process measurements.
 *
 * @throws RuntimeException If the process fails or returns invalid data.
 */
function coldSpawn(string $scenario, ?string $fixture = null): array {
    $command = [PHP_BINARY, __FILE__, '--worker=' . $scenario];
    if ($fixture !== null) {
        $command[] = '--fixture=' . $fixture;
    }

    $start = hrtime(true);
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start PHP worker process.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $wall = hrtime(true) - $start;

    if ($exitCode !== 0 || !is_string($stdout) || !is_string($stderr) || $stderr !== '') {
        throw new RuntimeException(
            "Worker '{$scenario}' failed (exit {$exitCode}): " . (string) $stderr
        );
    }

    try {
        $data = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException("Worker '{$scenario}' returned invalid JSON.", 0, $exception);
    }

    if (
        !is_array($data) ||
        !array_key_exists('internal_ns', $data) ||
        (!is_int($data['internal_ns']) && $data['internal_ns'] !== null) ||
        !isset($data['peak_bytes']) || !is_int($data['peak_bytes'])
    ) {
        throw new RuntimeException("Worker '{$scenario}' returned invalid timing data.");
    }

    return [
        'wall_ns' => $wall,
        'internal_ns' => $data['internal_ns'],
        'peak_bytes' => $data['peak_bytes']
    ];
}

// Each worker is a new PHP process, so its model schema cache starts empty.
if (array_key_exists('worker', $options)) {
    $scenario = $options['worker'];
    if (!is_string($scenario)) {
        throw new InvalidArgumentException('Worker scenario must be a string.');
    }

    $elapsed = null;
    if ($scenario === 'autoload') {
        $start = hrtime(true);
        require_once $root . '/vendor/autoload.php';
        $elapsed = hrtime(true) - $start;
    } elseif ($scenario !== 'noop') {
        require_once $root . '/vendor/autoload.php';

        if ($scenario === 'dto.first') {
            require_once __DIR__ . '/Fixtures/BenchmarkDTO.php';
            $request = new ORequest([
                'method' => 'POST',
                'headers' => ['X-Request-ID' => 'benchmark-001'],
                'params' => [
                    'id' => '42', 'name' => 'Benchmark', 'active' => 'true',
                    'price' => '12.5', 'note' => 'present'
                ]
            ]);
            $start = hrtime(true);
            $dto = new BenchmarkDTO($request);
            $elapsed = hrtime(true) - $start;
            if (!$dto->isValid() || $dto->id !== 42) {
                throw new LogicException('Unexpected DTO result.');
            }
        } elseif ($scenario === 'orm.first') {
            class_exists(ExampleModel::class);
            $start = hrtime(true);
            $model = ExampleModel::from([
                'id' => '42', 'name' => 'Benchmark', 'active' => 'true',
                'price' => '12.5', 'category_id' => '5'
            ]);
            $elapsed = hrtime(true) - $start;
            if ($model->id !== 42) {
                throw new LogicException('Unexpected model result.');
            }
        } elseif (preg_match('/^bootstrap\.(0|100|500)$/D', $scenario, $matches) === 1) {
            $fixture = $options['fixture'] ?? null;
            if (!is_string($fixture) || !is_dir($fixture)) {
                throw new InvalidArgumentException('Bootstrap worker requires a fixture directory.');
            }
            require_once $fixture . '/vendor/osumionline/framework/src/Core/OCore.php';
            $start = hrtime(true);
            $core = new OCore();
            $GLOBALS['core'] = $core;
            $core->load(true);
            $elapsed = hrtime(true) - $start;
            if (count(ORoute::$routes) !== (int) $matches[1]) {
                throw new LogicException('Unexpected route registration count.');
            }
        } else {
            throw new InvalidArgumentException("Unknown cold benchmark scenario '{$scenario}'.");
        }
    }

    echo json_encode([
        'internal_ns' => $elapsed,
        'peak_bytes' => memory_get_peak_usage(true)
    ], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

if (!function_exists('proc_open')) {
    throw new RuntimeException('The proc_open PHP function is required.');
}
require_once $root . '/vendor/autoload.php';

$samples = coldOption($options, 'samples', 15, 1, 100);
$warmup = coldOption($options, 'warmup', 2, 0, 20);
$projects = [];
$fixtures = [];

try {
    foreach ([0, 100, 500] as $count) {
        $project = new TemporaryProject();
        $projects[] = $project;
        coldPrepareProject($project, $count, $root);
        $fixtures['bootstrap.' . $count] = $project->getPath();
    }

    $scenarios = ['noop', 'autoload', 'dto.first', 'orm.first', ...array_keys($fixtures)];
    $results = [];

    foreach ($scenarios as $scenario) {
        $wall = [];
        $internal = [];
        $peakBytes = 0;
        $fixture = $fixtures[$scenario] ?? null;

        for ($index = 0; $index < $warmup + $samples; $index++) {
            $measurement = coldSpawn($scenario, $fixture);
            if ($index < $warmup) {
                continue;
            }
            $wall[] = $measurement['wall_ns'];
            if ($measurement['internal_ns'] !== null) {
                $internal[] = $measurement['internal_ns'];
            }
            $peakBytes = max($peakBytes, $measurement['peak_bytes']);
        }

        $results[$scenario] = [
            'wall' => coldStats($wall),
            'internal' => $internal === [] ? null : coldStats($internal),
            'max_peak_bytes' => $peakBytes
        ];
    }

    $report = [
        'format_version' => 2,
        'scenario_version' => 'cold-a1.3b-v1',
        'php_version' => PHP_VERSION,
        'php_binary' => PHP_BINARY,
        'opcache_cli_enabled' => ini_get('opcache.enable_cli') === '1',
        'sample_count' => $samples,
        'warmup_processes' => $warmup,
        'results' => $results
    ];

    if (array_key_exists('json', $options)) {
        echo json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    } else {
        printf("PHP %s | %d processes/scenario | %d warmup processes\n\n", PHP_VERSION, $samples, $warmup);
        printf("%-17s %12s %12s %12s\n", 'Scenario', 'Internal µs', 'Wall ms', 'Peak MiB');
        foreach ($results as $name => $result) {
            printf(
                "%-17s %12s %12.3f %12.2f\n",
                $name,
                $result['internal'] === null
                    ? 'n/a'
                    : sprintf('%.3f', $result['internal']['median_ns'] / 1000),
                $result['wall']['median_ns'] / 1_000_000,
                $result['max_peak_bytes'] / 1_048_576
            );
        }
        echo "\nInternal time excludes PHP process startup; wall time includes it.\n";
    }
} finally {
    foreach ($projects as $project) {
        $project->remove();
    }
}

<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkTimestampRecord;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException(
        'Benchmarks can only run from the CLI.'
    );
}

/**
 * Read and validate an integer benchmark option.
 *
 * @param array<string, mixed> $options Parsed CLI options.
 * @param string $key Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum accepted value.
 *
 * @return int Validated option value.
 */
function readTimestampBenchmarkOption(
    array $options,
    string $key,
    int $default,
    int $minimum
): int {
    if (!array_key_exists($key, $options)) {
        return $default;
    }

    $value = is_string($options[$key])
        ? filter_var($options[$key], FILTER_VALIDATE_INT)
        : false;

    if ($value === false || $value < $minimum) {
        throw new InvalidArgumentException(
            "Option --{$key} must be an integer >= {$minimum}."
        );
    }

    return $value;
}

/**
 * Reset the SQL spy to prevent accumulated benchmark allocations.
 *
 * @param SqlContractPDO $pdo SQL-spy connection.
 *
 * @return void
 */
function resetTimestampBenchmarkSpy(SqlContractPDO $pdo): void {
    $pdo->queries = [];
    $pdo->statements = [];
}

/**
 * Verify that a timestamp has the expected precision.
 *
 * @param string|null $value Generated timestamp.
 * @param int $precision Expected fractional precision.
 *
 * @return void
 */
function assertBenchmarkTimestamp(
    ?string $value,
    int $precision
): void {
    $pattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}';

    if ($precision > 0) {
        $pattern .= '\.\d{' . $precision . '}';
    }

    $pattern .= '$/D';

    if (
        $value === null ||
        preg_match($pattern, $value) !== 1
    ) {
        throw new LogicException(
            "Unexpected benchmark timestamp at precision {$precision}."
        );
    }
}

$options = getopt('', [
    'framework-dir:',
    'revision:',
    'precision:',
    'iterations:',
    'samples:',
    'warmup:',
    'json'
]);

if ($options === false) {
    throw new InvalidArgumentException(
        'Could not parse benchmark options.'
    );
}

$iterations = readTimestampBenchmarkOption(
    $options,
    'iterations',
    1000,
    1
);

$samples = readTimestampBenchmarkOption(
    $options,
    'samples',
    31,
    1
);

$warmup = readTimestampBenchmarkOption(
    $options,
    'warmup',
    5,
    0
);

$precision = readTimestampBenchmarkOption(
    $options,
    'precision',
    0,
    0
);

if ($precision > 6) {
    throw new InvalidArgumentException(
        'Timestamp precision must be between 0 and 6.'
    );
}

$framework_option = $options['framework-dir']
    ?? dirname(__DIR__);

if (!is_string($framework_option)) {
    throw new InvalidArgumentException(
        'Invalid framework directory.'
    );
}

$framework_dir = realpath($framework_option);

if (
    $framework_dir === false ||
    !is_file($framework_dir . '/src/ORM/OModel.php') ||
    !is_file($framework_dir . '/src/Core/OConfig.php')
) {
    throw new RuntimeException(
        'Framework source directory could not be resolved.'
    );
}

$revision = $options['revision'] ?? null;

if (
    $revision !== null &&
    (
        !is_string($revision) ||
        preg_match('/^[a-f0-9]{40}$/D', $revision) !== 1
    )
) {
    throw new InvalidArgumentException(
        'Revision must be a complete Git commit SHA.'
    );
}

/*
 * Load framework classes exclusively from the selected snapshot.
 *
 * The benchmark runner, fixtures and SQL spies are shared by all
 * snapshots. No Composer autoloader is loaded.
 */
spl_autoload_register(
    static function (string $class) use ($framework_dir): void {
        $prefix = 'Osumi\\OsumiFramework\\';

        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $relative_class = substr(
            $class,
            strlen($prefix)
        );

        $path = $framework_dir
            . '/src/'
            . str_replace('\\', '/', $relative_class)
            . '.php';

        if (is_file($path)) {
            require_once $path;
        }
    }
);

require_once __DIR__ . '/BenchmarkRunner.php';

require_once __DIR__
    . '/Fixtures/BenchmarkTimestampRecord.php';

require_once dirname(__DIR__)
    . '/tests/Support/TemporaryProject.php';

require_once dirname(__DIR__)
    . '/tests/Support/ORM/SqlContractStatement.php';

require_once dirname(__DIR__)
    . '/tests/Support/ORM/SqlContractPDO.php';

require_once dirname(__DIR__)
    . '/tests/Support/ORM/SqlContractConnectionContainer.php';

$previous_core_exists = array_key_exists(
    'core',
    $GLOBALS
);

$previous_core = $GLOBALS['core'] ?? null;
$previous_timezone = date_default_timezone_get();

$project = new TemporaryProject();

try {
    date_default_timezone_set('UTC');

    $config = new OConfig(
        $project->getBasePath()
    );

    $has_timestamp_precision = method_exists(
        $config,
        'setOrmTimestampPrecision'
    );

    if ($has_timestamp_precision) {
        $config->setOrmTimestampPrecision($precision);
    } elseif ($precision !== 0) {
        throw new InvalidArgumentException(
            'The selected framework only supports second precision.'
        );
    }

    $pdo = new SqlContractPDO();

    $GLOBALS['core'] = (object) [
        'config' => $config,
        'db_container' => new SqlContractConnectionContainer($pdo)
    ];

    $input = [
        'name' => 'Benchmark A',
        'event_at' => '2026-12-23 10:34:12'
    ];

    $timestamp = '2026-12-23 10:34:12';

    if ($precision > 0) {
        $timestamp .= '.'
            . substr('123456', 0, $precision);
    }

    $row = [
        'id' => 7,
        ...$input,
        'received_at' => '2026-12-23 10:34:12',
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
        'deleted_at' => null
    ];

    /*
	 * Verify the benchmark fixture before collecting timings.
	 */
    $probe = BenchmarkTimestampRecord::create($input);

    if (!$probe->save() || $probe->id !== 7) {
        throw new LogicException(
            'Benchmark INSERT failed.'
        );
    }

    assertBenchmarkTimestamp(
        $probe->created_at,
        $precision
    );

    assertBenchmarkTimestamp(
        $probe->updated_at,
        $precision
    );

    assertBenchmarkTimestamp(
        $probe->received_at,
        0
    );

    if (
        !str_starts_with($pdo->lastSql(), 'INSERT INTO') ||
        ($pdo->statements[0]->bound[':created_at'] ?? null)
        !== $probe->created_at ||
        ($pdo->statements[0]->bound[':updated_at'] ?? null)
        !== $probe->updated_at
    ) {
        throw new LogicException(
            'Unexpected benchmark INSERT bindings.'
        );
    }

    if (
        $has_timestamp_precision &&
        $probe->created_at !== $probe->updated_at
    ) {
        throw new LogicException(
            'Automatic timestamps use different source instants.'
        );
    }

    $created_at = $probe->created_at;

    resetTimestampBenchmarkSpy($pdo);

    $probe->name = 'Benchmark B';

    if (
        !$probe->save() ||
        !str_starts_with($pdo->lastSql(), 'UPDATE ') ||
        $probe->created_at !== $created_at
    ) {
        throw new LogicException(
            'Benchmark UPDATE failed.'
        );
    }

    assertBenchmarkTimestamp(
        $probe->updated_at,
        $precision
    );

    resetTimestampBenchmarkSpy($pdo);

    if (!$probe->save() || $pdo->queries !== []) {
        throw new LogicException(
            'An unchanged model unexpectedly executed SQL.'
        );
    }

    if (
        !$probe->delete() ||
        !str_contains($pdo->lastSql(), '`deleted_at` =')
    ) {
        throw new LogicException(
            'Benchmark soft delete failed.'
        );
    }

    assertBenchmarkTimestamp(
        $probe->deleted_at,
        $precision
    );

    resetTimestampBenchmarkSpy($pdo);

    $hydrated = BenchmarkTimestampRecord::from($row);

    if (
        $hydrated->id !== 7 ||
        $hydrated->created_at !== $timestamp ||
        $hydrated->updated_at !== $timestamp
    ) {
        throw new LogicException(
            'Benchmark hydration failed.'
        );
    }

    $sql = $hydrated->toSQL();

    $expected_type = $precision === 0
        ? 'DATETIME'
        : "DATETIME({$precision})";

    foreach (
        ['created_at', 'updated_at', 'deleted_at']
        as $field_name
    ) {
        $pattern = '/`'
            . $field_name
            . '` '
            . preg_quote($expected_type, '/')
            . '(?=[\s,])/';

        if (preg_match($pattern, $sql) !== 1) {
            throw new LogicException(
                "Unexpected SQL type for {$field_name}."
            );
        }
    }

    if ($has_timestamp_precision) {
        $schema = $hydrated->getModel()['fields'];

        foreach (
            ['created_at', 'updated_at', 'deleted_at']
            as $field_name
        ) {
            if (
                $schema[$field_name]['timestamp_precision']
                !== $precision
            ) {
                throw new LogicException(
                    "Unexpected metadata for {$field_name}."
                );
            }
        }
    }

    /*
	 * Prepare independent persisted instances for UPDATE and
	 * unchanged SAVE measurements.
	 */
    $update_record = BenchmarkTimestampRecord::from($row);
    $unchanged_record = BenchmarkTimestampRecord::from($row);

    $sink = null;

    /** @var array<string, Closure():void> $scenarios */
    $scenarios = [
        'orm.create_warm' => static function () use (
            $input,
            &$sink
        ): void {
            $sink = BenchmarkTimestampRecord::create($input);
        },

        'orm.from_warm' => static function () use (
            $row,
            &$sink
        ): void {
            $sink = BenchmarkTimestampRecord::from($row);
        },

        'orm.create_and_insert' => static function () use (
            $input,
            $pdo,
            &$sink
        ): void {
            $record = BenchmarkTimestampRecord::create($input);

            if (!$record->save()) {
                throw new LogicException('Benchmark INSERT failed.');
            }

            resetTimestampBenchmarkSpy($pdo);

            $sink = $record;
        },

        'orm.update' => static function () use (
            $update_record,
            $pdo
        ): void {
            $update_record->name =
                $update_record->name === 'Benchmark A'
                ? 'Benchmark B'
                : 'Benchmark A';

            if (!$update_record->save()) {
                throw new LogicException('Benchmark UPDATE failed.');
            }

            resetTimestampBenchmarkSpy($pdo);
        },

        'orm.unchanged_save' => static function () use (
            $unchanged_record
        ): void {
            if (!$unchanged_record->save()) {
                throw new LogicException('Benchmark SAVE failed.');
            }
        },

        'orm.from_and_soft_delete' => static function () use (
            $row,
            $pdo,
            &$sink
        ): void {
            $record = BenchmarkTimestampRecord::from($row);

            if (!$record->delete()) {
                throw new LogicException('Benchmark DELETE failed.');
            }

            resetTimestampBenchmarkSpy($pdo);

            $sink = $record;
        },

        'orm.get_model' => static function () use (
            $hydrated,
            &$sink
        ): void {
            $sink = $hydrated->getModel();
        },

        'orm.to_sql' => static function () use (
            $hydrated,
            &$sink
        ): void {
            $sink = $hydrated->toSQL();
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
        'scenario_version' => 'orm-s01-v1',
        'framework_revision' => $revision,
        'framework_model_sha256' => hash_file(
            'sha256',
            $framework_dir . '/src/ORM/OModel.php'
        ),
        'benchmark_sha256' => hash_file(
            'sha256',
            __FILE__
        ),
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli_enabled' =>
        ini_get('opcache.enable_cli') === '1',
        'has_timestamp_precision' => $has_timestamp_precision,
        'timestamp_precision' => $precision,
        'uses_native_database' => false,
        'timezone' => date_default_timezone_get(),
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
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
            "PHP %s | Timestamp precision: %d\n",
            PHP_VERSION,
            $precision
        );

        printf(
            "%d iterations/sample | %d samples | %d warmup batches\n\n",
            $iterations,
            $samples,
            $warmup
        );

        foreach ($results as $name => $result) {
            printf(
                "%-28s median: %10.3f us | p95: %10.3f us\n",
                $name,
                $result['median_ns_per_op'] / 1_000,
                $result['p95_ns_per_op'] / 1_000
            );
        }
    }
} finally {
    if ($previous_core_exists) {
        $GLOBALS['core'] = $previous_core;
    } else {
        unset($GLOBALS['core']);
    }

    date_default_timezone_set($previous_timezone);

    $project->remove();
}

<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Benchmarks\BenchmarkRunner;
use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkResultsCacheRecord;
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
 * Read and validate an integer CLI option.
 *
 * @param array<string, mixed> $options Parsed options.
 * @param string $key Option name.
 * @param int $default Default value.
 * @param int $minimum Minimum accepted value.
 * @return int Validated option value.
 */
function readResultsCacheBenchmarkOption(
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
 * Reset the SQL spy without modifying transaction state.
 *
 * @param SqlContractPDO $pdo SQL-spy connection.
 * @return void
 */
function resetResultsCacheBenchmarkSpy(
    SqlContractPDO $pdo
): void {
    $pdo->queries = [];
    $pdo->statements = [];
    $pdo->next_rows = [];
}

/**
 * Build a deterministic database result row.
 *
 * @param int $id Record identifier.
 * @param string $name Record name.
 * @return array<string, int|string> Synthetic database row.
 */
function makeResultsCacheBenchmarkRow(
    int $id,
    string $name = 'Benchmark'
): array {
    return [
        'id' => $id,
        'name' => $name,
        'created_at' => '2026-12-23 10:34:12.123',
        'updated_at' => '2026-12-23 10:34:12.123'
    ];
}

/**
 * Execute an ORM read scenario.
 *
 * @param string $scenario Read scenario.
 * @param bool $fresh Whether to bypass the result cache.
 * @return list<BenchmarkResultsCacheRecord> Hydrated records.
 */
function readResultsCacheBenchmarkRecords(
    string $scenario,
    bool $fresh
): array {
    $options = $fresh
        ? ['cache' => false]
        : [];

    switch ($scenario) {
        case 'orm.find_one':
            $record = $fresh
                ? BenchmarkResultsCacheRecord::findOneFresh(
                    ['id' => 1]
                )
                : BenchmarkResultsCacheRecord::findOne(
                    ['id' => 1]
                );

            return $record === null
                ? []
                : [$record];

        case 'orm.where':
            return BenchmarkResultsCacheRecord::where(
                ['name' => 'Benchmark'],
                $options
            );

        case 'orm.all':
            return BenchmarkResultsCacheRecord::all(
                $options
            );

        default:
            throw new InvalidArgumentException(
                "Unknown benchmark scenario: {$scenario}."
            );
    }
}

/**
 * Verify that the expected records have been hydrated.
 *
 * @param list<BenchmarkResultsCacheRecord> $records Records.
 * @param int $expected_count Expected number of records.
 * @return void
 */
function assertResultsCacheBenchmarkRecords(
    array $records,
    int $expected_count
): void {
    if (count($records) !== $expected_count) {
        throw new LogicException(
            'Unexpected number of hydrated records.'
        );
    }

    foreach ($records as $index => $record) {
        if (
            $record->id !== $index + 1 ||
            $record->name !== 'Benchmark' ||
            $record->created_at !==
            '2026-12-23 10:34:12.123' ||
            $record->updated_at !==
            '2026-12-23 10:34:12.123'
        ) {
            throw new LogicException(
                'Unexpected hydrated benchmark record.'
            );
        }
    }
}

/**
 * Measure one ORM read scenario.
 *
 * @param SqlContractPDO $pdo SQL-spy connection.
 * @param string $scenario Read scenario.
 * @param string $mode Benchmark mode.
 * @param int $iterations Operations per sample.
 * @param int $samples Number of measured samples.
 * @param int $warmup Number of warmup batches.
 * @return array<string, mixed> Benchmark measurements.
 */
function runResultsCacheTimingBenchmark(
    SqlContractPDO $pdo,
    string $scenario,
    string $mode,
    int $iterations,
    int $samples,
    int $warmup
): array {
    $expected_count = $scenario === 'orm.find_one'
        ? 1
        : 8;

    $rows = [];

    for ($id = 1; $id <= $expected_count; $id++) {
        $rows[] = makeResultsCacheBenchmarkRow($id);
    }

    $fresh = $mode === 'fresh';

    BenchmarkResultsCacheRecord::resetResultsForBenchmark();
    resetResultsCacheBenchmarkSpy($pdo);

    try {
        if ($mode === 'transaction') {
            $pdo->beginTransaction();
        }

        /*
         * Validate the scenario before measuring it.
         * This also warms model metadata and, when allowed,
         * populates the result cache.
         */
        $pdo->next_rows = $rows;

        $records = readResultsCacheBenchmarkRecords(
            $scenario,
            $fresh
        );

        assertResultsCacheBenchmarkRecords(
            $records,
            $expected_count
        );

        if (count($pdo->queries) !== 1) {
            throw new LogicException(
                'The initial read must execute one SQL query.'
            );
        }

        unset($records);

        resetResultsCacheBenchmarkSpy($pdo);

        $sql_queries = 0;

        $operation = static function () use (
            $pdo,
            $scenario,
            $mode,
            $fresh,
            $rows,
            $expected_count,
            &$sql_queries
        ): void {
            if ($mode === 'miss') {
                BenchmarkResultsCacheRecord
                    ::resetResultsForBenchmark();
            }

            $pdo->next_rows = $rows;

            $records = readResultsCacheBenchmarkRecords(
                $scenario,
                $fresh
            );

            if (count($records) !== $expected_count) {
                throw new LogicException(
                    'Unexpected benchmark result count.'
                );
            }

            $sql_queries += count($pdo->queries);

            resetResultsCacheBenchmarkSpy($pdo);
        };

        $result = BenchmarkRunner::run(
            $operation,
            $iterations,
            $samples,
            $warmup
        );

        /*
         * Include warmup operations in SQL query accounting.
         */
        $operation_count =
            ($samples + $warmup) * $iterations;

        $expected_queries = $mode === 'hit'
            ? 0
            : $operation_count;

        if ($sql_queries !== $expected_queries) {
            throw new LogicException(
                "Unexpected SQL query count for {$scenario} "
                    . "in {$mode} mode."
            );
        }

        $cache_entries = BenchmarkResultsCacheRecord
            ::cachedEntryCountForBenchmark();

        $expected_entries = in_array(
            $mode,
            ['hit', 'miss'],
            true
        )
            ? 1
            : 0;

        if ($cache_entries !== $expected_entries) {
            throw new LogicException(
                "Unexpected cache entry count for {$scenario} "
                    . "in {$mode} mode."
            );
        }

        return [
            ...$result,
            'rows_per_operation' => $expected_count,
            'operations_including_warmup' => $operation_count,
            'sql_queries' => $sql_queries,
            'expected_sql_queries' => $expected_queries,
            'cache_entries' => $cache_entries
        ];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        BenchmarkResultsCacheRecord::resetResultsForBenchmark();

        resetResultsCacheBenchmarkSpy($pdo);
    }
}

/**
 * Capture the current PHP process memory and cache state.
 *
 * @param int $operations Completed operations.
 * @return array<string, int> Memory and cache measurements.
 */
function captureResultsCacheBenchmarkMemory(
    int $operations
): array {
    gc_collect_cycles();

    return [
        'operations' => $operations,
        'cache_entries' => BenchmarkResultsCacheRecord
            ::cachedEntryCountForBenchmark(),
        'memory_usage_bytes' => memory_get_usage(false),
        'memory_allocated_bytes' => memory_get_usage(true),
        'peak_memory_usage_bytes' =>
        memory_get_peak_usage(false),
        'peak_memory_allocated_bytes' =>
        memory_get_peak_usage(true)
    ];
}

/**
 * Measure memory retention across distinct ORM queries.
 *
 * @param SqlContractPDO $pdo SQL-spy connection.
 * @param int $iterations Number of distinct queries.
 * @param bool $enabled Whether the result cache is enabled.
 * @param int|null $max_entries Cache entry limit, if available.
 * @return array<string, mixed> Memory benchmark measurements.
 */
function runResultsCacheMemoryBenchmark(
    SqlContractPDO $pdo,
    int $iterations,
    bool $enabled,
    ?int $max_entries
): array {
    /*
     * Warm model metadata before measuring memory.
     */
    $pdo->next_rows = [
        makeResultsCacheBenchmarkRow(1)
    ];

    $record = BenchmarkResultsCacheRecord::findOne(
        ['id' => 1]
    );

    if ($record === null || $record->id !== 1) {
        throw new LogicException(
            'Could not warm benchmark model.'
        );
    }

    unset($record);

    BenchmarkResultsCacheRecord::resetResultsForBenchmark();

    resetResultsCacheBenchmarkSpy($pdo);

    $checkpoints = [
        captureResultsCacheBenchmarkMemory(0)
    ];

    $checkpoint_interval = max(
        1,
        (int) ceil($iterations / 5)
    );

    $sql_queries = 0;

    for ($id = 1; $id <= $iterations; $id++) {
        $name = "Record {$id} " . str_repeat('x', 64);

        $pdo->next_rows = [
            makeResultsCacheBenchmarkRow(
                $id,
                $name
            )
        ];

        $record = BenchmarkResultsCacheRecord::findOne(
            ['id' => $id]
        );

        if (
            $record === null ||
            $record->id !== $id ||
            $record->name !== $name
        ) {
            throw new LogicException(
                'Unexpected record in memory benchmark.'
            );
        }

        if (count($pdo->queries) !== 1) {
            throw new LogicException(
                'Each distinct query must execute SQL.'
            );
        }

        $sql_queries++;

        unset($record, $name);

        resetResultsCacheBenchmarkSpy($pdo);

        if (
            $id % $checkpoint_interval === 0 ||
            $id === $iterations
        ) {
            $checkpoint = captureResultsCacheBenchmarkMemory(
                $id
            );

            $expected_entries = !$enabled
                ? 0
                : (
                    $max_entries === null
                    ? $id
                    : min($id, $max_entries)
                );

            if (
                $checkpoint['cache_entries']
                !== $expected_entries
            ) {
                throw new LogicException(
                    "Unexpected cache entry count after "
                        . "{$id} distinct queries."
                );
            }

            $checkpoints[] = $checkpoint;
        }
    }

    $initial = $checkpoints[0];

    $final = $checkpoints[array_key_last($checkpoints)];

    /*
     * Confirm that an explicit invalidation releases
     * the retained result rows.
     */
    BenchmarkResultsCacheRecord::resetResultsForBenchmark();

    $after_invalidation = captureResultsCacheBenchmarkMemory(
        $iterations
    );

    if ($after_invalidation['cache_entries'] !== 0) {
        throw new LogicException(
            'Result cache invalidation did not clear entries.'
        );
    }

    return [
        'iterations' => $iterations,
        'sql_queries' => $sql_queries,
        'cache_enabled' => $enabled,
        'configured_max_entries' => $max_entries,
        'checkpoints' => $checkpoints,
        'initial' => $initial,
        'final' => $final,
        'after_invalidation' => $after_invalidation,
        'retained_memory_delta_bytes' =>
        $final['memory_usage_bytes']
            - $initial['memory_usage_bytes'],
        'allocated_memory_delta_bytes' =>
        $final['memory_allocated_bytes']
            - $initial['memory_allocated_bytes'],
        'memory_released_by_invalidation_bytes' =>
        $final['memory_usage_bytes']
            - $after_invalidation['memory_usage_bytes']
    ];
}

$options = getopt('', [
    'framework-dir:',
    'revision:',
    'mode:',
    'iterations:',
    'samples:',
    'warmup:',
    'memory-iterations:',
    'json'
]);

if ($options === false) {
    throw new InvalidArgumentException(
        'Could not parse benchmark options.'
    );
}

$mode = $options['mode'] ?? 'hit';

$valid_modes = [
    'hit',
    'miss',
    'disabled',
    'fresh',
    'transaction',
    'memory-enabled',
    'memory-disabled'
];

if (
    !is_string($mode) ||
    !in_array($mode, $valid_modes, true)
) {
    throw new InvalidArgumentException(
        'Invalid results cache benchmark mode.'
    );
}

$iterations = readResultsCacheBenchmarkOption(
    $options,
    'iterations',
    1000,
    1
);

$samples = readResultsCacheBenchmarkOption(
    $options,
    'samples',
    31,
    1
);

$warmup = readResultsCacheBenchmarkOption(
    $options,
    'warmup',
    5,
    0
);

$memory_iterations = readResultsCacheBenchmarkOption(
    $options,
    'memory-iterations',
    50000,
    1
);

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
 * Load framework classes exclusively from the selected
 * snapshot. All snapshots share the same benchmark runner,
 * model fixture and PDO spies.
 */
spl_autoload_register(
    static function (string $class) use (
        $framework_dir
    ): void {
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
    . '/Fixtures/BenchmarkResultsCacheRecord.php';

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

    $config->setOrmTimestampPrecision(3);

    $has_results_cache_policy = method_exists(
        $config,
        'setOrmResultsCacheEnabled'
    );

    $legacy_modes = [
        'hit',
        'miss',
        'memory-enabled'
    ];

    if (
        !$has_results_cache_policy &&
        !in_array($mode, $legacy_modes, true)
    ) {
        throw new InvalidArgumentException(
            'The selected framework does not support '
                . "benchmark mode {$mode}."
        );
    }

    $cache_enabled = !in_array(
        $mode,
        ['disabled', 'memory-disabled'],
        true
    );

    $max_entries = null;
    $max_entry_bytes = null;

    if ($has_results_cache_policy) {
        $config->setOrmResultsCacheEnabled(
            $cache_enabled
        );

        $config->setOrmResultsCacheMaxEntries(128);

        $config->setOrmResultsCacheMaxEntryBytes(65536);

        $max_entries = $config
            ->getOrmResultsCacheMaxEntries();

        $max_entry_bytes = $config
            ->getOrmResultsCacheMaxEntryBytes();
    }

    $pdo = new SqlContractPDO();

    $GLOBALS['core'] = (object) [
        'config' => $config,
        'db_container' =>
        new SqlContractConnectionContainer($pdo)
    ];

    $results = [];
    $memory = null;

    if (str_starts_with($mode, 'memory-')) {
        $memory = runResultsCacheMemoryBenchmark(
            $pdo,
            $memory_iterations,
            $cache_enabled,
            $max_entries
        );
    } else {
        $scenarios = [
            'orm.find_one',
            'orm.where',
            'orm.all'
        ];

        foreach ($scenarios as $scenario) {
            $results[$scenario] =
                runResultsCacheTimingBenchmark(
                    $pdo,
                    $scenario,
                    $mode,
                    $iterations,
                    $samples,
                    $warmup
                );
        }
    }

    $report = [
        'scenario_version' => 'orm-s15-v1',
        'revision' => $revision,
        'mode' => $mode,
        'model_sha256' => hash_file(
            'sha256',
            $framework_dir . '/src/ORM/OModel.php'
        ),
        'config_sha256' => hash_file(
            'sha256',
            $framework_dir . '/src/Core/OConfig.php'
        ),
        'benchmark_sha256' => hash_file(
            'sha256',
            __FILE__
        ),
        'runner_sha256' => hash_file(
            'sha256',
            __DIR__ . '/BenchmarkRunner.php'
        ),
        'fixture_sha256' => hash_file(
            'sha256',
            __DIR__
                . '/Fixtures/BenchmarkResultsCacheRecord.php'
        ),
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli_enabled' =>
        ini_get('opcache.enable_cli') === '1',
        'timezone' => date_default_timezone_get(),
        'timestamp_precision' => 3,
        'uses_native_database' => false,
        'has_results_cache_policy' =>
        $has_results_cache_policy,
        'cache_enabled' => $cache_enabled,
        'configured_max_entries' => $max_entries,
        'configured_max_entry_bytes' => $max_entry_bytes,
        'iterations_per_sample' => $iterations,
        'sample_count' => $samples,
        'warmup_batches' => $warmup,
        'results' => $results,
        'memory' => $memory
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
            "PHP %s | Mode: %s\n\n",
            PHP_VERSION,
            $mode
        );

        if ($memory !== null) {
            printf(
                "%12s %12s %15s %15s\n",
                'Operations',
                'Entries',
                'Used (KiB)',
                'Allocated (KiB)'
            );

            foreach (
                $memory['checkpoints'] as $checkpoint
            ) {
                printf(
                    "%12d %12d %15.2f %15.2f\n",
                    $checkpoint['operations'],
                    $checkpoint['cache_entries'],
                    $checkpoint['memory_usage_bytes']
                        / 1024,
                    $checkpoint['memory_allocated_bytes']
                        / 1024
                );
            }

            printf(
                "\nRetained memory delta: %.2f KiB\n",
                $memory['retained_memory_delta_bytes']
                    / 1024
            );

            printf(
                "Released by invalidation: %.2f KiB\n",
                $memory['memory_released_by_invalidation_bytes'] / 1024
            );

            printf(
                "Entries after invalidation: %d\n",
                $memory['after_invalidation']['cache_entries']
            );
        } else {
            printf(
                "%d iterations/sample | %d samples | "
                    . "%d warmup batches\n\n",
                $iterations,
                $samples,
                $warmup
            );

            foreach ($results as $name => $result) {
                printf(
                    "%-20s median: %9.3f us | "
                        . "p95: %9.3f us | SQL: %d\n",
                    $name,
                    $result['median_ns_per_op'] / 1000,
                    $result['p95_ns_per_op'] / 1000,
                    $result['sql_queries']
                );
            }
        }
    }
} finally {
    BenchmarkResultsCacheRecord::resetResultsForBenchmark();

    if ($previous_core_exists) {
        $GLOBALS['core'] = $previous_core;
    } else {
        unset($GLOBALS['core']);
    }

    date_default_timezone_set($previous_timezone);

    $project->remove();
}

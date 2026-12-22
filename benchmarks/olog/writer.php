<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;

/**
 * Parse a positive integer command-line argument.
 */
function positiveInt(string $value): int {
    $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($result === false) {
        throw new RuntimeException("Invalid positive integer: {$value}");
    }

    return $result;
}

try {
    if (PHP_SAPI !== 'cli' || $argc !== 8) {
        throw new RuntimeException('Invalid benchmark writer invocation.');
    }

    [, $class_path, $run_path, $worker_raw, $count_raw, $payload_raw, $limit_raw, $history_raw] = $argv;
    $worker = positiveInt($worker_raw);
    $count = positiveInt($count_raw);
    $payload_size = positiveInt($payload_raw);
    $limit = positiveInt($limit_raw);
    $histories = positiveInt($history_raw);

    // Load the selected native implementation before the shared autoloader.
    require_once $class_path;
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

    $reflection = new ReflectionClass(OLog::class);
    if (realpath((string) $reflection->getFileName()) !== realpath($class_path)) {
        throw new RuntimeException('Unexpected OLog implementation loaded.');
    }

    date_default_timezone_set('UTC');
    $config = new OConfig($run_path . '/');
    $config->setDir('ofw', $run_path . '/');
    $config->setDir('ofw_logs', $run_path . '/logs/');
    $config->setLog('name', 'olog-benchmark');
    $config->setLog('level', 'ALL');
    $config->setLog('max_file_size', $limit);
    $config->setLog('max_num_files', $histories);

    $core = new stdClass();
    $core->config = $config;

    $accepted = 0;
    $rejected = 0;
    $warnings = 0;
    $exceptions = 0;
    $diagnostics = [];
    error_reporting(E_ALL);

    set_error_handler(static function (
        int $severity,
        string $message,
        string $file,
        int $line
    ) use (&$warnings, &$diagnostics): bool {
        if ((error_reporting() & $severity) !== 0) {
            $warnings++;
            if (count($diagnostics) < 10) {
                $diagnostics[] = "{$severity}: {$message} ({$file}:{$line})";
            }
        }

        return true;
    });

    try {
        $log = new OLog('OLogBenchmark');
        $payload = str_repeat(chr(65 + ($worker % 26)), $payload_size);

        if (file_put_contents($run_path . '/ready-' . $worker, 'ready') !== 5) {
            throw new RuntimeException('Could not signal readiness.');
        }

        $deadline = hrtime(true) + 60000000000;
        while (true) {
            clearstatcache(true, $run_path . '/start');

            if (is_file($run_path . '/start')) {
                break;
            }
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Start barrier timed out.');
            }

            usleep(1000);
        }

        $start = hrtime(true);

        for ($sequence = 1; $sequence <= $count; $sequence++) {
            try {
                if ($log->info(sprintf(
                    'BENCH worker=%d seq=%d payload=%s',
                    $worker,
                    $sequence,
                    $payload
                ))) {
                    $accepted++;
                } else {
                    $rejected++;
                }
            } catch (Throwable $exception) {
                $exceptions++;
                if (count($diagnostics) < 10) {
                    $diagnostics[] = "Sequence {$sequence}: " . $exception->getMessage();
                }
            }
        }

        $elapsed = hrtime(true) - $start;
    } finally {
        restore_error_handler();
    }

    echo json_encode([
        'worker' => $worker,
        'pid' => getmypid(),
        'attempted' => $count,
        'accepted' => $accepted,
        'rejected' => $rejected,
        'warnings' => $warnings,
        'exceptions' => $exceptions,
        'diagnostics' => $diagnostics,
        'loop_seconds' => $elapsed / 1000000000
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

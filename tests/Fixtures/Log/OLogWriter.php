<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;

/**
 * Read a bounded integer argument from the process command line.
 *
 * @param string $value Raw argument.
 * @param int $min Minimum accepted value.
 * @param int $max Maximum accepted value.
 *
 * @return int Validated argument.
 */
function readIntegerArgument(string $value, int $min, int $max): int {
    $result = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => $min, 'max_range' => $max]]
    );

    if ($result === false) {
        throw new RuntimeException("Invalid integer argument: {$value}");
    }

    return $result;
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    if ($argc !== 9) {
        throw new RuntimeException('Invalid OLog writer arguments.');
    }

    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

    $project_path = $argv[1];
    $wave_path = $argv[2];
    $worker = readIntegerArgument($argv[3], 0, 100000);
    $count = readIntegerArgument($argv[4], 1, 100000);
    $payload_size = readIntegerArgument($argv[5], 1, 2097152);
    $log_name = $argv[6];
    $max_file_size = readIntegerArgument($argv[7], 1, 1024);
    $max_num_files = readIntegerArgument($argv[8], 1, 1024);

    if (!is_dir($project_path . '/logs') || !is_dir($wave_path)) {
        throw new RuntimeException('Missing OLog test fixture directory.');
    }

    date_default_timezone_set('UTC');

    $config = new OConfig($project_path . '/');
    $config->setDir('ofw', $project_path . '/');
    $config->setDir('ofw_logs', $project_path . '/logs/');
    $config->setLog('name', $log_name);
    $config->setLog('level', 'ALL');
    $config->setLog('max_file_size', $max_file_size);
    $config->setLog('max_num_files', $max_num_files);

    $core = new stdClass();
    $core->config = $config;

    $accepted = 0;
    $rejected = 0;
    $warnings = [];
    $exceptions = [];

    error_reporting(E_ALL);

    set_error_handler(
        static function (
            int $severity,
            string $message,
            string $file,
            int $line
        ) use (&$warnings): bool {
            if ((error_reporting() & $severity) !== 0) {
                $warnings[] = "{$severity}: {$message} ({$file}:{$line})";
            }

            return true;
        }
    );

    try {
        $log = new OLog('OLogProcessTest');
        $ready_path = $wave_path . '/ready-' . $worker;
        $gate_path = $wave_path . '/start';

        if (file_put_contents($ready_path, 'ready') !== 5) {
            throw new RuntimeException('Could not signal writer readiness.');
        }

        $deadline = hrtime(true) + 30000000000;

        do {
            clearstatcache(true, $gate_path);

            if (is_file($gate_path)) {
                break;
            }

            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Writer start gate timed out.');
            }

            usleep(1000);
        } while (true);

        $payload = str_repeat(chr(65 + ($worker % 26)), $payload_size);

        for ($sequence = 1; $sequence <= $count; $sequence++) {
            $message = sprintf(
                'OFW-OLOG worker=%d seq=%d payload=%s',
                $worker,
                $sequence,
                $payload
            );

            try {
                if ($log->info($message)) {
                    $accepted++;
                } else {
                    $rejected++;
                }
            } catch (Throwable $exception) {
                $exceptions[] = sprintf(
                    'Sequence %d: %s: %s',
                    $sequence,
                    get_class($exception),
                    $exception->getMessage()
                );
            }
        }
    } finally {
        restore_error_handler();
    }

    echo json_encode(
        [
            'pid' => getmypid(),
            'worker' => $worker,
            'attempted' => $count,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'warnings' => $warnings,
            'exceptions' => $exceptions
        ],
        JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    ) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        get_class($exception) . ': ' . $exception->getMessage() . PHP_EOL
    );

    exit(1);
}

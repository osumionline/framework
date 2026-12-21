<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Log\OLog;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

error_reporting(E_ALL);

set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

try {
    if ($argc !== 3) {
        throw new RuntimeException('Invalid stat-cache writer arguments.');
    }

    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

    $project_path = $argv[1];
    $payload_size = filter_var(
        $argv[2],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 1048576]]
    );

    if ($payload_size === false || !is_dir($project_path . '/logs')) {
        throw new RuntimeException('Invalid stat-cache writer fixture.');
    }

    $config = new OConfig($project_path . '/');
    $config->setDir('ofw', $project_path . '/');
    $config->setDir('ofw_logs', $project_path . '/logs/');
    $config->setLog('name', 'olog-stat');
    $config->setLog('level', 'ALL');
    $config->setLog('max_file_size', 1);
    $config->setLog('max_num_files', 3);

    $core = new stdClass();
    $core->config = $config;

    $log = new OLog('OLogStatCacheTest');

    // The parent releases this gate only after caching the active file size.
    $gate = fgets(STDIN);

    if ($gate === false || trim($gate) !== 'go') {
        throw new RuntimeException('Invalid stat-cache writer gate.');
    }

    if (!$log->info('STAT child payload=' . str_repeat('C', $payload_size))) {
        throw new RuntimeException('The child OLog write was rejected.');
    }

    $path = $project_path . '/logs/olog-stat.log';
    clearstatcache(true, $path);
    $size = filesize($path);

    if ($size === false) {
        throw new RuntimeException('Could not read the current active log size.');
    }

    echo json_encode(
        ['pid' => getmypid(), 'size_after_write' => $size],
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . PHP_EOL);
    exit(1);
} finally {
    restore_error_handler();
}

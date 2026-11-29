<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Debug;

use JsonException;

/**
 * Persist completed profiler reports in a bounded JSON Lines file.
 *
 * The file lives in the application's configured OFW logs directory.
 * A single file lock coordinates writers from concurrent PHP processes.
 */
final class OProfilerFileWriter {
    private const string FILE_NAME = 'profiler.jsonl';
    private const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    /**
     * Append one complete report to the configured logs directory.
     *
     * Each report occupies one JSON line. Once the file reaches 10 MiB,
     * the writer truncates it under its lock before writing the next report.
     * Failures return false rather than interrupting the HTTP response.
     *
     * @param OProfiler $profiler Profiler containing the report.
     * @param string $directory Absolute directory used for profiler logs.
     *
     * @return bool True when the complete JSON line was persisted.
     */
    public static function append(OProfiler $profiler, string $directory): bool {
        if (!$profiler->isEnabled() || trim($directory) === '') {
            return false;
        }

        $report = $profiler->getReport();
        if (!$report['complete']) {
            return false;
        }

        try {
            $line = json_encode(
                [
                    'record_format_version' => 1,
                    'recorded_at_utc' => gmdate('Y-m-d\\TH:i:s\\Z'),
                    'report' => $report
                ],
                JSON_UNESCAPED_SLASHES |
                JSON_PRESERVE_ZERO_FRACTION |
                JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException) {
            return false;
        }

        $line_length = strlen($line);
        if ($line_length > self::MAX_FILE_BYTES) {
            return false;
        }

        if (
            !is_dir($directory) &&
            !@mkdir($directory, 0700, true) &&
            !is_dir($directory)
        ) {
            return false;
        }

        if (!is_dir($directory)) {
            return false;
        }

        $path = rtrim($directory, '/\\')
            . DIRECTORY_SEPARATOR
            . self::FILE_NAME;

        if (is_link($path) || is_dir($path)) {
            return false;
        }

        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            return false;
        }

        try {
            if (!@flock($handle, LOCK_EX)) {
                return false;
            }

            $stat = @fstat($handle);
            if ($stat === false || !is_int($stat['size'] ?? null)) {
                return false;
            }

            if (
                $stat['size'] + $line_length > self::MAX_FILE_BYTES &&
                !@ftruncate($handle, 0)
            ) {
                return false;
            }

            if (@fseek($handle, 0, SEEK_END) !== 0) {
                return false;
            }

            $written = 0;
            while ($written < $line_length) {
                $bytes = @fwrite($handle, substr($line, $written));
                if ($bytes === false || $bytes === 0) {
                    return false;
                }
                $written += $bytes;
            }

            return @fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}

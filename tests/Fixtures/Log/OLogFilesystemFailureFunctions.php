<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Log;

/**
 * Test-only one-shot filesystem fault injection.
 *
 * Load exclusively in an isolated PHPUnit process. Non-matching operations
 * always delegate to native PHP.
 */
final class OLogFilesystemFailureProbe {
    private static ?string $target = null;
    private static int $failures = 0;

    /** @var list<string> */
    private static array $calls = [];

    /**
     * Arm one failure for an operation and its source filename.
     */
    public static function arm(string $operation, string $filename): void {
        self::$target = $operation . ':' . $filename;
        self::$failures = 0;
        self::$calls = [];
    }

    /**
     * Record an operation and intercept the selected call before any mutation.
     */
    public static function shouldFail(string $operation, string $path): bool {
        $call = $operation . ':' . basename($path);
        self::$calls[] = $call;

        if ($call !== self::$target) {
            return false;
        }

        self::$target = null;
        self::$failures++;

        return true;
    }

    /**
     * Return the number of failures injected.
     */
    public static function getFailures(): int {
        return self::$failures;
    }

    /**
     * Return the ordered operation trace.
     *
     * @return list<string>
     */
    public static function getCalls(): array {
        return self::$calls;
    }
}

/**
 * Intercept a file size query.
 */
function filesize(string $filename): int|false {
    return OLogFilesystemFailureProbe::shouldFail('filesize', $filename)
        ? false
        : \filesize($filename);
}

/**
 * Intercept a read of the active log.
 *
 * @param resource|null $context Optional stream context.
 */
function file_get_contents(
    string $filename,
    bool $use_include_path = false,
    mixed $context = null,
    int $offset = 0,
    ?int $length = null
): string|false {
    return OLogFilesystemFailureProbe::shouldFail('file_get_contents', $filename)
        ? false
        : \file_get_contents($filename, $use_include_path, $context, $offset, $length);
}

/**
 * Intercept a history deletion.
 *
 * @param resource|null $context Optional stream context.
 */
function unlink(string $filename, mixed $context = null): bool {
    return OLogFilesystemFailureProbe::shouldFail('unlink', $filename)
        ? false
        : \unlink($filename, $context);
}

/**
 * Intercept a history or active log rename.
 *
 * @param resource|null $context Optional stream context.
 */
function rename(string $from, string $to, mixed $context = null): bool {
    return OLogFilesystemFailureProbe::shouldFail('rename', $from)
        ? false
        : \rename($from, $to, $context);
}

/**
 * Intercept a write before any bytes are written.
 *
 * @param resource|null $context Optional stream context.
 */
function file_put_contents(
    string $filename,
    mixed $data,
    int $flags = 0,
    mixed $context = null
): int|false {
    return OLogFilesystemFailureProbe::shouldFail('file_put_contents', $filename)
        ? false
        : \file_put_contents($filename, $data, $flags, $context);
}

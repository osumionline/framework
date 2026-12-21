<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Log;

/**
 * Test-only fault injection state for the unqualified OLog flock() call.
 *
 * Load this file exclusively inside an isolated PHPUnit process.
 */
final class OLogLockFailureProbe {
    private static bool $fail_next = false;
    private static int $failed_calls = 0;

    /** @var resource|null */
    private static mixed $captured_stream = null;

    /**
     * Make the next exclusive lock request return false.
     */
    public static function failNextAcquisition(): void {
        self::$fail_next = true;
        self::$failed_calls = 0;
        self::$captured_stream = null;
    }

    /**
     * Intercept one exclusive acquisition and retain its original stream.
     *
     * @param resource $stream Stream passed by OLog.
     * @param int $operation Requested flock operation.
     * @return bool Whether the acquisition must fail.
     */
    public static function shouldFail($stream, int $operation): bool {
        if (!self::$fail_next || $operation !== LOCK_EX) {
            return false;
        }

        self::$fail_next = false;
        self::$failed_calls++;
        self::$captured_stream = $stream;

        return true;
    }

    /**
     * Return the number of injected acquisition failures.
     */
    public static function getFailedCalls(): int {
        return self::$failed_calls;
    }

    /**
     * Verify that OLog closed the original stream even though it failed to lock.
     */
    public static function capturedStreamWasClosed(): bool {
        return self::$captured_stream !== null
            && !is_resource(self::$captured_stream);
    }
}

/**
 * Override only the unqualified flock() call in OLog's namespace.
 *
 * All operations other than the explicitly injected one delegate to PHP.
 *
 * @param resource $stream Stream to lock.
 * @param int $operation Requested flock operation.
 * @param int|null $would_block Optional native non-blocking result.
 * @return bool Whether the lock operation succeeded.
 */
function flock($stream, int $operation, ?int &$would_block = null): bool {
    if (OLogLockFailureProbe::shouldFail($stream, $operation)) {
        return false;
    }

    return \flock($stream, $operation, $would_block);
}

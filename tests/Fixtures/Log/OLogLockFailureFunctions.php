<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Log;

/**
 * Test-only fault injection state for OLog filesystem calls.
 *
 * Load this file exclusively inside an isolated PHPUnit process.
 */
final class OLogLockFailureProbe {
    private static bool $fail_next = false;
    private static int $failed_calls = 0;
    private static bool $throw_next_check = false;
    private static int $acquired_calls = 0;
    private static int $thrown_checks = 0;

    /** @var resource|null */
    private static mixed $captured_stream = null;

    /**
     * Make the next exclusive lock request return false.
     */
    public static function failNextAcquisition(): void {
        self::$fail_next = true;
        self::$throw_next_check = false;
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
     * Throw on the first file existence check following a successful lock.
     */
    public static function throwOnNextLockedCheck(): void {
        self::$fail_next = false;
        self::$throw_next_check = true;
        self::$acquired_calls = 0;
        self::$thrown_checks = 0;
        self::$captured_stream = null;
    }

    /**
     * Capture the native stream only after flock() has succeeded.
     *
     * @param resource $stream Acquired stream.
     * @param int $operation Native lock operation.
     */
    public static function recordAcquisition($stream, int $operation): void {
        if (self::$throw_next_check && $operation === LOCK_EX) {
            self::$acquired_calls++;
            self::$captured_stream = $stream;
        }
    }

    /**
     * Trigger the exception inside the critical section.
     */
    public static function throwIfArmed(): void {
        if (!self::$throw_next_check || self::$acquired_calls === 0) {
            return;
        }

        self::$throw_next_check = false;
        self::$thrown_checks++;

        throw new \RuntimeException('Injected exception inside OLog critical section.');
    }

    /**
     * Return the number of successful acquisitions observed while armed.
     */
    public static function getAcquiredCalls(): int {
        return self::$acquired_calls;
    }

    /**
     * Return the number of injected critical-section exceptions.
     */
    public static function getThrownChecks(): int {
        return self::$thrown_checks;
    }

    /**
     * Return the number of injected acquisition failures.
     */
    public static function getFailedCalls(): int {
        return self::$failed_calls;
    }

    /**
     * Verify that OLog closed the original captured stream.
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

    $locked = \flock($stream, $operation, $would_block);

    if ($locked) {
        OLogLockFailureProbe::recordAcquisition($stream, $operation);
    }

    return $locked;
}

/**
 * Inject an exception only on an armed existence check after acquisition.
 * Otherwise delegate to native PHP.
 *
 * @param string $filename Path to inspect.
 * @return bool Whether the path is a regular file.
 */
function is_file(string $filename): bool {
    OLogLockFailureProbe::throwIfArmed();

    return \is_file($filename);
}

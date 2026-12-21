<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Log;

/**
 * Test-only interception of one native file_put_contents() call.
 *
 * A partial write really writes a prefix to disk and returns the native
 * byte count. Load exclusively inside an isolated PHPUnit process.
 */
final class OLogPartialWriteProbe {
    private static ?string $mode = null;
    private static ?string $target = null;
    private static int $calls = 0;
    private static ?string $requested = null;
    private static ?int $flags = null;
    private static int|false|null $result = null;

    /**
     * Arm a full, short or zero-byte write for the selected file.
     */
    public static function arm(string $target, string $mode): void {
        if (!in_array($mode, ['full', 'short', 'zero'], true)) {
            throw new \InvalidArgumentException('Unsupported write mode.');
        }

        self::$mode = $mode;
        self::$target = $target;
        self::$calls = 0;
        self::$requested = null;
        self::$flags = null;
        self::$result = null;
    }

    /**
     * Process an armed write using native PHP and the original flags.
     *
     * @param resource|null $context Optional stream context.
     */
    public static function write(
        string $filename,
        mixed $data,
        int $flags,
        mixed $context
    ): int|false {
        if ($filename !== self::$target) {
            return \file_put_contents($filename, $data, $flags, $context);
        }

        self::$calls++;

        if (self::$mode === null) {
            return \file_put_contents($filename, $data, $flags, $context);
        }

        if (!is_string($data)) {
            throw new \UnexpectedValueException('Expected formatted log bytes.');
        }

        self::$requested = $data;
        self::$flags = $flags;

        $prefix = match (self::$mode) {
            'zero' => '',
            // Remove the final UTF-8 byte and newline from the entry.
            'short' => substr($data, 0, -2),
            'full' => $data,
            default => throw new \LogicException('Unexpected write mode.')
        };

        self::$mode = null;
        self::$result = \file_put_contents($filename, $prefix, $flags, $context);

        return self::$result;
    }

    /**
     * Return all intercepted calls targeting the active file.
     */
    public static function getCalls(): int {
        return self::$calls;
    }

    /**
     * Return the complete bytes originally requested by OLog.
     */
    public static function getRequested(): ?string {
        return self::$requested;
    }

    /**
     * Return the flags of the intercepted write.
     */
    public static function getFlags(): ?int {
        return self::$flags;
    }

    /**
     * Return the actual native byte count or false on native failure.
     */
    public static function getResult(): int|false|null {
        return self::$result;
    }
}

/**
 * Intercept OLog's unqualified file_put_contents() call.
 *
 * @param resource|null $context Optional stream context.
 */
function file_put_contents(
    string $filename,
    mixed $data,
    int $flags = 0,
    mixed $context = null
): int|false {
    return OLogPartialWriteProbe::write($filename, $data, $flags, $context);
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Internal utility for ORM timestamp precision validation and formatting.
 *
 * @internal
 */
final class OTimestampPrecision {
    public const int MIN_PRECISION = 0;
    public const int MAX_PRECISION = 6;
    public const int DEFAULT_PRECISION = 0;

    /**
     * Validate a timestamp fractional-second precision.
     *
     * @param int $precision Number of fractional-second digits.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the precision is outside
     *                                  the supported range.
     */
    public static function assertValid(int $precision): void {
        if (
            $precision < self::MIN_PRECISION ||
            $precision > self::MAX_PRECISION
        ) {
            throw new InvalidArgumentException(
                'Timestamp precision must be between 0 and 6.'
            );
        }
    }

    /**
     * Format a temporal value using the requested fractional precision.
     *
     * Fractional seconds are truncated rather than rounded.
     * The timezone of the supplied temporal value is preserved.
     *
     * @param DateTimeInterface $instant Temporal value to format.
     * @param int $precision Number of fractional-second digits.
     *
     * @return string Formatted SQL-compatible DATETIME value.
     *
     * @throws InvalidArgumentException If the precision is invalid.
     */
    public static function format(
        DateTimeInterface $instant,
        int $precision
    ): string {
        self::assertValid($precision);

        $value = $instant->format('Y-m-d H:i:s');

        if ($precision === 0) {
            return $value;
        }

        return $value
            . '.'
            . substr(
                $instant->format('u'),
                0,
                $precision
            );
    }
}

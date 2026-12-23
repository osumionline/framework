<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use DateTimeImmutable;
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

        if ($precision === 0) {
            return $instant->format('Y-m-d H:i:s');
        }

        $value = $instant->format('Y-m-d H:i:s.u');

        if ($precision === self::MAX_PRECISION) {
            return $value;
        }

        return substr(
            $value,
            0,
            $precision - self::MAX_PRECISION
        );
    }

    /**
     * Parse a DATETIME value without losing fractional-second information.
     *
     * Missing fractional digits are treated as zeros. Additional digits are
     * accepted only when they are zeros and therefore exactly representable
     * at the requested precision.
     *
     * @param string $value DATETIME value.
     * @param int $precision Effective fractional-second precision.
     *
     * @return DateTimeImmutable|null Parsed value, or null when invalid.
     *
     * @throws InvalidArgumentException If the precision is invalid.
     */
    public static function parseDateTimeValue(
        string $value,
        int $precision
    ): ?DateTimeImmutable {
        self::assertValid($precision);

        if (strlen($value) === 19) {
            return self::parseTemporalValue(
                $value,
                'Y-m-d H:i:s'
            );
        }

        if ($precision === 3 && strlen($value) === 23) {
            return self::parseTemporalValue(
                $value,
                'Y-m-d H:i:s.v'
            );
        }

        if ($precision === 6 && strlen($value) === 26) {
            return self::parseTemporalValue(
                $value,
                'Y-m-d H:i:s.u'
            );
        }

        if (
            preg_match(
                '/\A([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?\z/',
                $value,
                $matches
            ) !== 1
        ) {
            return null;
        }

        $fraction = $matches[2] ?? '';

        if (
            strlen($fraction) > $precision &&
            trim(substr($fraction, $precision), '0') !== ''
        ) {
            return null;
        }

        return self::parseTemporalValue(
            $matches[1] . '.' . str_pad($fraction, 6, '0'),
            'Y-m-d H:i:s.u'
        );
    }

    /**
     * Normalize a valid DATETIME value to its canonical precision.
     *
     * Values already using the canonical representation are returned
     * unchanged after validation, avoiding unnecessary formatting.
     *
     * @param string $value Raw DATETIME value.
     * @param int $precision Effective fractional-second precision.
     *
     * @return string|null Canonical value, or null when invalid.
     *
     * @throws InvalidArgumentException If the precision is invalid.
     */
    public static function normalizeDateTimeValue(
        string $value,
        int $precision
    ): ?string {
        $date = self::parseDateTimeValue(
            $value,
            $precision
        );

        if ($date === null) {
            return null;
        }

        $expected_length = $precision === 0
            ? 19
            : 20 + $precision;

        if (strlen($value) === $expected_length) {
            return $value;
        }

        return self::format(
            $date,
            $precision
        );
    }

    /**
     * Parse a temporal ORM value using an exact format.
     *
     * @param string $value Temporal value.
     * @param string $format Expected PHP date format.
     *
     * @return DateTimeImmutable|null Parsed value, or null when invalid.
     */
    public static function parseTemporalValue(
        string $value,
        string $format
    ): ?DateTimeImmutable {
        if (str_contains($value, "\0")) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!' . $format,
            $value
        );

        if ($date === false) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $errors !== false &&
            (
                $errors['warning_count'] > 0 ||
                $errors['error_count'] > 0
            )
        ) {
            return null;
        }

        if ($date->format($format) !== $value) {
            return null;
        }

        return $date;
    }
}

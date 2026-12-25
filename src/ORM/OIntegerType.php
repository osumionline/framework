<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

/**
 * Integer field type definitions and normalization rules.
 */
final class OIntegerType {
    /**
     * @var array<string, array{int, int}>
     */
    private const array SIGNED_RANGES = [
        OField::TINYINT => [-128, 127],
        OField::SMALLINT => [-32768, 32767],
        OField::MEDIUMINT => [-8388608, 8388607],
        OField::INT => [-2147483647 - 1, 2147483647]
    ];

    /**
     * Unsigned maximum values represented as decimal strings to
     * avoid platform-dependent integer constant overflow.
     *
     * @var array<string, string>
     */
    private const array UNSIGNED_MAXIMUMS = [
        OField::TINYINT => '255',
        OField::SMALLINT => '65535',
        OField::MEDIUMINT => '16777215',
        OField::INT => '4294967295',
        OField::BIGINT => '18446744073709551615'
    ];

    /**
     * Prevent instantiation of this utility class.
     */
    private function __construct() {
    }

    /**
     * Determine whether a field type has an explicitly defined
     * signed integer range.
     *
     * @param string $field_type ORM field type.
     *
     * @return bool Whether the type has an explicit signed range.
     */
    public static function hasExplicitSignedRange(
        string $field_type
    ): bool {
        return isset(
            self::SIGNED_RANGES[$field_type]
        );
    }

    /**
     * Determine whether an ORM field type supports UNSIGNED.
     *
     * Platform-specific integer restrictions are checked separately.
     *
     * @param string $field_type ORM field type.
     *
     * @return bool Whether the type supports UNSIGNED.
     */
    public static function supportsUnsigned(
        string $field_type
    ): bool {
        return isset(
            self::UNSIGNED_MAXIMUMS[$field_type]
        );
    }

    /**
     * Determine whether a field type represents an SQL integer.
     *
     * @param string $field_type ORM field type.
     *
     * @return bool Whether the type is an integer type.
     */
    public static function isInteger(
        string $field_type
    ): bool {
        return $field_type === OField::NUMBER
            || $field_type === OField::BIGINT
            || self::hasExplicitSignedRange($field_type);
    }

    /**
     * Normalize a signed integer without rounding or truncation.
     *
     * @param string $field_name ORM field name.
     * @param string $field_type Signed integer field type.
     * @param mixed $value Raw field value.
     *
     * @return int Normalized integer value.
     *
     * @throws \InvalidArgumentException If the type is unsupported.
     * @throws \UnexpectedValueException If the value is invalid.
     */
    public static function normalizeSignedValue(
        string $field_name,
        string $field_type,
        mixed $value
    ): int {
        $range = self::SIGNED_RANGES[$field_type]
            ?? null;

        if ($range === null) {
            throw new \InvalidArgumentException(
                "Unsupported signed integer type '{$field_type}'."
            );
        }

        return self::normalizeValue(
            $field_name,
            $field_type,
            $value,
            $range[0],
            $range[1],
            false
        );
    }

    /**
     * Normalize an unsigned integer without rounding or truncation.
     *
     * BIGINT UNSIGNED values are represented as exact decimal strings.
     * Other unsigned integer types use native PHP integers.
     *
     * @param string $field_name ORM field name.
     * @param string $field_type Unsigned integer field type.
     * @param mixed $value Raw field value.
     *
     * @return int|string Normalized integer value.
     *
     * @throws \InvalidArgumentException If the type or platform
     *                                   is unsupported.
     * @throws \UnexpectedValueException If the value is invalid.
     */
    public static function normalizeUnsignedValue(
        string $field_name,
        string $field_type,
        mixed $value
    ): int|string {
        $maximum = self::UNSIGNED_MAXIMUMS[$field_type]
            ?? null;

        if ($maximum === null) {
            throw new \InvalidArgumentException(
                "Unsupported unsigned integer type '{$field_type}'."
            );
        }

        if ($field_type === OField::BIGINT) {
            return self::normalizeUnsignedBigintValue(
                $field_name,
                $value,
                $maximum
            );
        }

        if (
            $field_type === OField::INT &&
            PHP_INT_SIZE < 8
        ) {
            throw new \InvalidArgumentException(
                "INT UNSIGNED field '{$field_name}' requires "
                    . 'a 64-bit PHP integer environment.'
            );
        }

        return self::normalizeValue(
            $field_name,
            $field_type,
            $value,
            0,
            (int) $maximum,
            true
        );
    }
    
    /**
     * Normalize a BIGINT UNSIGNED value using exact decimal strings.
     *
     * Range validation is performed using string length and lexical
     * comparison, without integer overflow or floating-point arithmetic.
     *
     * @param string $field_name ORM field name.
     * @param mixed $value Raw field value.
     * @param string $maximum Maximum supported decimal value.
     *
     * @return string Canonical unsigned decimal representation.
     *
     * @throws \UnexpectedValueException If the value is invalid.
     */
    private static function normalizeUnsignedBigintValue(
        string $field_name,
        mixed $value,
        string $maximum
    ): string {
        $normalized = null;

        if (
            is_int($value) &&
            $value >= 0
        ) {
            $normalized = (string) $value;
        } elseif (
            is_string($value) &&
            preg_match(
                '/^\+?[0-9]+$/D',
                $value
            ) === 1
        ) {
            $normalized = ltrim(
                $value,
                '+0'
            );

            if ($normalized === '') {
                $normalized = '0';
            }
        }

        if (
            $normalized === null ||
            strlen($normalized) > strlen($maximum) ||
            (
                strlen($normalized) === strlen($maximum) &&
                strcmp($normalized, $maximum) > 0
            )
        ) {
            throw new \UnexpectedValueException(
                "Value for field '{$field_name}' must be an integer "
                    . "within the unsigned BIGINT range [0, {$maximum}]."
            );
        }

        return $normalized;
    }

    /**
     * Normalize an integer and enforce its supported range.
     *
     * Native PHP integers and supported decimal integer strings are
     * accepted. Floating-point values and booleans are rejected.
     *
     * @param string $field_name ORM field name.
     * @param string $field_type Integer field type.
     * @param mixed $value Raw field value.
     * @param int $minimum Minimum supported value.
     * @param int $maximum Maximum supported value.
     * @param bool $unsigned Whether the range is unsigned.
     *
     * @return int Normalized integer value.
     *
     * @throws \UnexpectedValueException If the value cannot be represented.
     */
    private static function normalizeValue(
        string $field_name,
        string $field_type,
        mixed $value,
        int $minimum,
        int $maximum,
        bool $unsigned
    ): int {
        $normalized = false;

        if (is_int($value)) {
            $normalized = $value;
        } elseif (
            is_string($value) &&
            preg_match(
                '/^[+-]?\d+$/D',
                $value
            ) === 1
        ) {
            $normalized = filter_var(
                $value,
                FILTER_VALIDATE_INT
            );
        }

        if (
            !is_int($normalized) ||
            $normalized < $minimum ||
            $normalized > $maximum
        ) {
            $range_type = $unsigned
                ? 'unsigned'
                : 'signed';

            throw new \UnexpectedValueException(
                "Value for field '{$field_name}' must be an integer "
                    . "within the {$range_type} {$field_type} range "
                    . "[{$minimum}, {$maximum}]."
            );
        }

        return $normalized;
    }
}
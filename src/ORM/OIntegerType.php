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
     * Native PHP integers and supported decimal integer strings are
     * accepted. Floating-point values, booleans and values outside the
     * SQL integer range are rejected.
     *
     * @param string $field_name ORM field name.
     * @param string $field_type Signed integer field type.
     * @param mixed $value Raw field value.
     *
     * @return int Normalized integer value.
     *
     * @throws \InvalidArgumentException If the field type does not
     *                                   have an explicit signed range.
     * @throws \UnexpectedValueException If the value cannot be represented
     *                                   by the selected SQL integer type.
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

        [$minimum, $maximum] = $range;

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
            throw new \UnexpectedValueException(
                "Value for field '{$field_name}' must be an integer "
                    . "within the signed {$field_type} range "
                    . "[{$minimum}, {$maximum}]."
            );
        }

        return $normalized;
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

/**
 * Floating-point field types and normalization rules.
 */
final class OFloatType {
	/**
	 * Maximum finite IEEE 754 binary32 value.
	 */
	private const float FLOAT_MAXIMUM = 3.4028234663852886e38;

	/**
	 * Half of the smallest positive binary32 subnormal.
	 *
	 * Values at or below this magnitude round to zero
	 * under round-to-nearest-even.
	 */
	private const float FLOAT_ZERO_ROUNDING_LIMIT = 7.006492321624085e-46;

	/**
	 * Prevent instantiation of this utility class.
	 */
	private function __construct() {}

	/**
	 * Determine whether a field represents an approximate
	 * floating-point SQL type.
	 *
	 * @param string $field_type ORM field type.
	 *
	 * @return bool Whether the type is FLOAT or DOUBLE.
	 */
	public static function isFloatingPoint(string $field_type): bool {
		return $field_type === OField::FLOAT || $field_type === OField::DOUBLE;
	}

	/**
	 * Normalize a finite floating-point value.
	 *
	 * PHP values retain their native floating-point precision.
	 * Physical FLOAT storage may subsequently round them to
	 * single precision.
	 *
	 * @param string $field_name ORM field name.
	 * @param string $field_type ORM field type.
	 * @param mixed $value Raw field value.
	 * @param bool $unsigned Whether negative values are forbidden.
	 *
	 * @return float Normalized value.
	 *
	 * @throws \InvalidArgumentException If the type is unsupported.
	 * @throws \UnexpectedValueException If the value is invalid.
	 */
	public static function normalizeValue(
		string $field_name,
		string $field_type,
		mixed $value,
		bool $unsigned = false
	): float {
		if (!self::isFloatingPoint($field_type)) {
			throw new \InvalidArgumentException("Unsupported floating-point type '{$field_type}'.");
		}

		if (is_float($value) || is_int($value)) {
			$normalized = (float) $value;
		} elseif (is_string($value) && is_numeric($value)) {
			$normalized = (float) $value;

			/*
			 * Reject nonzero numeric strings that underflowed
			 * to zero during conversion to a PHP float.
			 */
			if ($normalized === 0.0) {
				$mantissa = substr($value, 0, strcspn($value, 'eE'));

				if (preg_match('/[1-9]/', $mantissa) === 1) {
					throw new \UnexpectedValueException(
						"Value for field '{$field_name}' " . "underflows the supported {$field_type} range."
					);
				}
			}
		} else {
			throw new \UnexpectedValueException(
				"Value for field '{$field_name}' " . "cannot be converted to ORM type '{$field_type}'."
			);
		}

		if (!is_finite($normalized)) {
			throw new \UnexpectedValueException(
				"Value for field '{$field_name}' " . "must be a finite {$field_type} value."
			);
		}

		if ($unsigned && $normalized < 0.0) {
			throw new \UnexpectedValueException(
				"Value for field '{$field_name}' " . "must be non-negative for unsigned {$field_type}."
			);
		}

		if ($field_type === OField::FLOAT) {
			$magnitude = abs($normalized);

			if ($magnitude > self::FLOAT_MAXIMUM) {
				throw new \UnexpectedValueException(
					"Value for field '{$field_name}' " . 'exceeds the supported FLOAT range.'
				);
			}

			if ($magnitude > 0.0 && $magnitude <= self::FLOAT_ZERO_ROUNDING_LIMIT) {
				throw new \UnexpectedValueException(
					"Value for field '{$field_name}' " . 'underflows the supported FLOAT range.'
				);
			}
		}

		// Canonicalize negative zero for unsigned fields.
		return $unsigned && $normalized === 0.0 ? 0.0 : $normalized;
	}

	/**
	 * Format a finite PHP float for SQL without relying on
	 * the configured PHP precision or current locale.
	 *
	 * Seventeen significant digits preserve binary64 values
	 * when converted back to floating point.
	 *
	 * @param float $value Floating-point value.
	 *
	 * @return string Floating-point SQL representation.
	 *
	 * @throws \UnexpectedValueException If the value is non-finite.
	 */
	public static function formatSqlValue(float $value): string {
		if (!is_finite($value)) {
			throw new \UnexpectedValueException(
				'Non-finite floating-point values cannot be serialized to SQL.'
			);
		}

		return sprintf('%.17H', $value);
	}
}

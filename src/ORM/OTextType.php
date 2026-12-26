<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Validation rules for textual ORM field types.
 */
final class OTextType {
    public const int CHAR_MAX_LENGTH = 255;

    public const int TINYTEXT_MAX_BYTES = 255;
    public const int MEDIUMTEXT_MAX_BYTES = 16777215;
    public const string LONGTEXT_MAX_BYTES = '4294967295';

    private const int UTF8_VALIDATION_CHUNK_BYTES = 1048576;

    private function __construct() {
    }

    /**
     * Determine whether a canonical textual field has a character limit.
     *
     * @param string $field_type ORM field type.
     *
     * @return bool Whether the field uses a character-based length limit.
     */
    public static function isCharacterType(string $field_type): bool {
        return in_array(
            $field_type,
            [
                OField::CHAR,
                OField::VARCHAR
            ],
            true
        );
    }

    /**
     * Determine whether a canonical textual field has an intrinsic byte limit.
     *
     * Legacy TEXT is deliberately excluded until its migration is completed.
     *
     * @param string $field_type ORM field type.
     *
     * @return bool Whether the field uses an intrinsic byte limit.
     */
    public static function isByteLimitedType(string $field_type): bool {
        return in_array(
            $field_type,
            [
                OField::TINYTEXT,
                OField::MEDIUMTEXT,
                OField::LONGTEXT
            ],
            true
        );
    }

    /**
     * Return the maximum representable byte length for a textual field.
     *
     * LONGTEXT has a SQL limit of 4294967295 bytes. On 32-bit PHP,
     * the maximum representable string length is bounded by PHP_INT_MAX.
     *
     * @param string $field_type ORM field type.
     *
     * @return int Effective maximum byte length.
     * @throws InvalidArgumentException If the type is unsupported.
     */
    public static function getMaximumByteLength(
        string $field_type
    ): int {
        return match ($field_type) {
            OField::TINYTEXT => self::TINYTEXT_MAX_BYTES,
            OField::MEDIUMTEXT => self::MEDIUMTEXT_MAX_BYTES,

            OField::LONGTEXT => PHP_INT_SIZE >= 8
                ? (int) self::LONGTEXT_MAX_BYTES
                : PHP_INT_MAX,

            default => throw new InvalidArgumentException(
                "Unsupported byte-limited text type '{$field_type}'."
            )
        };
    }

    /**
     * Validate the byte length of a textual field independently
     * of the allocation of its string value.
     *
     * @param string $field_name Model field name.
     * @param string $field_type ORM field type.
     * @param int $length Actual byte length.
     *
     * @return void
     * @throws InvalidArgumentException If the type or length is invalid.
     * @throws UnexpectedValueException If the length exceeds the limit.
     */
    public static function assertByteLength(
        string $field_name,
        string $field_type,
        int $length
    ): void {
        if ($length < 0) {
            throw new InvalidArgumentException(
                'Text byte length cannot be negative.'
            );
        }

        $maximum = self::getMaximumByteLength($field_type);

        if ($length > $maximum) {
            throw new UnexpectedValueException(
                "The '{$field_name}' field cannot be longer than " .
                    "{$maximum} bytes."
            );
        }
    }

    /**
     * Normalize a non-null character field value.
     *
     * Length is measured in Unicode code points rather than UTF-8 bytes.
     * The original value is preserved without padding, trimming or Unicode
     * normalization.
     *
     * @param string $field_name Model field name.
     * @param string $field_type ORM field type.
     * @param mixed $value Raw field value.
     * @param int|null $max Maximum number of characters.
     *
     * @return string Validated original value.
     * @throws UnexpectedValueException If the value is not a valid UTF-8
     *                                  string or exceeds the field limit.
     */
    public static function normalizeCharacterValue(
        string $field_name,
        string $field_type,
        mixed $value,
        ?int $max
    ): string {
        if (!is_string($value)) {
            throw new UnexpectedValueException(
                "Value for field '{$field_name}' cannot be converted to ORM type '{$field_type}'."
            );
        }

        $length = preg_match_all('/./us', $value);

        if ($length === false) {
            throw new UnexpectedValueException(
                "The '{$field_name}' field must contain valid UTF-8."
            );
        }

        if ($max !== null && $length > $max) {
            throw new UnexpectedValueException(
                "The '{$field_name}' field cannot be longer than {$max} characters."
            );
        }

        return $value;
    }

    /**
     * Normalize a non-null byte-limited textual field value.
     *
     * The value must be a valid UTF-8 string within the intrinsic
     * byte limit of its SQL type.
     *
     * @param string $field_name Model field name.
     * @param string $field_type ORM field type.
     * @param mixed $value Raw field value.
     *
     * @return string Validated original value.
     * @throws UnexpectedValueException If the value is invalid.
     */
    public static function normalizeByteLimitedValue(
        string $field_name,
        string $field_type,
        mixed $value
    ): string {
        if (!is_string($value)) {
            throw new UnexpectedValueException(
                "Value for field '{$field_name}' cannot be converted to ORM type '{$field_type}'."
            );
        }

        $length = strlen($value);

        self::assertByteLength(
            $field_name,
            $field_type,
            $length
        );

        if (!self::isValidUtf8($value)) {
            throw new UnexpectedValueException(
                "The '{$field_name}' field must contain valid UTF-8."
            );
        }

        return $value;
    }

    /**
     * Validate UTF-8 without collecting individual character matches.
     *
     * Large strings are validated in bounded chunks. Chunk boundaries
     * are adjusted to avoid splitting valid UTF-8 code points.
     *
     * @param string $value String to validate.
     *
     * @return bool Whether the complete value contains valid UTF-8.
     */
    private static function isValidUtf8(string $value): bool {
        $length = strlen($value);

        if ($length <= self::UTF8_VALIDATION_CHUNK_BYTES) {
            return preg_match('//u', $value) === 1;
        }

        $offset = 0;

        while ($offset < $length) {
            $end = $offset + min(
                self::UTF8_VALIDATION_CHUNK_BYTES,
                $length - $offset
            );

            if ($end < $length) {
                $adjusted = 0;

                while (
                    $adjusted < 3 &&
                    (ord($value[$end]) & 0xC0) === 0x80
                ) {
                    --$end;
                    ++$adjusted;
                }
            }

            $chunk = substr(
                $value,
                $offset,
                $end - $offset
            );

            if (preg_match('//u', $chunk) !== 1) {
                return false;
            }

            $offset = $end;
        }

        return true;
    }
}
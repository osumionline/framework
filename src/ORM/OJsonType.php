<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use UnexpectedValueException;

/**
 * Validation rules for JSON ORM field values.
 *
 * JSON documents are represented as their original
 * UTF-8 encoded strings without implicit decoding,
 * encoding or normalization.
 */
final class OJsonType {
    public const int MAX_DEPTH = 512;

    private function __construct() {
    }

    /**
     * Normalize a non-null JSON field value.
     *
     * SQL NULL is handled separately by the ORM.
     * The JSON literal null is represented by the string "null".
     *
     * @param string $field_name Model field name.
     * @param mixed $value Raw field value.
     *
     * @return string Validated original JSON document.
     *
     * @throws UnexpectedValueException If the value is not
     *                                  an encoded JSON string,
     *                                  exceeds its byte limit
     *                                  or contains invalid JSON.
     */
    public static function normalizeValue(
        string $field_name,
        mixed $value
    ): string {
        if (!is_string($value)) {
            throw new UnexpectedValueException(
                "Value for field '{$field_name}' must be an encoded JSON string."
            );
        }

        OTextType::assertByteLength(
            $field_name,
            OField::LONGTEXT,
            strlen($value)
        );

        if (!json_validate($value, self::MAX_DEPTH)) {
            throw new UnexpectedValueException(
                "The '{$field_name}' field must contain valid JSON. " .
                    json_last_error_msg()
            );
        }

        return $value;
    }
}

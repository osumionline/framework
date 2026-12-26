<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use UnexpectedValueException;

/**
 * Validation rules for textual ORM field types.
 */
final class OTextType {
    public const CHAR_MAX_LENGTH = 255;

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
     *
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
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use UnexpectedValueException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelCharacterTypeTest extends TestCase {
    /**
     * Verify canonical character field metadata.
     */
    public function testCharacterSchemaMetadata(): void {
        $model = new CharacterTypeContractModel();
        $fields = $model->getModel()['fields'];

        self::assertSame('CHAR', OField::CHAR);
        self::assertSame(OField::CHAR, $fields['fixed_text']['type']);
        self::assertSame(OField::VARCHAR, $fields['variable_text']['type']);
        self::assertSame(OField::VARCHAR, $fields['inferred_text']['type']);
        self::assertSame(OField::TEXT, $fields['legacy_text']['type']);

        self::assertSame(4, $fields['fixed_text']['max']);
        self::assertSame(4, $fields['variable_text']['max']);
        self::assertSame(4, $fields['inferred_text']['max']);
        self::assertSame(255, $fields['wide_text']['max']);
    }

    /**
     * Verify SQL generation for character field types.
     */
    public function testCharacterSqlDefinitions(): void {
        $sql = (new CharacterTypeContractModel())->toSQL();

        self::assertStringContainsString(
            '`fixed_text` CHAR(4) COLLATE utf8mb4_unicode_ci',
            $sql
        );

        self::assertStringContainsString(
            '`variable_text` VARCHAR(4) COLLATE utf8mb4_unicode_ci',
            $sql
        );

        self::assertStringContainsString(
            '`inferred_text` VARCHAR(4) COLLATE utf8mb4_unicode_ci',
            $sql
        );

        self::assertStringContainsString(
            '`wide_text` CHAR(255) COLLATE utf8mb4_unicode_ci',
            $sql
        );

        self::assertStringContainsString(
            '`legacy_text` VARCHAR(4) COLLATE utf8mb4_unicode_ci',
            $sql
        );
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function validCharacterValues(): array {
        return [
            'null' => [null],
            'empty' => [''],
            'ascii' => ['abcd'],
            'accented' => ['áéíó'],
            'mixed' => ['año'],
            'emoji' => ['🚀🌍🌙☀'],
            'mixed unicode' => ['aé🚀ñ'],
            'combining character' => ["e\u{0301}ab"],
            'newline' => ["a\nb"],
            'leading spaces' => [' ab'],
            'trailing spaces' => ['ab '],
            'only spaces' => ['    ']
        ];
    }

    /**
     * Verify character normalization during creation, hydration,
     * validation and query preparation.
     */
    #[DataProvider('validCharacterValues')]
    public function testCharacterValuesArePreserved(
        ?string $value
    ): void {
        $data = [
            'fixed_text' => $value,
            'variable_text' => $value,
            'inferred_text' => $value
        ];

        $model = CharacterTypeContractModel::create($data);

        $model->validateForTest();

        self::assertSame($value, $model->fixed_text);
        self::assertSame($value, $model->variable_text);
        self::assertSame($value, $model->inferred_text);

        $persisted = CharacterTypeContractModel::from([
            'id' => 7,
            ...$data
        ]);

        self::assertSame($value, $persisted->fixed_text);
        self::assertSame($value, $persisted->variable_text);
        self::assertSame($value, $persisted->inferred_text);

        self::assertSame(
            $data,
            CharacterTypeContractModel::normalizeForTest($data)
        );
    }

    /**
     * Verify the maximum supported CHAR length.
     */
    public function testMaximumCharLength(): void {
        $value = str_repeat('🚀', 255);

        $model = CharacterTypeContractModel::create([
            'wide_text' => $value
        ]);

        $model->validateForTest();

        self::assertSame($value, $model->wide_text);
        self::assertSame(1020, strlen($model->wide_text));
    }

    /**
     * Verify rejection of values above the maximum CHAR length.
     */
    public function testMaximumCharLengthIsEnforced(): void {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('longer than 255 characters');

        CharacterTypeContractModel::create([
            'wide_text' => str_repeat('🚀', 256)
        ]);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidCharacterValues(): array {
        return [
            'ascii overflow' => [
                'abcde',
                'longer than 4 characters'
            ],
            'unicode overflow' => [
                'áéíóú',
                'longer than 4 characters'
            ],
            'emoji overflow' => [
                '🚀🌍🌙☀⭐',
                'longer than 4 characters'
            ],
            'invalid utf8' => [
                "\xC3\x28",
                'valid UTF-8'
            ],
            'integer' => [
                123,
                'cannot be converted'
            ],
            'float' => [
                1.25,
                'cannot be converted'
            ],
            'boolean' => [
                true,
                'cannot be converted'
            ],
            'array' => [
                ['a'],
                'cannot be converted'
            ]
        ];
    }

    /**
     * Verify rejection of invalid input through every normalization path.
     */
    #[DataProvider('invalidCharacterValues')]
    public function testInvalidCharacterValuesAreRejected(
        mixed $value,
        string $message
    ): void {
        foreach (
            [
                'fixed_text',
                'variable_text',
                'inferred_text'
            ] as $field
        ) {
            $data = [$field => $value];

            $operations = [
                'create' => static fn() =>
                CharacterTypeContractModel::create($data),

                'from' => static fn() =>
                CharacterTypeContractModel::from([
                    'id' => 7,
                    ...$data
                ]),

                'conditions' => static fn() =>
                CharacterTypeContractModel::normalizeForTest($data)
            ];

            foreach ($operations as $operation => $callback) {
                try {
                    $callback();

                    self::fail(
                        "Invalid value accepted by {$operation} for '{$field}'."
                    );
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString(
                        $field,
                        $exception->getMessage()
                    );

                    self::assertStringContainsString(
                        $message,
                        $exception->getMessage()
                    );
                }
            }
        }
    }

    /**
     * Verify that direct property assignments are also validated.
     */
    public function testDirectAssignmentIsValidated(): void {
        foreach (
            [
                'fixed_text',
                'variable_text',
                'inferred_text'
            ] as $field
        ) {
            foreach (['áéíóú', "\xC3\x28"] as $value) {
                $model = CharacterTypeContractModel::create();
                $model->$field = $value;

                try {
                    $model->validateForTest();

                    self::fail(
                        "Invalid direct assignment accepted for '{$field}'."
                    );
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString(
                        $field,
                        $exception->getMessage()
                    );
                }
            }
        }
    }

    /**
     * Verify Unicode default values.
     */
    public function testUnicodeDefaultValue(): void {
        $model = CharacterTypeContractModel::create();
        $fields = $model->getModel()['fields'];

        self::assertSame(
            'á🚀',
            $fields['default_text']['default']
        );

        $model->applyDefaultsForTest();
        $model->validateForTest();

        self::assertSame('á🚀', $model->default_text);
    }

    /**
     * Verify rejection of an overlong default value.
     */
    public function testInvalidCharDefaultIsRejected(): void {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('longer than 2 characters');

        new InvalidCharacterDefaultContractModel();
    }

    /**
     * Verify rejection of a malformed UTF-8 default value.
     */
    public function testInvalidUtf8DefaultIsRejected(): void {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('valid UTF-8');

        new InvalidCharacterEncodingContractModel();
    }

    /**
     * Verify that legacy TEXT retains its previous byte limit.
     */
    public function testLegacyTextRemainsUnchanged(): void {
        $model = CharacterTypeContractModel::create([
            'legacy_text' => 'áéí'
        ]);

        self::assertSame('áéí', $model->legacy_text);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            "The 'legacy_text' field cannot be longer than 4 characters."
        );

        $model->validateForTest();
    }

    /**
     * Verify that CHAR can be used as a non-incremental primary key.
     */
    public function testCharPrimaryKey(): void {
        $model = CharacterPrimaryKeyContractModel::from([
            'id' => 'AB12'
        ]);

        self::assertSame('AB12', $model->id);

        $fields = $model->getModel()['fields'];

        self::assertSame(OField::CHAR, $fields['id']['type']);
        self::assertFalse($fields['id']['auto_increment']);

        self::assertStringContainsString(
            '`id` CHAR(4) COLLATE utf8mb4_unicode_ci NOT NULL',
            $model->toSQL()
        );

        self::assertStringContainsString(
            'PRIMARY KEY (`id`)',
            $model->toSQL()
        );
    }

    /**
     * Verify that an invalid CHAR primary key cannot be used for deletion.
     */
    public function testInvalidCharPrimaryKeyIsRejected(): void {
        $model = CharacterPrimaryKeyContractModel::from([
            'id' => 'AB12'
        ]);

        $model->id = 'ABCDE';

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(
            "The 'id' field cannot be longer than 4 characters."
        );

        $model->delete();
    }

    /**
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function invalidCharacterModels(): array {
        return [
            'zero length' => [
                InvalidCharacterZeroLengthContractModel::class,
                'maximum length greater than zero'
            ],
            'excessive length' => [
                InvalidCharacterMaxLengthContractModel::class,
                'maximum length greater than 255'
            ],
            'invalid property type' => [
                InvalidCharacterPropertyContractModel::class,
                'expected type'
            ],
            'unsigned' => [
                InvalidCharacterUnsignedContractModel::class,
                'does not support UNSIGNED'
            ],
            'auto increment primary key' => [
                InvalidCharacterIncrementContractModel::class,
                'must use an integer ORM field type'
            ]
        ];
    }

    /**
     * Verify invalid CHAR field definitions.
     *
     * @param class-string<OModel> $class_name
     */
    #[DataProvider('invalidCharacterModels')]
    public function testInvalidCharacterDefinitions(
        string $class_name,
        string $message
    ): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);

        new $class_name();
    }
}

/**
 * Common timestamp fields for character type fixtures.
 */
abstract class CharacterTypeTimestampModel extends OModel {
    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Common integer primary key for character type fixtures.
 */
abstract class CharacterTypeBaseModel extends CharacterTypeTimestampModel {
    #[OPK]
    public ?int $id = null;
}

/**
 * Model containing canonical and legacy character types.
 */
final class CharacterTypeContractModel extends CharacterTypeBaseModel {
    #[OField(type: OField::CHAR, max: 4)]
    public ?string $fixed_text = null;

    #[OField(type: OField::VARCHAR, max: 4)]
    public ?string $variable_text = null;

    #[OField(max: 4)]
    public ?string $inferred_text = null;

    #[OField(type: OField::CHAR, max: 255)]
    public ?string $wide_text = null;

    #[OField(type: OField::TEXT, max: 4)]
    public ?string $legacy_text = null;

    #[OField(
        type: OField::CHAR,
        max: 2,
        default: 'á🚀'
    )]
    public ?string $default_text = null;

    public function validateForTest(): void {
        $this->validate();
    }

    public function applyDefaultsForTest(): void {
        $this->applyDefaults();
    }

    /**
     * @param array<string, mixed> $conditions
     *
     * @return array<string, string|int|float|bool|null>
     */
    public static function normalizeForTest(
        array $conditions
    ): array {
        return static::normalizeConditions($conditions);
    }
}

/**
 * Model with a CHAR primary key.
 */
final class CharacterPrimaryKeyContractModel extends CharacterTypeTimestampModel {
    #[OPK(
        type: OField::CHAR,
        incr: false,
        max: 4
    )]
    public ?string $id = null;
}

/**
 * Model with an invalid CHAR default length.
 */
final class InvalidCharacterDefaultContractModel extends CharacterTypeBaseModel {
    #[OField(
        type: OField::CHAR,
        max: 2,
        default: 'áéí'
    )]
    public ?string $value = null;
}

/**
 * Model with an invalid VARCHAR default encoding.
 */
final class InvalidCharacterEncodingContractModel extends CharacterTypeBaseModel {
    #[OField(
        type: OField::VARCHAR,
        max: 4,
        default: "\xC3\x28"
    )]
    public ?string $value = null;
}

/**
 * Model with a zero-length CHAR definition.
 */
final class InvalidCharacterZeroLengthContractModel extends CharacterTypeBaseModel {
    #[OField(type: OField::CHAR, max: 0)]
    public ?string $value = null;
}

/**
 * Model exceeding the maximum CHAR definition length.
 */
final class InvalidCharacterMaxLengthContractModel extends CharacterTypeBaseModel {
    #[OField(type: OField::CHAR, max: 256)]
    public ?string $value = null;
}

/**
 * Model with an incompatible PHP property type.
 */
final class InvalidCharacterPropertyContractModel extends CharacterTypeBaseModel {
    #[OField(type: OField::CHAR, max: 4)]
    public ?int $value = null;
}

/**
 * Model with an unsupported UNSIGNED modifier.
 */
final class InvalidCharacterUnsignedContractModel extends CharacterTypeBaseModel {
    #[OField(
        type: OField::CHAR,
        max: 4,
        unsigned: true
    )]
    public ?string $value = null;
}

/**
 * Model with an invalid auto-increment CHAR primary key.
 */
final class InvalidCharacterIncrementContractModel extends CharacterTypeTimestampModel {
    #[OPK(
        type: OField::CHAR,
        incr: true,
        max: 4
    )]
    public ?string $id = null;
}

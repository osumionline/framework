<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use InvalidArgumentException;
use PDO;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelByteLimitedTextTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists(
            'core',
            $GLOBALS
        );

        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_timezone = date_default_timezone_get();

        $this->project = new TemporaryProject();

        $config = new OConfig(
            $this->project->getBasePath()
        );

        $config->setOrmTimestampPrecision(0);
        $config->setOrmResultsCacheEnabled(false);

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        date_default_timezone_set('UTC');

        OModel::invalidateResultsCache();
    }

    protected function tearDown(): void {
        OModel::invalidateResultsCache();

        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        date_default_timezone_set(
            $this->previous_timezone
        );

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Verify the canonical textual field metadata.
     */
    public function testSchemaMetadata(): void {
        $model = ByteLimitedTextContractModel::create();
        $fields = $model->getModel()['fields'];

        self::assertSame('TINYTEXT', OField::TINYTEXT);
        self::assertSame('MEDIUMTEXT', OField::MEDIUMTEXT);
        self::assertSame('LONGTEXT', OField::LONGTEXT);

        self::assertSame(
            OField::TINYTEXT,
            $fields['tiny_text']['type']
        );

        self::assertSame(
            OField::MEDIUMTEXT,
            $fields['medium_text']['type']
        );

        self::assertSame(
            OField::LONGTEXT,
            $fields['long_text']['type']
        );

        self::assertSame(255, $fields['tiny_text']['max']);
        self::assertSame(16777215, $fields['medium_text']['max']);

        self::assertSame(
            PHP_INT_SIZE >= 8
                ? (int) '4294967295'
                : PHP_INT_MAX,
            $fields['long_text']['max']
        );

        self::assertSame(
            OField::TEXT,
            $fields['legacy_text']['type']
        );

        self::assertSame(4, $fields['legacy_text']['max']);
    }

    /**
     * Verify SQL generation for byte-limited textual fields.
     */
    public function testSqlDefinitions(): void {
        $sql = (new ByteLimitedTextContractModel())->toSQL();

        foreach ([
            'tiny_text' => 'TINYTEXT',
            'medium_text' => 'MEDIUMTEXT',
            'long_text' => 'LONGTEXT'
        ] as $field => $type) {
            self::assertStringContainsString(
                "`{$field}` {$type} COLLATE utf8mb4_unicode_ci",
                $sql
            );

            self::assertStringNotContainsString(
                "`{$field}` {$type}(",
                $sql
            );
        }

        self::assertStringContainsString(
            "`default_text` TINYTEXT COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'á🚀'",
            $sql
        );

        self::assertStringContainsString(
            '`legacy_text` VARCHAR(4) COLLATE utf8mb4_unicode_ci',
            $sql
        );
    }

    /**
     * Verify exact byte limits without allocating large strings.
     *
     * @return array<string, array{string, int}>
     */
    public static function byteLimitProvider(): array {
        return [
            'TINYTEXT' => [
                OField::TINYTEXT,
                255
            ],
            'MEDIUMTEXT' => [
                OField::MEDIUMTEXT,
                16777215
            ],
            'LONGTEXT' => [
                OField::LONGTEXT,
                PHP_INT_SIZE >= 8
                    ? (int) '4294967295'
                    : PHP_INT_MAX
            ]
        ];
    }

    #[DataProvider('byteLimitProvider')]
    public function testExactByteLimits(
        string $type,
        int $maximum
    ): void {
        self::assertTrue(
            OTextType::isByteLimitedType($type)
        );

        self::assertSame(
            $maximum,
            OTextType::getMaximumByteLength($type)
        );

        OTextType::assertByteLength(
            'value',
            $type,
            0
        );

        OTextType::assertByteLength(
            'value',
            $type,
            $maximum
        );

        if ($maximum < PHP_INT_MAX) {
            $this->expectException(
                UnexpectedValueException::class
            );

            $this->expectExceptionMessage(
                "longer than {$maximum} bytes"
            );

            OTextType::assertByteLength(
                'value',
                $type,
                $maximum + 1
            );
        }
    }

    public function testExactLongtextSqlLimit(): void {
        self::assertSame(
            '4294967295',
            OTextType::LONGTEXT_MAX_BYTES
        );
    }

    public function testNegativeByteLengthIsRejected(): void {
        $this->expectException(
            InvalidArgumentException::class
        );

        OTextType::assertByteLength(
            'value',
            OField::TINYTEXT,
            -1
        );
    }

    public function testLegacyTextIsNotByteLimitedType(): void {
        self::assertFalse(
            OTextType::isByteLimitedType(OField::TEXT)
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        OTextType::getMaximumByteLength(OField::TEXT);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function validValueProvider(): array {
        return [
            'null' => [null],
            'empty' => [''],
            'ascii' => ['Example'],
            'accented' => ['áéíóú'],
            'emoji' => ['🚀🌍🌙'],
            'combining character' => ["e\u{0301}"],
            'spaces' => ['  Example  '],
            'newlines' => ["First\nSecond\r\nThird"],
            'embedded null' => ["a\0b"],
            'maximum ASCII' => [
                str_repeat('a', 255)
            ],
            'maximum Unicode bytes' => [
                str_repeat('🚀', 63) . 'abc'
            ]
        ];
    }

    /**
     * Verify exact preservation of valid textual values.
     */
    #[DataProvider('validValueProvider')]
    public function testValidValuesArePreserved(
        ?string $value
    ): void {
        $data = [
            'tiny_text' => $value,
            'medium_text' => $value,
            'long_text' => $value
        ];

        $created = ByteLimitedTextContractModel::create(
            $data
        );

        $hydrated = ByteLimitedTextContractModel::from([
            'id' => 7,
            ...$data
        ]);

        foreach ($data as $field => $expected) {
            self::assertSame(
                $expected,
                $created->$field
            );

            self::assertSame(
                $expected,
                $hydrated->$field
            );
        }

        self::assertSame(
            $data,
            ByteLimitedTextContractModel::normalizeForTest(
                $data
            )
        );
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalidValueProvider(): array {
        $cases = [];

        foreach ([
            'tiny_text',
            'medium_text',
            'long_text'
        ] as $field) {
            $cases[$field . ' invalid UTF-8'] = [
                $field,
                "\xC3\x28",
                'valid UTF-8'
            ];

            $cases[$field . ' integer'] = [
                $field,
                123,
                'cannot be converted'
            ];

            $cases[$field . ' float'] = [
                $field,
                1.25,
                'cannot be converted'
            ];

            $cases[$field . ' boolean'] = [
                $field,
                true,
                'cannot be converted'
            ];

            $cases[$field . ' array'] = [
                $field,
                ['text'],
                'cannot be converted'
            ];
        }

        $cases['TINYTEXT ASCII overflow'] = [
            'tiny_text',
            str_repeat('a', 256),
            'longer than 255 bytes'
        ];

        $cases['TINYTEXT Unicode overflow'] = [
            'tiny_text',
            str_repeat('🚀', 64),
            'longer than 255 bytes'
        ];

        return $cases;
    }

    /**
     * Verify rejection during creation, hydration and real
     * ORM query preparation before any SQL is executed.
     */
    #[DataProvider('invalidValueProvider')]
    public function testInvalidValuesAreRejected(
        string $field,
        mixed $value,
        string $message
    ): void {
        $data = [$field => $value];

        $operations = [
            'create' => static fn(): OModel =>
                ByteLimitedTextContractModel::create($data),

            'from' => static fn(): OModel =>
                ByteLimitedTextContractModel::from([
                    'id' => 7,
                    ...$data
                ]),

            'findOne' => static fn(): ?OModel =>
                ByteLimitedTextContractModel::findOne($data)
        ];

        foreach ($operations as $operation => $callback) {
            try {
                $callback();

                self::fail(
                    "Invalid '{$field}' value accepted by {$operation}."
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

        self::assertSame([], $this->pdo->queries);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidAssignmentProvider(): array {
        return [
            'TINYTEXT overflow' => [
                'tiny_text',
                str_repeat('🚀', 64),
                'longer than 255 bytes'
            ],
            'TINYTEXT encoding' => [
                'tiny_text',
                "\xFF",
                'valid UTF-8'
            ],
            'MEDIUMTEXT encoding' => [
                'medium_text',
                "\xFF",
                'valid UTF-8'
            ],
            'LONGTEXT encoding' => [
                'long_text',
                "\xFF",
                'valid UTF-8'
            ]
        ];
    }

    /**
     * Verify that direct property assignments cannot bypass
     * validation before INSERT or UPDATE.
     */
    #[DataProvider('invalidAssignmentProvider')]
    public function testInvalidDirectAssignmentsAreRejected(
        string $field,
        string $value,
        string $message
    ): void {
        $models = [
            ByteLimitedTextContractModel::create(),
            ByteLimitedTextContractModel::from([
                'id' => 7,
                'default_text' => 'Valid'
            ])
        ];

        foreach ($models as $model) {
            $model->$field = $value;

            try {
                $model->save();

                self::fail(
                    "Invalid direct assignment accepted for '{$field}'."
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

        self::assertSame([], $this->pdo->queries);
    }

    /**
     * Verify insertion, defaults, updates and PDO string bindings.
     */
    public function testPersistenceAndStringBindings(): void {
        $data = [
            'tiny_text' => str_repeat('🚀', 63) . 'abc',
            'medium_text' => str_repeat('é', 256),
            'long_text' => str_repeat('🚀', 512)
        ];

        $model = ByteLimitedTextContractModel::create(
            $data
        );

        self::assertTrue($model->save());
        self::assertSame(7, $model->id);
        self::assertSame('á🚀', $model->default_text);

        $insert = $this->pdo->statements[0];

        foreach ($data as $field => $value) {
            self::assertSame(
                $value,
                $insert->bound[":{$field}"]
            );

            self::assertSame(
                PDO::PARAM_STR,
                $insert->bound_types[":{$field}"]
            );
        }

        self::assertSame(
            'á🚀',
            $insert->bound[':default_text']
        );

        $updated = [
            'tiny_text' => 'Updated 🚀',
            'medium_text' => 'Updated medium text',
            'long_text' => 'Updated long text'
        ];

        foreach ($updated as $field => $value) {
            $model->$field = $value;
        }

        self::assertTrue($model->save());

        $update = $this->pdo->statements[1];

        foreach ($updated as $field => $value) {
            self::assertSame(
                $value,
                $update->bound[":{$field}"]
            );

            self::assertSame(
                PDO::PARAM_STR,
                $update->bound_types[":{$field}"]
            );
        }

        self::assertCount(2, $this->pdo->queries);
    }

    /**
     * Verify ORM query bindings and PDO result hydration.
     */
    public function testQueryAndHydration(): void {
        $data = [
            'tiny_text' => 'año 🚀',
            'medium_text' => str_repeat('á', 256),
            'long_text' => str_repeat('🌍', 512)
        ];

        $this->pdo->next_rows = [[
            'id' => 7,
            ...$data
        ]];

        $model = ByteLimitedTextContractModel::findOne(
            $data
        );

        self::assertNotNull($model);

        $statement = $this->pdo->statements[0];

        foreach ($data as $field => $value) {
            self::assertSame(
                $value,
                $model->$field
            );

            self::assertSame(
                $value,
                $statement->bound[":{$field}"]
            );

            self::assertSame(
                PDO::PARAM_STR,
                $statement->bound_types[":{$field}"]
            );
        }

        self::assertCount(1, $this->pdo->queries);
    }

    /**
     * Verify UTF-8 code points crossing validation chunk boundaries.
     */
    public function testLargeUtf8ValueCrossesChunkBoundary(): void {
        $value = str_repeat('a', 1048575) . '🚀é';

        self::assertSame(
            $value,
            OTextType::normalizeByteLimitedValue(
                'value',
                OField::MEDIUMTEXT,
                $value
            )
        );

        self::assertSame(
            $value,
            OTextType::normalizeByteLimitedValue(
                'value',
                OField::LONGTEXT,
                $value
            )
        );
    }

    /**
     * Verify malformed UTF-8 crossing a chunk boundary.
     */
    public function testInvalidUtf8AcrossChunkBoundary(): void {
        $value = str_repeat('a', 1048575) . "\xF0\x9F\x92a";

        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage(
            'valid UTF-8'
        );

        OTextType::normalizeByteLimitedValue(
            'value',
            OField::LONGTEXT,
            $value
        );
    }

    /**
     * Verify malformed UTF-8 after a valid initial chunk.
     */
    public function testInvalidUtf8AfterInitialChunk(): void {
        $value = str_repeat('a', 1048576) . "\xFF";

        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage(
            'valid UTF-8'
        );

        OTextType::normalizeByteLimitedValue(
            'value',
            OField::LONGTEXT,
            $value
        );
    }

    /**
     * Verify that legacy TEXT behavior remains unchanged.
     */
    public function testLegacyTextRemainsUnchanged(): void {
        $model = ByteLimitedTextContractModel::create([
            'legacy_text' => 'áéí'
        ]);

        self::assertSame(
            'áéí',
            $model->legacy_text
        );

        $this->expectException(Exception::class);

        $this->expectExceptionMessage(
            "The 'legacy_text' field cannot be longer than 4 characters."
        );

        $model->save();
    }

    /**
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function invalidDefaultProvider(): array {
        return [
            'overlong default' => [
                InvalidTinyTextDefaultContractModel::class,
                'longer than 255 bytes'
            ],
            'invalid UTF-8 default' => [
                InvalidMediumTextDefaultContractModel::class,
                'valid UTF-8'
            ],
            'invalid PHP default type' => [
                InvalidLongTextDefaultContractModel::class,
                'cannot be converted'
            ]
        ];
    }

    #[DataProvider('invalidDefaultProvider')]
    public function testInvalidDefaultsAreRejected(
        string $class_name,
        string $message
    ): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage($message);

        new $class_name();
    }

    /**
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function invalidDefinitionProvider(): array {
        return [
            'property type' => [
                InvalidByteTextPropertyContractModel::class,
                'expected type'
            ],
            'unsigned' => [
                InvalidByteTextUnsignedContractModel::class,
                'does not support UNSIGNED'
            ],
            'tinytext primary key' => [
                InvalidTinyTextPrimaryKeyContractModel::class,
                'cannot use OField::TINYTEXT'
            ],
            'longtext primary key' => [
                InvalidLongTextPrimaryKeyContractModel::class,
                'cannot use OField::LONGTEXT'
            ],
            'foreign key' => [
                InvalidByteTextForeignKeyContractModel::class,
                'Foreign key field'
            ]
        ];
    }

    #[DataProvider('invalidDefinitionProvider')]
    public function testInvalidDefinitionsAreRejected(
        string $class_name,
        string $message
    ): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);

        new $class_name();
    }
}

/**
 * Common timestamp properties.
 */
abstract class ByteLimitedTextTimestampModel extends OModel {
    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Common integer primary key.
 */
abstract class ByteLimitedTextBaseModel extends ByteLimitedTextTimestampModel {
    #[OPK]
    public ?int $id = null;
}

/**
 * Model containing canonical byte-limited text types.
 */
final class ByteLimitedTextContractModel extends ByteLimitedTextBaseModel {
    #[OField(type: OField::TINYTEXT, max: 1)]
    public ?string $tiny_text = null;

    #[OField(type: OField::MEDIUMTEXT)]
    public ?string $medium_text = null;

    #[OField(type: OField::LONGTEXT)]
    public ?string $long_text = null;

    #[OField(
        type: OField::TINYTEXT,
        nullable: false,
        default: 'á🚀'
    )]
    public ?string $default_text = null;

    #[OField(type: OField::TEXT, max: 4)]
    public ?string $legacy_text = null;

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
 * Model with an overlong default value.
 */
final class InvalidTinyTextDefaultContractModel extends ByteLimitedTextBaseModel {
    private const string BLOCK =
        '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[OField(
        type: OField::TINYTEXT,
        default: self::BLOCK . self::BLOCK . self::BLOCK . self::BLOCK
    )]
    public ?string $value = null;
}

/**
 * Model with a malformed UTF-8 default value.
 */
final class InvalidMediumTextDefaultContractModel extends ByteLimitedTextBaseModel {
    #[OField(
        type: OField::MEDIUMTEXT,
        default: "\xC3\x28"
    )]
    public ?string $value = null;
}

/**
 * Model with an incompatible default value type.
 */
final class InvalidLongTextDefaultContractModel extends ByteLimitedTextBaseModel {
    #[OField(
        type: OField::LONGTEXT,
        default: 123
    )]
    public ?string $value = null;
}

/**
 * Model with an incompatible PHP property type.
 */
final class InvalidByteTextPropertyContractModel extends ByteLimitedTextBaseModel {
    #[OField(type: OField::MEDIUMTEXT)]
    public ?int $value = null;
}

/**
 * Model with an unsupported UNSIGNED modifier.
 */
final class InvalidByteTextUnsignedContractModel extends ByteLimitedTextBaseModel {
    #[OField(
        type: OField::LONGTEXT,
        unsigned: true
    )]
    public ?string $value = null;
}

/**
 * Model with an unsupported TINYTEXT primary key.
 */
final class InvalidTinyTextPrimaryKeyContractModel extends ByteLimitedTextTimestampModel {
    #[OPK(
        type: OField::TINYTEXT,
        incr: false
    )]
    public ?string $id = null;
}

/**
 * Model with an unsupported LONGTEXT primary key.
 */
final class InvalidLongTextPrimaryKeyContractModel extends ByteLimitedTextTimestampModel {
    #[OPK(
        type: OField::LONGTEXT,
        incr: false
    )]
    public ?string $id = null;
}

/**
 * Model with an unsupported textual foreign key.
 */
final class InvalidByteTextForeignKeyContractModel extends ByteLimitedTextBaseModel {
    #[OField(
        type: OField::MEDIUMTEXT,
        ref: 'other_table.value'
    )]
    public ?string $value = null;
}
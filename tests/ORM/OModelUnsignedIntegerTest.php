<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OInsertIdentityException;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelUnsignedIntegerTest extends TestCase {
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
     * Require a platform capable of representing INT UNSIGNED.
     */
    private function require64Bit(): void {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped(
                'Requires a 64-bit PHP integer environment.'
            );
        }
    }

    /**
     * Verify unsigned metadata, platform requirements and SQL.
     */
    public function testUnsignedSchemaAndSql(): void {
        if (PHP_INT_SIZE < 8) {
            $this->expectException(\Exception::class);

            $this->expectExceptionMessage(
                'requires a 64-bit PHP integer environment'
            );

            new UnsignedIntegerContractModel();

            return;
        }

        $model = new UnsignedIntegerContractModel();

        $fields = $model->getModel()['fields'];

        self::assertFalse(
            (new OField())->unsigned
        );

        self::assertFalse(
            (new OPK())->unsigned
        );

        foreach (
            [
                'id',
                'tiny',
                'small',
                'medium',
                'quantity',
                'inferred_int'
            ] as $field
        ) {
            self::assertTrue(
                $fields[$field]['unsigned']
            );
        }

        foreach (
            [
                'signed_int',
                'created_at',
                'updated_at'
            ] as $field
        ) {
            self::assertFalse(
                $fields[$field]['unsigned']
            );
        }

        self::assertSame(
            OField::INT,
            $fields['inferred_int']['type']
        );

        self::assertSame(
            255,
            $fields['tiny']['default']
        );

        self::assertSame(
            (int) '4294967295',
            $fields['quantity']['default']
        );

        $sql = $model->toSQL();

        foreach (
            [
                '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT',
                '`tiny` TINYINT UNSIGNED NOT NULL DEFAULT 255',
                '`small` SMALLINT UNSIGNED',
                '`medium` MEDIUMINT UNSIGNED',
                '`quantity` INT UNSIGNED NOT NULL DEFAULT 4294967295',
                '`inferred_int` INT UNSIGNED',
                '`signed_int` INT'
            ] as $definition
        ) {
            self::assertStringContainsString(
                $definition,
                $sql
            );
        }

        self::assertStringNotContainsString(
            '`signed_int` INT UNSIGNED',
            $sql
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsignedBoundaryProvider(): array {
        return [
            'TINYINT minimum' => ['tiny', '0'],
            'TINYINT maximum' => ['tiny', '255'],

            'SMALLINT minimum' => ['small', '0'],
            'SMALLINT maximum' => ['small', '65535'],

            'MEDIUMINT minimum' => ['medium', '0'],
            'MEDIUMINT maximum' => ['medium', '16777215'],

            'INT minimum' => ['quantity', '0'],
            'INT maximum' => ['quantity', '4294967295'],

            'inferred INT minimum' => ['inferred_int', '0'],
            'inferred INT maximum' => ['inferred_int', '4294967295']
        ];
    }

    /**
     * Verify normalization, hydration and query parameter values.
     */
    #[DataProvider('unsignedBoundaryProvider')]
    public function testUnsignedBoundaries(
        string $field,
        string $raw_value
    ): void {
        $this->require64Bit();

        $expected = (int) $raw_value;

        foreach ([$raw_value, $expected] as $input) {
            $model = UnsignedIntegerContractModel::create([
                $field => $input
            ]);

            self::assertSame(
                $expected,
                $model->get($field)
            );
        }

        $this->pdo->next_rows = [
            [
                'id' => '7',
                $field => $raw_value
            ]
        ];

        $models = UnsignedIntegerContractModel::where([
            $field => $raw_value
        ]);

        self::assertCount(1, $models);

        self::assertSame(
            $expected,
            $models[0]->get($field)
        );

        self::assertSame(
            $expected,
            $this->pdo->statements[0]->bound[':' . $field]
        );
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidUnsignedValueProvider(): array {
        return [
            'TINYINT negative' => ['tiny', -1],
            'TINYINT overflow' => ['tiny', 256],

            'SMALLINT negative' => ['small', -1],
            'SMALLINT overflow' => ['small', 65536],

            'MEDIUMINT negative' => ['medium', -1],
            'MEDIUMINT overflow' => ['medium', 16777216],

            'INT negative' => ['quantity', '-1'],
            'INT overflow' => ['quantity', '4294967296'],

            'inferred INT negative' => [
                'inferred_int',
                '-1'
            ],

            'inferred INT overflow' => [
                'inferred_int',
                '4294967296'
            ],

            'boolean true' => ['tiny', true],
            'boolean false' => ['tiny', false],
            'float' => ['small', 1.5],
            'integer as float' => ['small', 1.0],
            'fractional string' => ['medium', '1.5'],
            'scientific notation' => ['quantity', '1e3'],
            'empty string' => ['quantity', ''],
            'invalid string' => ['quantity', 'invalid'],

            'PHP integer overflow' => [
                'quantity',
                '9223372036854775808'
            ]
        ];
    }

    /**
     * Verify rejection of invalid unsigned hydration values.
     */
    #[DataProvider('invalidUnsignedValueProvider')]
    public function testRejectsInvalidHydration(
        string $field,
        mixed $value
    ): void {
        $this->require64Bit();

        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage($field);

        UnsignedIntegerContractModel::from([
            'id' => 7,
            $field => $value
        ]);
    }

    /**
     * Verify rejection of invalid query conditions before PDO.
     */
    #[DataProvider('invalidUnsignedValueProvider')]
    public function testRejectsInvalidQueryConditions(
        string $field,
        mixed $value
    ): void {
        $this->require64Bit();

        try {
            UnsignedIntegerContractModel::where([
                $field => $value
            ]);

            self::fail(
                'Invalid unsigned condition was accepted.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                $field,
                $exception->getMessage()
            );
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that direct property assignment cannot bypass validation.
     */
    public function testRejectsInvalidDirectAssignments(): void {
        $this->require64Bit();

        $invalid_values = [
            'tiny' => 256,
            'small' => 65536,
            'medium' => 16777216,
            'quantity' => (int) '4294967296',
            'inferred_int' => -1
        ];

        foreach ($invalid_values as $field => $value) {
            $model = UnsignedIntegerContractModel::create();

            $model->$field = $value;

            try {
                $model->save();

                self::fail(
                    "Invalid assignment accepted for '{$field}'."
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    $field,
                    $exception->getMessage()
                );
            }
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify unsigned defaults, generated identity, UPDATE and DELETE.
     */
    public function testUnsignedPersistence(): void {
        $this->require64Bit();

        $maximum = (int) '4294967295';

        $this->pdo->last_insert_id_result = (string) $maximum;

        $model = UnsignedIntegerContractModel::create([
            'small' => '65535',
            'medium' => '16777215',
            'inferred_int' => '4294967295',
            'signed_int' => -100
        ]);

        self::assertTrue(
            $model->save()
        );

        self::assertSame($maximum, $model->id);
        self::assertSame(255, $model->tiny);
        self::assertSame($maximum, $model->quantity);

        $insert_params = $this->pdo->statements[0]->bound;

        self::assertArrayNotHasKey(
            ':id',
            $insert_params
        );

        self::assertSame(
            255,
            $insert_params[':tiny']
        );

        self::assertSame(
            65535,
            $insert_params[':small']
        );

        self::assertSame(
            16777215,
            $insert_params[':medium']
        );

        self::assertSame(
            $maximum,
            $insert_params[':quantity']
        );

        self::assertSame(
            $maximum,
            $insert_params[':inferred_int']
        );

        self::assertSame(
            -100,
            $insert_params[':signed_int']
        );

        self::assertSame(
            $maximum,
            $model->toArray()['id']
        );

        $model->quantity = 0;

        self::assertTrue(
            $model->save()
        );

        $update_params = $this->pdo->statements[1]->bound;

        self::assertSame(
            0,
            $update_params[':quantity']
        );

        self::assertSame(
            $maximum,
            $update_params[':id']
        );

        self::assertTrue(
            $model->delete()
        );

        self::assertSame(
            $maximum,
            $this->pdo->statements[2]->bound[':id']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdentityProvider(): array {
        return [
            'overflow' => ['4294967296'],
            'negative' => ['-1'],
            'zero' => ['0']
        ];
    }

    /**
     * Verify that invalid generated identities make a model unusable
     * for subsequent writes.
     */
    #[DataProvider('invalidIdentityProvider')]
    public function testRejectsInvalidGeneratedIdentity(
        string $identity
    ): void {
        $this->require64Bit();

        $this->pdo->last_insert_id_result = $identity;

        $model = UnsignedIntegerContractModel::create();

        try {
            $model->save();

            self::fail(
                'Invalid generated identity was accepted.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertInstanceOf(
                UnexpectedValueException::class,
                $exception->getPrevious()
            );
        }

        self::assertNull($model->id);

        self::assertCount(
            1,
            $this->pdo->queries
        );

        try {
            $model->save();

            self::fail(
                'The affected model was reused.'
            );
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'generated primary key',
                $exception->getMessage()
            );
        }

        self::assertCount(
            1,
            $this->pdo->queries
        );
    }

    /**
     * Verify that invalid unsigned primary keys cannot be used to delete.
     */
    public function testRejectsInvalidPrimaryKeyForDeletion(): void {
        $this->require64Bit();

        foreach (
            [
                -1,
                (int) '4294967296'
            ] as $identity
        ) {
            $model = UnsignedIntegerContractModel::from([
                'id' => 7
            ]);

            $model->id = $identity;

            try {
                $model->delete();

                self::fail(
                    'Invalid primary key was accepted.'
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    'id',
                    $exception->getMessage()
                );
            }
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that nullable unsigned fields preserve SQL NULL.
     */
    public function testNullableUnsignedFieldsRemainNull(): void {
        $this->require64Bit();

        $model = UnsignedIntegerContractModel::create([
            'small' => null
        ]);

        self::assertTrue(
            $model->save()
        );

        self::assertNull(
            $this->pdo->statements[0]->bound[':small']
        );

        UnsignedIntegerContractModel::where([
            'small' => null
        ]);

        self::assertStringContainsString(
            '`small` IS NULL',
            $this->pdo->lastSql()
        );

        self::assertSame(
            [],
            $this->pdo->statements[1]->bound
        );
    }

    /**
     * @return array<string, array{class-string<OModel>}>
     */
    public static function unsupportedUnsignedTypeProvider(): array {
        return [
            'VARCHAR' => [
                InvalidUnsignedVarcharContractModel::class
            ],
            'NUMBER' => [
                InvalidUnsignedNumberContractModel::class
            ],
            'BIGINT' => [
                InvalidUnsignedBigintContractModel::class
            ],
            'textual primary key' => [
                InvalidUnsignedPrimaryKeyContractModel::class
            ]
        ];
    }

    /**
     * Verify that unsupported modifiers fail during model initialization.
     *
     * @param class-string<OModel> $class_name Model class.
     */
    #[DataProvider('unsupportedUnsignedTypeProvider')]
    public function testRejectsUnsupportedUnsignedTypes(
        string $class_name
    ): void {
        $this->expectException(\Exception::class);

        $this->expectExceptionMessage(
            'does not support UNSIGNED'
        );

        new $class_name();
    }

    /**
     * Verify rejection of defaults outside an unsigned field range.
     */
    public function testRejectsInvalidUnsignedDefault(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        new InvalidUnsignedDefaultContractModel();
    }

    /**
     * Verify that composite unsigned primary keys retain their values.
     */
    public function testUnsignedCompositePrimaryKeys(): void {
        $model = UnsignedCompositeKeyContractModel::create([
            'tenant_id' => '255',
            'record_id' => '65535'
        ]);

        self::assertTrue(
            $model->save()
        );

        $params = $this->pdo->statements[0]->bound;

        self::assertSame(
            255,
            $params[':tenant_id']
        );

        self::assertSame(
            65535,
            $params[':record_id']
        );

        self::assertSame(
            0,
            $this->pdo->last_insert_id_calls
        );

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`tenant_id` TINYINT UNSIGNED NOT NULL',
            $sql
        );

        self::assertStringContainsString(
            '`record_id` SMALLINT UNSIGNED NOT NULL',
            $sql
        );

        self::assertStringContainsString(
            'PRIMARY KEY (`tenant_id`, `record_id`)',
            $sql
        );

        self::assertStringNotContainsString(
            'AUTO_INCREMENT',
            $sql
        );
    }
}

/**
 * Test-only model containing supported unsigned integer types.
 */
final class UnsignedIntegerContractModel extends OModel {
    #[OPK(unsigned: true)]
    public ?int $id = null;

    #[OField(
        type: OField::TINYINT,
        unsigned: true,
        nullable: false,
        default: '255'
    )]
    public ?int $tiny = null;

    #[OField(
        type: OField::SMALLINT,
        unsigned: true
    )]
    public ?int $small = null;

    #[OField(
        type: OField::MEDIUMINT,
        unsigned: true
    )]
    public ?int $medium = null;

    #[OField(
        type: OField::INT,
        unsigned: true,
        nullable: false,
        default: '4294967295'
    )]
    public ?int $quantity = null;

    #[OField(unsigned: true)]
    public ?int $inferred_int = null;

    #[OField]
    public ?int $signed_int = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Shared metadata for invalid field definition tests.
 */
abstract class UnsignedDefinitionContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

final class InvalidUnsignedVarcharContractModel
    extends UnsignedDefinitionContractModel {

    #[OField(
        type: OField::VARCHAR,
        unsigned: true
    )]
    public ?string $value = null;
}

final class InvalidUnsignedNumberContractModel
    extends UnsignedDefinitionContractModel {

    #[OField(
        type: OField::NUMBER,
        unsigned: true
    )]
    public ?int $value = null;
}

final class InvalidUnsignedBigintContractModel
    extends UnsignedDefinitionContractModel {

    #[OField(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?string $value = null;
}

final class InvalidUnsignedDefaultContractModel
    extends UnsignedDefinitionContractModel {

    #[OField(
        type: OField::TINYINT,
        unsigned: true,
        default: '256'
    )]
    public ?int $value = null;
}

final class InvalidUnsignedPrimaryKeyContractModel extends OModel {
    #[OPK(
        type: OField::VARCHAR,
        incr: false,
        unsigned: true
    )]
    public ?string $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

final class UnsignedCompositeKeyContractModel extends OModel {
    #[OPK(
        type: OField::TINYINT,
        incr: false,
        unsigned: true
    )]
    public ?int $tenant_id = null;

    #[OPK(
        type: OField::SMALLINT,
        incr: false,
        unsigned: true
    )]
    public ?int $record_id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}
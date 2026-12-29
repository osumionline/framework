<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use PDO;
use LogicException;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelUnsignedBigintTest extends TestCase {
    private const string MAXIMUM = '18446744073709551615';
    private const string PREVIOUS = '18446744073709551614';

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
     * Verify unsigned BIGINT metadata and exact SQL defaults.
     */
    public function testSchemaAndSql(): void {
        $model = new UnsignedBigintContractModel();

        $fields = $model->getModel()['fields'];

        self::assertSame(
            OField::BIGINT,
            $fields['id']['type']
        );

        self::assertTrue(
            $fields['id']['unsigned']
        );

        self::assertTrue(
            $fields['quantity']['unsigned']
        );

        self::assertSame(
            self::MAXIMUM,
            $fields['quantity']['default']
        );

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
            $sql
        );

        self::assertStringContainsString(
            '`quantity` BIGINT UNSIGNED NOT NULL DEFAULT '
                . self::MAXIMUM,
            $sql
        );

        self::assertStringContainsString(
            '`optional_value` BIGINT UNSIGNED',
            $sql
        );
    }

    /**
     * @return array<string, array{int|string, string}>
     */
    public static function validValueProvider(): array {
        return [
            'integer zero' => [0, '0'],
            'string zero' => ['0', '0'],
            'integer one' => [1, '1'],
            'leading zeros' => ['000123', '123'],
            'explicit positive sign' => ['+000123', '123'],
            'multiple zeros' => ['000', '0'],
            'maximum native PHP integer' => [
                PHP_INT_MAX,
                (string) PHP_INT_MAX
            ],
            'signed BIGINT maximum' => [
                '9223372036854775807',
                '9223372036854775807'
            ],
            'above signed BIGINT maximum' => [
                '9223372036854775808',
                '9223372036854775808'
            ],
            'unsigned BIGINT maximum minus one' => [
                self::PREVIOUS,
                self::PREVIOUS
            ],
            'unsigned BIGINT maximum' => [
                self::MAXIMUM,
                self::MAXIMUM
            ]
        ];
    }

    /**
     * Verify exact normalization, hydration and parameter binding.
     */
    #[DataProvider('validValueProvider')]
    public function testPreservesExactValues(
        int|string $input,
        string $expected
    ): void {
        $model = UnsignedBigintContractModel::create([
            'quantity' => $input
        ]);

        self::assertSame(
            $expected,
            $model->quantity
        );

        $this->pdo->next_rows = [
            [
                'id' => self::MAXIMUM,
                'quantity' => $expected
            ]
        ];

        $models = UnsignedBigintContractModel::where([
            'quantity' => $input
        ]);

        self::assertCount(1, $models);

        self::assertSame(
            self::MAXIMUM,
            $models[0]->id
        );

        self::assertSame(
            $expected,
            $models[0]->quantity
        );

        self::assertStringContainsString(
            '`quantity` = CAST(:quantity AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertSame(
            $expected,
            $this->pdo->statements[0]->bound[':quantity']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $this->pdo->statements[0]->bound_types[':quantity']
        );

        $json = json_decode(
            $models[0]->toJSON(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            self::MAXIMUM,
            $json['id']
        );

        self::assertSame(
            $expected,
            $json['quantity']
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidValueProvider(): array {
        return [
            'negative integer' => [-1],
            'negative string' => ['-1'],
            'negative zero' => ['-0'],
            'overflow' => ['18446744073709551616'],
            'overflow with leading zeros' => [
                '00018446744073709551616'
            ],
            'large overflow' => [
                '999999999999999999999999'
            ],
            'boolean true' => [true],
            'boolean false' => [false],
            'floating point' => [1.5],
            'integer as float' => [1.0],
            'fractional string' => ['1.5'],
            'scientific notation' => ['1e3'],
            'empty string' => [''],
            'invalid string' => ['invalid'],
            'leading whitespace' => [' 123'],
            'trailing whitespace' => ['123 '],
            'hexadecimal' => ['0x123'],
            'binary' => ['0b101'],
            'array' => [[1]]
        ];
    }

    /**
     * Verify rejection before assigning or querying invalid values.
     */
    #[DataProvider('invalidValueProvider')]
    public function testRejectsInvalidValues(
        mixed $value
    ): void {
        foreach (
            ['create', 'from', 'where', 'count'] as $method
        ) {
            try {
                UnsignedBigintContractModel::$method([
                    'id' => 7,
                    'quantity' => $value
                ]);

                self::fail(
                    "Invalid BIGINT UNSIGNED accepted by {$method}."
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    'unsigned BIGINT range',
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
     * Verify exact unsigned identity recovery and CRUD parameters.
     */
    public function testUnsignedBigintPersistence(): void {
        $this->pdo->last_insert_id_result = self::MAXIMUM;

        $model = UnsignedBigintContractModel::create();

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            self::MAXIMUM,
            $model->id
        );

        self::assertSame(
            self::MAXIMUM,
            $model->quantity
        );

        $insert = $this->pdo->statements[0];

        self::assertArrayNotHasKey(
            ':id',
            $insert->bound
        );

        self::assertSame(
            self::MAXIMUM,
            $insert->bound[':quantity']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $insert->bound_types[':quantity']
        );

        self::assertNull(
            $insert->bound[':optional_value']
        );

        self::assertSame(
            PDO::PARAM_NULL,
            $insert->bound_types[':optional_value']
        );

        self::assertStringContainsString(
            'CAST(:quantity AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        $model->quantity = '+000' . self::PREVIOUS;

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            self::PREVIOUS,
            $model->quantity
        );

        $update = $this->pdo->statements[1];

        self::assertStringContainsString(
            '`quantity` = CAST(:quantity AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertStringContainsString(
            '`id` = CAST(:id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertSame(
            self::PREVIOUS,
            $update->bound[':quantity']
        );

        self::assertSame(
            self::MAXIMUM,
            $update->bound[':id']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $update->bound_types[':id']
        );

        $model->id = '000' . self::MAXIMUM;

        self::assertTrue(
            $model->delete()
        );

        self::assertStringContainsString(
            '`id` = CAST(:id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertSame(
            self::MAXIMUM,
            $this->pdo->statements[2]->bound[':id']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $this->pdo->statements[2]->bound_types[':id']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Verify exact primary key queries and COUNT conditions.
     */
    public function testPrimaryKeyQueries(): void {
        $this->pdo->next_rows = [
            [
                'id' => self::MAXIMUM,
                'quantity' => self::PREVIOUS
            ]
        ];

        $model = UnsignedBigintContractModel::findOne([
            'id' => self::MAXIMUM
        ]);

        self::assertNotNull($model);

        self::assertSame(
            self::MAXIMUM,
            $model->id
        );

        self::assertStringContainsString(
            '`id` = CAST(:id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        UnsignedBigintContractModel::count([
            'id' => self::MAXIMUM
        ]);

        self::assertStringContainsString(
            '`id` = CAST(:id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertSame(
            self::MAXIMUM,
            $this->pdo->statements[1]->bound[':id']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $this->pdo->statements[1]->bound_types[':id']
        );
    }

    /**
     * Verify that nullable BIGINT UNSIGNED conditions use SQL NULL.
     */
    public function testNullCondition(): void {
        UnsignedBigintContractModel::where([
            'optional_value' => null
        ]);

        self::assertStringContainsString(
            '`optional_value` IS NULL',
            $this->pdo->lastSql()
        );

        self::assertSame(
            [],
            $this->pdo->statements[0]->bound
        );
    }

    /**
     * Verify rejection of invalid direct assignments before SQL.
     */
    public function testRejectsInvalidDirectAssignments(): void {
        foreach (
            [
                '-1',
                '18446744073709551616',
                '1e3'
            ] as $value
        ) {
            $model = UnsignedBigintContractModel::create();

            $model->quantity = $value;

            try {
                $model->save();

                self::fail(
                    'Invalid direct assignment was accepted.'
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    'quantity',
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
     * @return array<string, array{string|false}>
     */
    public static function invalidIdentityProvider(): array {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'overflow' => ['18446744073709551616'],
            'invalid string' => ['invalid'],
            'missing identity' => [false]
        ];
    }

    /**
     * Verify that failed identity recovery prevents further writes.
     */
    #[DataProvider('invalidIdentityProvider')]
    public function testRejectsInvalidGeneratedIdentity(
        string|false $identity
    ): void {
        $this->pdo->last_insert_id_result = $identity;

        $model = UnsignedBigintContractModel::create();

        try {
            $model->save();

            self::fail(
                'Invalid identity was accepted.'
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
     * Verify invalid primary keys cannot be used for deletion.
     */
    public function testRejectsInvalidPrimaryKeyForDeletion(): void {
        $model = UnsignedBigintContractModel::from([
            'id' => self::MAXIMUM
        ]);

        $model->id = '18446744073709551616';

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

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that BIGINT UNSIGNED requires a PHP string property.
     */
    public function testRejectsIntegerProperty(): void {
        $this->expectException(\Exception::class);

        $this->expectExceptionMessage(
            "expected PHP type 'string'"
        );

        new InvalidUnsignedBigintPropertyContractModel();
    }

    /**
     * Verify validation of out-of-range schema defaults.
     */
    public function testRejectsInvalidDefault(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        new InvalidUnsignedBigintDefaultContractModel();
    }

    /**
     * Verify manual composite keys with different unsigned integer types.
     */
    public function testCompositePrimaryKeys(): void {
        $model = UnsignedBigintCompositeContractModel::create([
            'tenant_id' => self::MAXIMUM,
            'record_id' => '65535'
        ]);

        self::assertTrue(
            $model->save()
        );

        $statement = $this->pdo->statements[0];

        self::assertSame(
            self::MAXIMUM,
            $statement->bound[':tenant_id']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $statement->bound_types[':tenant_id']
        );

        self::assertSame(
            65535,
            $statement->bound[':record_id']
        );

        self::assertSame(
            PDO::PARAM_INT,
            $statement->bound_types[':record_id']
        );

        self::assertSame(
            0,
            $this->pdo->last_insert_id_calls
        );

        self::assertTrue(
            $model->delete()
        );

        self::assertStringContainsString(
            '`tenant_id` = CAST(:tenant_id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertStringContainsString(
            '`record_id` = :record_id',
            $this->pdo->lastSql()
        );
    }
}

/**
 * Test-only model containing BIGINT UNSIGNED fields.
 */
final class UnsignedBigintContractModel extends OModel {
    #[OPK(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?string $id = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true,
        nullable: false,
        default: '18446744073709551615'
    )]
    public ?string $quantity = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?string $optional_value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

final class InvalidUnsignedBigintPropertyContractModel extends OModel {
    #[OPK(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?int $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

final class InvalidUnsignedBigintDefaultContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true,
        default: '18446744073709551616'
    )]
    public ?string $value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

final class UnsignedBigintCompositeContractModel extends OModel {
    #[OPK(
        type: OField::BIGINT,
        unsigned: true,
        incr: false
    )]
    public ?string $tenant_id = null;

    #[OPK(
        type: OField::SMALLINT,
        unsigned: true,
        incr: false
    )]
    public ?int $record_id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

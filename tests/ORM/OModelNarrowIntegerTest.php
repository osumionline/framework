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
use Osumi\OsumiFramework\Tests\Fixtures\ORM\NarrowIntegerModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelNarrowIntegerTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    /**
     * Install an isolated framework context and SQL-spy connection.
     *
     * @return void
     */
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

    /**
     * Restore the original framework context and remove test resources.
     *
     * @return void
     */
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
     * Provide signed narrow integer boundary values.
     *
     * @return array<string, array{string, int}>
     */
    public static function signedBoundaryProvider(): array {
        return [
            'tiny minimum' => ['tiny', -128],
            'tiny zero' => ['tiny', 0],
            'tiny maximum' => ['tiny', 127],

            'small minimum' => ['small', -32768],
            'small zero' => ['small', 0],
            'small maximum' => ['small', 32767],

            'medium minimum' => ['medium', -8388608],
            'medium zero' => ['medium', 0],
            'medium maximum' => ['medium', 8388607]
        ];
    }

    /**
     * Verify that narrow integer boundaries are preserved during
     * construction, query normalization and PDO hydration.
     *
     * @param string $field_name Model field name.
     * @param int $value Expected integer value.
     *
     * @return void
     */
    #[DataProvider('signedBoundaryProvider')]
    public function testSignedBoundariesArePreserved(
        string $field_name,
        int $value
    ): void {
        foreach ([$value, (string) $value] as $input) {
            $model = NarrowIntegerModel::create(
                [
                    $field_name => $input
                ]
            );

            self::assertSame(
                $value,
                $model->get($field_name)
            );
        }

        $row = [
            'id' => '7',
            'tiny' => '0',
            'small' => '0',
            'medium' => '0',
            'active' => '0',
            'created_at' => '2026-12-24 10:00:00',
            'updated_at' => '2026-12-24 10:00:00'
        ];

        $row[$field_name] = (string) $value;

        $this->pdo->next_rows = [$row];

        $models = NarrowIntegerModel::where(
            [
                $field_name => (string) $value
            ]
        );

        self::assertCount(
            1,
            $models
        );

        self::assertSame(
            $value,
            $models[0]->get($field_name)
        );

        self::assertSame(
            $value,
            $this->pdo->statements[0]->bound[
                ':' . $field_name
            ]
        );
    }

    /**
     * Provide integer values outside the SQL type ranges.
     *
     * @return array<string, array{string, int}>
     */
    public static function outOfRangeProvider(): array {
        return [
            'tiny underflow' => ['tiny', -129],
            'tiny overflow' => ['tiny', 128],

            'small underflow' => ['small', -32769],
            'small overflow' => ['small', 32768],

            'medium underflow' => ['medium', -8388609],
            'medium overflow' => ['medium', 8388608]
        ];
    }

    /**
     * Provide invalid narrow integer values and representations.
     *
     * @return array<string, array{string, mixed}>
     */
    public static function invalidInputProvider(): array {
        $values = [];

        foreach (
            self::outOfRangeProvider()
            as $name => [$field_name, $value]
        ) {
            $values[$name . ' integer'] = [
                $field_name,
                $value
            ];

            $values[$name . ' string'] = [
                $field_name,
                (string) $value
            ];
        }

        return [
            ...$values,
            'boolean true' => ['tiny', true],
            'boolean false' => ['tiny', false],
            'floating point' => ['small', 1.5],
            'integer as float' => ['small', 1.0],
            'fractional string' => ['medium', '1.5'],
            'scientific notation' => ['medium', '1e3'],
            'non-numeric string' => ['small', 'invalid'],
            'empty string' => ['tiny', ''],
            'PHP integer overflow' => [
                'medium',
                '9223372036854775808'
            ]
        ];
    }

    /**
     * Verify that hydration rejects invalid narrow integer values.
     *
     * @param string $field_name Model field name.
     * @param mixed $value Invalid value.
     *
     * @return void
     */
    #[DataProvider('invalidInputProvider')]
    public function testHydrationRejectsInvalidValues(
        string $field_name,
        mixed $value
    ): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        NarrowIntegerModel::from(
            [
                'id' => 7,
                $field_name => $value
            ]
        );
    }

    /**
     * Verify that invalid query conditions are rejected before SQL
     * is prepared.
     *
     * @param string $field_name Model field name.
     * @param mixed $value Invalid value.
     *
     * @return void
     */
    #[DataProvider('invalidInputProvider')]
    public function testQueryRejectsInvalidValues(
        string $field_name,
        mixed $value
    ): void {
        try {
            NarrowIntegerModel::where(
                [
                    $field_name => $value
                ]
            );

            self::fail(
                'Invalid query conditions must be rejected.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                $field_name,
                $exception->getMessage()
            );
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that direct property assignment cannot bypass range
     * validation before persistence.
     *
     * @param string $field_name Model field name.
     * @param int $value Out-of-range integer.
     *
     * @return void
     */
    #[DataProvider('outOfRangeProvider')]
    public function testDirectAssignmentRejectsOutOfRangeValues(
        string $field_name,
        int $value
    ): void {
        $model = NarrowIntegerModel::create();

        $model->$field_name = $value;

        try {
            $model->save();

            self::fail(
                'Out-of-range values must not be persisted.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                $field_name,
                $exception->getMessage()
            );
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify field metadata, normalized defaults and SQL definitions.
     *
     * @return void
     */
    public function testSchemaPreservesIntegerTypes(): void {
        $model = new NarrowIntegerModel();

        $fields = $model->getModel()['fields'];

        self::assertSame(
            OField::SMALLINT,
            $fields['id']['type']
        );

        self::assertSame(
            OField::TINYINT,
            $fields['tiny']['type']
        );

        self::assertSame(
            OField::SMALLINT,
            $fields['small']['type']
        );

        self::assertSame(
            OField::MEDIUMINT,
            $fields['medium']['type']
        );

        self::assertSame(
            -3,
            $fields['tiny']['default']
        );

        self::assertSame(
            12,
            $fields['small']['default']
        );

        self::assertFalse(
            $fields['tiny']['nullable']
        );

        self::assertTrue(
            $fields['medium']['nullable']
        );

        self::assertSame(
            OField::NUMBER,
            $fields['legacy_number']['type']
        );

        self::assertSame(
            OField::BOOL,
            $fields['active']['type']
        );

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`id` SMALLINT NOT NULL AUTO_INCREMENT',
            $sql
        );

        self::assertStringContainsString(
            '`tiny` TINYINT NOT NULL DEFAULT -3',
            $sql
        );

        self::assertStringContainsString(
            '`small` SMALLINT DEFAULT 12',
            $sql
        );

        self::assertStringContainsString(
            '`medium` MEDIUMINT',
            $sql
        );

        self::assertStringContainsString(
            '`legacy_number` INT(11)',
            $sql
        );

        self::assertStringContainsString(
            '`active` TINYINT(1) NOT NULL DEFAULT 0',
            $sql
        );

        /*
         * The existing NUMBER normalization contract remains unchanged.
         */
        $legacy = NarrowIntegerModel::create(
            [
                'legacy_number' => PHP_INT_MAX
            ]
        );

        self::assertSame(
            PHP_INT_MAX,
            $legacy->legacy_number
        );
    }

    /**
     * Verify INSERT and UPDATE values, defaults and generated identity.
     *
     * @return void
     */
    public function testNarrowIntegerPersistence(): void {
        $this->pdo->last_insert_id_result = '32767';

        $model = NarrowIntegerModel::create(
            [
                'medium' => '-8388608',
                'legacy_number' => 42
            ]
        );

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            32767,
            $model->id
        );

        self::assertSame(
            -3,
            $model->tiny
        );

        self::assertSame(
            12,
            $model->small
        );

        self::assertSame(
            -8388608,
            $model->medium
        );

        self::assertFalse(
            $model->active
        );

        $insert_params = $this->pdo->statements[0]->bound;

        self::assertArrayNotHasKey(
            ':id',
            $insert_params
        );

        self::assertSame(
            -3,
            $insert_params[':tiny']
        );

        self::assertSame(
            12,
            $insert_params[':small']
        );

        self::assertSame(
            -8388608,
            $insert_params[':medium']
        );

        $model->tiny = 127;
        $model->small = -32768;
        $model->medium = 8388607;

        self::assertTrue(
            $model->save()
        );

        self::assertStringStartsWith(
            'UPDATE `narrow_integer_model`',
            $this->pdo->lastSql()
        );

        $update_params = $this->pdo->statements[1]->bound;

        self::assertSame(
            127,
            $update_params[':tiny']
        );

        self::assertSame(
            -32768,
            $update_params[':small']
        );

        self::assertSame(
            8388607,
            $update_params[':medium']
        );

        self::assertSame(
            32767,
            $update_params[':id']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Verify that nullable narrow integer fields preserve SQL NULL.
     *
     * @return void
     */
    public function testNullableIntegerValuesRemainNull(): void {
        $model = NarrowIntegerModel::create(
            [
                'medium' => null
            ]
        );

        self::assertTrue(
            $model->save()
        );

        self::assertNull(
            $model->medium
        );

        self::assertNull(
            $this->pdo->statements[0]->bound[':medium']
        );

        NarrowIntegerModel::where(
            [
                'medium' => null
            ]
        );

        self::assertStringContainsString(
            '`medium` IS NULL',
            $this->pdo->lastSql()
        );

        self::assertSame(
            [],
            $this->pdo->statements[1]->bound
        );
    }

    /**
     * Verify that generated identities must fit the declared SQL type.
     *
     * @return void
     */
    public function testGeneratedSmallIntOverflowIsRejected(): void {
        $this->pdo->last_insert_id_result = '32768';

        $model = NarrowIntegerModel::create();

        try {
            $model->save();

            self::fail(
                'Generated SMALLINT overflow must be rejected.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertInstanceOf(
                UnexpectedValueException::class,
                $exception->getPrevious()
            );
        }

        self::assertNull(
            $model->id
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        try {
            $model->save();

            self::fail(
                'The affected model must not be reusable.'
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
     * Verify that deleting with an out-of-range primary key is
     * rejected before SQL is prepared.
     *
     * @return void
     */
    public function testDeleteRejectsOutOfRangePrimaryKey(): void {
        $model = NarrowIntegerModel::from(
            [
                'id' => 7,
                'tiny' => 1,
                'active' => true
            ]
        );

        $model->id = 32768;

        try {
            $model->delete();

            self::fail(
                'An invalid primary key must not be used for deletion.'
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
     * Verify that narrow integer types can be used as manually
     * assigned composite primary keys.
     *
     * @return void
     */
    public function testCompositeNarrowIntegerKeys(): void {
        $model = NarrowCompositeKeyContractModel::create(
            [
                'tenant_id' => -128,
                'record_id' => 8388607
            ]
        );

        self::assertTrue(
            $model->save()
        );

        $params = $this->pdo->statements[0]->bound;

        self::assertSame(
            -128,
            $params[':tenant_id']
        );

        self::assertSame(
            8388607,
            $params[':record_id']
        );

        self::assertSame(
            0,
            $this->pdo->last_insert_id_calls
        );

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`tenant_id` TINYINT NOT NULL',
            $sql
        );

        self::assertStringContainsString(
            '`record_id` MEDIUMINT NOT NULL',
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

    /**
     * Verify that an invalid narrow integer default is rejected
     * during schema initialization.
     *
     * @return void
     */
    public function testInvalidDefaultIsRejected(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        new InvalidNarrowIntegerDefaultContractModel();
    }

    /**
     * Verify that a narrow integer does not accept a string property.
     *
     * @return void
     */
    public function testInvalidPropertyTypeIsRejected(): void {
        $this->expectException(
            \Exception::class
        );

        new InvalidNarrowIntegerPropertyContractModel();
    }
}

/**
 * Test-only model with manually assigned narrow integer composite keys.
 */
final class NarrowCompositeKeyContractModel extends OModel {
    #[OPK(
        type: OField::TINYINT,
        incr: false
    )]
    public ?int $tenant_id = null;

    #[OPK(
        type: OField::MEDIUMINT,
        incr: false
    )]
    public ?int $record_id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Test-only model with an invalid TINYINT default.
 */
final class InvalidNarrowIntegerDefaultContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::TINYINT,
        default: '128'
    )]
    public ?int $value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Test-only model with an incompatible PHP property type.
 */
final class InvalidNarrowIntegerPropertyContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::TINYINT
    )]
    public ?string $value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}
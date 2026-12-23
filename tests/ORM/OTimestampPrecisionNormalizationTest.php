<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampInvalidDefaultModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampLiteralDefaultModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampPrecisionModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampTimezoneDefaultModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OTimestampPrecisionNormalizationTest extends TestCase {
    private TemporaryProject $project;
    private OConfig $config;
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

        $this->config = new OConfig(
            $this->project->getBasePath()
        );

        $this->config->setOrmTimestampPrecision(3);

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $this->config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        date_default_timezone_set('UTC');

        TimestampPrecisionModel::clearResultRowsForTest();
    }

    /**
     * Restore the original framework context and clear cached rows.
     *
     * @return void
     */
    protected function tearDown(): void {
        TimestampPrecisionModel::clearResultRowsForTest();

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
     * Provide a synthetic database row with different representations.
     *
     * @return array<string, mixed> Database row.
     */
    private function databaseRow(): array {
        return [
            'id' => '7',
            'name' => 'Hydrated record',
            'processed_at' => '2026-12-23 10:34:12.3',
            'legacy_at' => '2026-12-23 10:34:12.000',
            'received_at' => '2026-12-23 10:34:12.340000',
            'event_date' => '2026-12-23',
            'amount' => '12.5000',
            'created_at' => '2026-12-23 10:34:12.347000',
            'updated_at' => '2026-12-23 10:34:12.34',
            'deleted_at' => null
        ];
    }

    /**
     * Verify canonical representations for all supported precisions.
     *
     * @param int $precision Effective timestamp precision.
     * @param string $input Raw value.
     * @param string $expected Canonical value.
     *
     * @return void
     */
    #[DataProvider('validTimestampProvider')]
    public function testTimestampValuesAreNormalized(
        int $precision,
        string $input,
        string $expected
    ): void {
        $this->config->setOrmTimestampPrecision(
            $precision
        );

        $model = TimestampPrecisionModel::create([
            'updated_at' => $input
        ]);

        self::assertSame(
            $expected,
            $model->updated_at
        );
    }

    /**
     * Provide exactly representable timestamp values.
     *
     * @return array<string, array{int, string, string}> Valid values.
     */
    public static function validTimestampProvider(): array {
        $base = '2026-12-23 10:34:12';

        return [
            'seconds with zero fraction' => [
                0,
                $base . '.000',
                $base
            ],
            'one digit' => [
                1,
                $base . '.3',
                $base . '.3'
            ],
            'two digits' => [
                2,
                $base . '.34',
                $base . '.34'
            ],
            'milliseconds without fraction' => [
                3,
                $base,
                $base . '.000'
            ],
            'milliseconds with short fraction' => [
                3,
                $base . '.1',
                $base . '.100'
            ],
            'milliseconds with trailing zeros' => [
                3,
                $base . '.347000',
                $base . '.347'
            ],
            'four digits' => [
                4,
                $base . '.3478',
                $base . '.3478'
            ],
            'five digits' => [
                5,
                $base . '.34789',
                $base . '.34789'
            ],
            'microseconds with short fraction' => [
                6,
                $base . '.347',
                $base . '.347000'
            ],
            'microseconds' => [
                6,
                $base . '.347891',
                $base . '.347891'
            ]
        ];
    }

    /**
     * Verify that invalid DATETIME input is rejected during construction.
     *
     * @param mixed $value Invalid value.
     *
     * @return void
     */
    #[DataProvider('invalidTimestampProvider')]
    public function testInvalidTimestampIsRejectedDuringConstruction(
        mixed $value
    ): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage(
            "DATETIME field 'created_at'"
        );

        TimestampPrecisionModel::create([
            'created_at' => $value
        ]);
    }

    /**
     * Provide malformed or non-representable DATETIME values.
     *
     * @return array<string, array{mixed}> Invalid values.
     */
    public static function invalidTimestampProvider(): array {
        return [
            'date only' => [
                '2026-12-23'
            ],
            'invalid calendar date' => [
                '2026-04-31 10:34:12.123'
            ],
            'invalid leap day' => [
                '2026-02-29 10:34:12.123'
            ],
            'invalid hour' => [
                '2026-12-23 24:34:12.123'
            ],
            'invalid minute' => [
                '2026-12-23 10:60:12.123'
            ],
            'invalid second' => [
                '2026-12-23 10:34:60.123'
            ],
            'empty fraction' => [
                '2026-12-23 10:34:12.'
            ],
            'seven fractional digits' => [
                '2026-12-23 10:34:12.1230000'
            ],
            'non-representable fraction' => [
                '2026-12-23 10:34:12.1234'
            ],
            'ISO separator' => [
                '2026-12-23T10:34:12.123'
            ],
            'timezone suffix' => [
                '2026-12-23 10:34:12.123Z'
            ],
            'trailing whitespace' => [
                '2026-12-23 10:34:12.123 '
            ],
            'null byte' => [
                "2026-12-23 10:34:12\0"
            ],
            'integer' => [
                123456
            ],
            'array' => [
                ['2026-12-23 10:34:12']
            ]
        ];
    }

    /**
     * Verify that ordinary legacy DATETIME fields cannot lose
     * significant fractional digits.
     *
     * @return void
     */
    public function testLegacyPrecisionRejectsNonZeroFraction(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        TimestampPrecisionModel::create([
            'legacy_at' => '2026-12-23 10:34:12.001'
        ]);
    }

    /**
     * Verify that nullable temporal values remain null.
     *
     * @return void
     */
    public function testNullTemporalValuesRemainNull(): void {
        $model = TimestampPrecisionModel::create([
            'processed_at' => null,
            'legacy_at' => null,
            'deleted_at' => null
        ]);

        self::assertNull($model->processed_at);
        self::assertNull($model->legacy_at);
        self::assertNull($model->deleted_at);
    }

    /**
     * Verify that query results are hydrated using canonical timestamps.
     *
     * @return void
     */
    public function testHydrationNormalizesEveryTimestamp(): void {
        $this->pdo->next_rows = [
            $this->databaseRow()
        ];

        $models = TimestampPrecisionModel::all();

        self::assertCount(1, $models);

        $model = $models[0];

        self::assertSame(7, $model->id);

        self::assertSame(
            '2026-12-23 10:34:12.300000',
            $model->processed_at
        );

        self::assertSame(
            '2026-12-23 10:34:12',
            $model->legacy_at
        );

        self::assertSame(
            '2026-12-23 10:34:12.340',
            $model->received_at
        );

        self::assertSame(
            '2026-12-23 10:34:12.347',
            $model->created_at
        );

        self::assertSame(
            '2026-12-23 10:34:12.340',
            $model->updated_at
        );

        self::assertSame(
            '2026-12-23',
            $model->event_date
        );

        self::assertSame(
            '12.5000',
            $model->amount
        );

        self::assertNull(
            $model->deleted_at
        );
    }

    /**
     * Verify equivalent temporal conditions produce the same cache key.
     *
     * @return void
     */
    public function testEquivalentConditionsShareResultCache(): void {
        $this->pdo->next_rows = [
            $this->databaseRow()
        ];

        $first = TimestampPrecisionModel::findOne([
            'created_at' => '2026-12-23 10:34:12.347'
        ]);

        $second = TimestampPrecisionModel::findOne([
            'created_at' => '2026-12-23 10:34:12.347000'
        ]);

        self::assertInstanceOf(
            TimestampPrecisionModel::class,
            $first
        );

        self::assertInstanceOf(
            TimestampPrecisionModel::class,
            $second
        );

        self::assertNotSame(
            $first,
            $second
        );

        self::assertSame(
            $first->created_at,
            $second->created_at
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        self::assertSame(
            '2026-12-23 10:34:12.347',
            $this->pdo->statements[0]->bound[':created_at']
        );
    }

    /**
     * Verify that count queries normalize temporal conditions.
     *
     * @return void
     */
    public function testCountNormalizesTimestampConditions(): void {
        self::assertSame(
            0,
            TimestampPrecisionModel::count([
                'updated_at' => '2026-12-23 10:34:12.1',
                'deleted_at' => null
            ])
        );

        self::assertSame(
            '2026-12-23 10:34:12.100',
            $this->pdo->statements[0]->bound[':updated_at']
        );

        self::assertStringContainsString(
            '`deleted_at` IS NULL',
            $this->pdo->queries[0]
        );
    }

    /**
     * Verify invalid temporal query conditions fail before SQL execution.
     *
     * @return void
     */
    public function testInvalidConditionIsRejectedBeforeQuery(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        try {
            TimestampPrecisionModel::where([
                'created_at' => '2026-12-23 10:34:12.3471'
            ]);
        } finally {
            self::assertCount(
                0,
                $this->pdo->queries
            );
        }
    }

    /**
     * Verify equivalent direct assignments do not produce dirty fields.
     *
     * @return void
     */
    public function testEquivalentAssignmentDoesNotCauseUpdate(): void {
        $model = TimestampPrecisionModel::from(
            $this->databaseRow()
        );

        $model->received_at =
            '2026-12-23 10:34:12.340000';

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            '2026-12-23 10:34:12.340',
            $model->received_at
        );

        self::assertSame(
            0,
            $model->getClockReadsForTest()
        );

        self::assertCount(
            0,
            $this->pdo->queries
        );
    }

    /**
     * Verify changed temporal values are normalized before UPDATE.
     *
     * @return void
     */
    public function testChangedAssignmentIsNormalizedBeforeUpdate(): void {
        $model = TimestampPrecisionModel::from(
            $this->databaseRow()
        );

        $model->setTimestampForTest(
            new DateTimeImmutable(
                '2026-12-24 00:00:00.123456',
                new DateTimeZone('UTC')
            )
        );

        $model->processed_at =
            '2026-12-24 10:00:00.12';

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            '2026-12-24 10:00:00.120000',
            $model->processed_at
        );

        self::assertSame(
            '2026-12-24 00:00:00.123',
            $model->updated_at
        );

        $params = $this->pdo->statements[0]->bound;

        self::assertSame(
            $model->processed_at,
            $params[':processed_at']
        );

        self::assertSame(
            $model->updated_at,
            $params[':updated_at']
        );

        self::assertArrayNotHasKey(
            ':created_at',
            $params
        );
    }

    /**
     * Verify that invalid database values are not silently truncated.
     *
     * @return void
     */
    public function testInvalidHydratedValueIsRejected(): void {
        $row = $this->databaseRow();

        $row['created_at'] =
            '2026-12-23 10:34:12.347891';

        $this->pdo->next_rows = [$row];

        $this->expectException(
            UnexpectedValueException::class
        );

        TimestampPrecisionModel::all();
    }

    /**
     * Verify literal defaults are normalized without freezing
     * configuration-dependent values in the schema cache.
     *
     * @return void
     */
    public function testLiteralDefaultsPreserveSchemaCache(): void {
        $model = new TimestampLiteralDefaultModel();

        $first_schema = $model->getModel();

        self::assertSame(
            '2026-12-23 10:34:12.100',
            $first_schema['fields']['scheduled_at']['default']
        );

        self::assertSame(
            '2026-12-23 10:34:12',
            $first_schema['fields']['legacy_at']['default']
        );

        self::assertSame(
            '2026-12-23 10:34:12.000',
            $first_schema['fields']['created_at']['default']
        );

        self::assertStringContainsString(
            "`scheduled_at` DATETIME(3) DEFAULT '2026-12-23 10:34:12.100'",
            $model->toSQL()
        );

        $model->applyDefaultsForTest();

        self::assertSame(
            '2026-12-23 10:34:12.100',
            $model->scheduled_at
        );

        self::assertSame(
            '2026-12-23 10:34:12.000',
            $model->created_at
        );

        $this->config->setOrmTimestampPrecision(6);

        $another_model = new TimestampLiteralDefaultModel();
        $second_schema = $another_model->getModel();

        self::assertSame(
            '2026-12-23 10:34:12.000000',
            $second_schema['fields']['created_at']['default']
        );

        $another_model->applyDefaultsForTest();

        self::assertSame(
            '2026-12-23 10:34:12.000000',
            $another_model->created_at
        );

        $this->config->setOrmTimestampPrecision(0);

        self::assertStringContainsString(
            "`created_at` DATETIME DEFAULT '2026-12-23 10:34:12'",
            $another_model->toSQL()
        );

        self::assertSame(
            '2026-12-23 10:34:12.000',
            $first_schema['fields']['created_at']['default']
        );
    }

    /**
     * Verify invalid literal defaults are rejected when resolved.
     *
     * @param string $operation Operation requiring the default value.
     *
     * @return void
     */
    #[DataProvider('defaultOperationProvider')]
    public function testInvalidDefaultIsRejected(
        string $operation
    ): void {
        $model = new TimestampInvalidDefaultModel();

        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage(
            "DATETIME field 'scheduled_at'"
        );

        try {
            $model->$operation();
        } finally {
            self::assertCount(
                0,
                $this->pdo->queries
            );
        }
    }

    /**
     * Provide operations that resolve literal DATETIME defaults.
     *
     * @return array<string, array{string}> Operations.
     */
    public static function defaultOperationProvider(): array {
        return [
            'metadata' => ['getModel'],
            'SQL generation' => ['toSQL'],
            'persistence' => ['save']
        ];
    }

    /**
     * Verify that effective schema cache entries cannot be modified by
     * consumers of model metadata.
     *
     * @return void
     */
    public function testEffectiveSchemaCacheIsIsolated(): void {
        $this->config->setOrmTimestampPrecision(3);

        $model = new TimestampLiteralDefaultModel();

        $first = $model->getModel();

        $first['fields']['created_at']['timestamp_precision'] = 6;
        $first['fields']['scheduled_at']['default'] = 'modified';

        $second = $model->getModel();

        self::assertSame(
            3,
            $second['fields']['created_at']['timestamp_precision']
        );

        self::assertSame(
            '2026-12-23 10:34:12.100',
            $second['fields']['scheduled_at']['default']
        );

        $this->config->setOrmTimestampPrecision(6);

        $third = $model->getModel();

        self::assertSame(
            6,
            $third['fields']['created_at']['timestamp_precision']
        );

        self::assertSame(
            '2026-12-23 10:34:12.000000',
            $third['fields']['created_at']['default']
        );

        $this->config->setOrmTimestampPrecision(3);

        self::assertSame(
            $second,
            $model->getModel()
        );
    }

    /**
     * Verify that changing the active timezone invalidates effective
     * metadata containing timezone-sensitive literal defaults.
     *
     * @return void
     */
    public function testEffectiveSchemaCacheRespectsTimezone(): void {
        $previous_timezone = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');

            $model = new TimestampTimezoneDefaultModel();

            $schema = $model->getModel();

            self::assertSame(
                '2026-03-29 02:30:00.123',
                $schema['fields']['scheduled_at']['default']
            );

            date_default_timezone_set('Europe/Madrid');

            try {
                $model->getModel();

                self::fail(
                    'A nonexistent local timestamp was expected to be rejected.'
                );
            } catch (UnexpectedValueException $e) {
                self::assertStringContainsString(
                    "DATETIME field 'scheduled_at'",
                    $e->getMessage()
                );
            }

            date_default_timezone_set('UTC');

            self::assertSame(
                $schema,
                $model->getModel()
            );
        } finally {
            date_default_timezone_set($previous_timezone);
        }
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use ReflectionMethod;
use RuntimeException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromDBTimestampPrecisionTest extends TestCase {
    private TemporaryProject $project;
    private OConfig $config;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    /**
     * Prepare an isolated model generation environment.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $this->project = new TemporaryProject();

        $this->config = new OConfig(
            $this->project->getBasePath()
        );

        $this->config->setOrmTimestampPrecision(3);

        $this->config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $this->config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];
    }

    /**
     * Restore the original environment.
     *
     * @return void
     */
    protected function tearDown(): void {
        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Build synthetic MariaDB column metadata.
     *
     * @param string $name Column name.
     * @param string $type MariaDB data type.
     * @param mixed $precision Raw datetime precision.
     * @param string|null $default Raw column default.
     * @param bool $nullable Whether the column accepts null.
     *
     * @return array<string, mixed> Column metadata.
     */
    private function column(
        string $name,
        string $type,
        mixed $precision = null,
        ?string $default = null,
        bool $nullable = true
    ): array {
        return [
            'COLUMN_NAME' => $name,
            'COLUMN_COMMENT' => '',
            'COLUMN_DEFAULT' => $default,
            'IS_NULLABLE' => $nullable ? 'YES' : 'NO',
            'DATA_TYPE' => $type,
            'COLUMN_TYPE' => $type,
            'CHARACTER_MAXIMUM_LENGTH' => null,
            'NUMERIC_PRECISION' => null,
            'NUMERIC_SCALE' => null,
            'DATETIME_PRECISION' => $precision,
            'GENERATION_EXPRESSION' => ''
        ];
    }

    /**
     * Read synthetic column metadata through the actual task.
     *
     * @param list<array<string, mixed>> $rows Database metadata.
     *
     * @return list<array<string, mixed>> Model fields.
     */
    private function readColumns(array $rows): array {
        $this->pdo->next_rows = $rows;

        $task = new GenerateModelFromDBTask();

        $method = new ReflectionMethod(
            $task,
            'getColumns'
        );

        $result = $method->invoke(
            $task,
            'generated_db_timestamp_precision_for_test'
        );

        self::assertIsArray($result);

        return $result;
    }

    /**
     * Apply primary key information through the actual task.
     *
     * @param list<array<string, mixed>> $fields Model fields.
     * @param string $name Primary key column name.
     * @param string $extra Column EXTRA metadata.
     *
     * @return array<string, mixed> Model definition.
     */
    private function applyPrimaryKey(
        array $fields,
        string $name,
        string $extra = ''
    ): array {
        $this->pdo->next_rows = [
            [
                'COLUMN_NAME' => $name,
                'EXTRA' => $extra
            ]
        ];

        $task = new GenerateModelFromDBTask();

        $method = new ReflectionMethod(
            $task,
            'getPK'
        );

        $result = $method->invoke(
            $task,
            [
                'name' => 'generated_db_timestamp_precision_for_test',
                'fields' => $fields
            ]
        );

        self::assertIsArray($result);

        return $result;
    }

    /**
     * Verify metadata, PHP generation and SQL generation with
     * different physical datetime precisions.
     *
     * @return void
     */
    public function testGeneratedModelPreservesTimestampPrecision(): void {
        $fields = $this->readColumns([
            $this->column(
                'id',
                'int',
                nullable: false
            ),
            $this->column(
                'occurred_at',
                'datetime',
                6,
                "'2026-12-23 10:34:12.123456'"
            ),
            $this->column(
                'legacy_at',
                'datetime',
                '0'
            ),
            $this->column(
                'received_at',
                'datetime',
                '3',
                'CURRENT_TIMESTAMP(3)',
                false
            ),
            $this->column(
                'created_at',
                'datetime',
                0,
                nullable: false
            ),
            $this->column(
                'updated_at',
                'datetime',
                6,
                nullable: false
            ),
            $this->column(
                'deleted_at',
                'datetime',
                3
            )
        ]);

        self::assertStringContainsString(
            'DATETIME_PRECISION',
            $this->pdo->lastSql()
        );

        $by_name = array_column(
            $fields,
            null,
            'name'
        );

        self::assertSame(
            6,
            $by_name['occurred_at']['timestamp_precision']
        );

        self::assertSame(
            0,
            $by_name['legacy_at']['timestamp_precision']
        );

        self::assertSame(
            OField::CURRENT_TIMESTAMP,
            $by_name['received_at']['default']
        );

        self::assertSame(
            'OCreatedAt',
            $by_name['created_at']['decorator']
        );

        self::assertSame(
            0,
            $by_name['created_at']['timestamp_precision']
        );

        self::assertSame(
            'OUpdatedAt',
            $by_name['updated_at']['decorator']
        );

        self::assertSame(
            6,
            $by_name['updated_at']['timestamp_precision']
        );

        self::assertSame(
            'ODeletedAt',
            $by_name['deleted_at']['decorator']
        );

        self::assertSame(
            3,
            $by_name['deleted_at']['timestamp_precision']
        );

        $definition = $this->applyPrimaryKey(
            $fields,
            'id',
            'auto_increment'
        );

        $path = $this->project->getPath(
            'GeneratedDbTimestampPrecisionForTest.php'
        );

        self::assertSame(
            'ok',
            OBuild::addModelClass([
                'table_name' => 'GeneratedDbTimestampPrecisionForTest',
                'class_file' => $path,
                'fields' => $definition['fields'],
                'refs' => []
            ])
        );

        self::assertFileExists($path);

        require_once $path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\'
            . 'GeneratedDbTimestampPrecisionForTest';

        $model = new $class_name();

        $expected_precisions = [
            'occurred_at' => 6,
            'legacy_at' => 0,
            'received_at' => 3,
            'created_at' => 0,
            'updated_at' => 6,
            'deleted_at' => 3
        ];

        foreach ([0, 3, 6] as $global_precision) {
            $this->config->setOrmTimestampPrecision(
                $global_precision
            );

            $schema = $model->getModel();

            foreach ($expected_precisions as $name => $precision) {
                self::assertSame(
                    $precision,
                    $schema['fields'][$name]['timestamp_precision'],
                    "Unexpected precision for {$name}."
                );
            }

            $sql = $model->toSQL();

            self::assertStringContainsString(
                "`occurred_at` DATETIME(6) DEFAULT '2026-12-23 10:34:12.123456'",
                $sql
            );

            self::assertStringContainsString(
                '`received_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)',
                $sql
            );

            self::assertStringNotContainsString(
                '`created_at` DATETIME(',
                $sql
            );

            self::assertStringContainsString(
                '`updated_at` DATETIME(6)',
                $sql
            );

            self::assertStringContainsString(
                '`deleted_at` DATETIME(3)',
                $sql
            );
        }
    }

    /**
     * Verify that invalid column precisions are rejected.
     *
     * @param mixed $precision Raw invalid metadata.
     *
     * @return void
     */
    #[DataProvider('invalidPrecisionProvider')]
    public function testRejectsInvalidTimestampPrecision(
        mixed $precision
    ): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'does not define a valid timestamp precision'
        );

        $this->readColumns([
            $this->column(
                'occurred_at',
                'datetime',
                $precision
            )
        ]);
    }

    /**
     * Provide invalid MariaDB precision metadata.
     *
     * @return array<string, array{mixed}> Invalid values.
     */
    public static function invalidPrecisionProvider(): array {
        return [
            'missing' => [null],
            'negative' => [-1],
            'too large' => [7],
            'float' => [3.0],
            'decimal string' => ['3.0'],
            'boolean' => [true],
            'invalid string' => ['invalid']
        ];
    }

    /**
     * Verify dynamic defaults with incompatible precision are rejected.
     *
     * @param string $default Raw default expression.
     * @param int $precision Physical column precision.
     *
     * @return void
     */
    #[DataProvider('incompatibleDefaultProvider')]
    public function testRejectsIncompatibleDefaultPrecision(
        string $default,
        int $precision
    ): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'CURRENT_TIMESTAMP default'
        );

        $this->readColumns([
            $this->column(
                'received_at',
                'datetime',
                $precision,
                $default
            )
        ]);
    }

    /**
     * Provide mismatched column and default precisions.
     *
     * @return array<string, array{string, int}>
     */
    public static function incompatibleDefaultProvider(): array {
        return [
            'seconds on milliseconds' => ['CURRENT_TIMESTAMP()', 3],
            'milliseconds on microseconds' => ['CURRENT_TIMESTAMP(3)', 6],
            'microseconds on milliseconds' => ['CURRENT_TIMESTAMP(6)', 3],
            'milliseconds on seconds' => ['CURRENT_TIMESTAMP(3)', 0]
        ];
    }

    /**
     * Verify explicit zero precision in CURRENT_TIMESTAMP.
     *
     * @return void
     */
    public function testExplicitZeroPrecisionDefault(): void {
        $fields = $this->readColumns([
            $this->column(
                'received_at',
                'datetime',
                0,
                'CURRENT_TIMESTAMP(0)'
            )
        ]);

        self::assertSame(
            OField::CURRENT_TIMESTAMP,
            $fields[0]['default']
        );

        self::assertSame(
            0,
            $fields[0]['timestamp_precision']
        );
    }

    /**
     * Verify automatic timestamps require DATETIME columns.
     *
     * @return void
     */
    public function testRejectsNonDateTimeAutomaticTimestamp(): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'must use the DATETIME database type'
        );

        $this->readColumns([
            $this->column(
                'created_at',
                'int'
            )
        ]);
    }

    /**
     * Verify legacy DATETIME primary keys remain compatible.
     *
     * @return void
     */
    public function testLegacyDateTimePrimaryKey(): void {
        $fields = $this->readColumns([
            $this->column(
                'event_at',
                'datetime',
                0,
                nullable: false
            )
        ]);

        $definition = $this->applyPrimaryKey(
            $fields,
            'event_at'
        );

        $field = $definition['fields'][0];

        self::assertSame('OPK', $field['decorator']);
        self::assertSame('OField::DATETIME', $field['type']);
        self::assertFalse($field['incr']);

        self::assertArrayNotHasKey(
            'timestamp_precision',
            $field
        );
    }

    /**
     * Verify unsupported fractional DATETIME primary keys are rejected.
     *
     * @return void
     */
    public function testRejectsFractionalDateTimePrimaryKey(): void {
        $fields = $this->readColumns([
            $this->column(
                'event_at',
                'datetime',
                6,
                nullable: false
            )
        ]);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'cannot be used as a primary key'
        );

        $this->applyPrimaryKey(
            $fields,
            'event_at'
        );
    }
}

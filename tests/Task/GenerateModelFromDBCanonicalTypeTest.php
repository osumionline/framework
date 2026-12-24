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

final class GenerateModelFromDBCanonicalTypeTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists(
            'core',
            $GLOBALS
        );

        $this->previous_core = $GLOBALS['core'] ?? null;

        $this->project = new TemporaryProject();

        $config = new OConfig(
            $this->project->getBasePath()
        );

        $config->setOrmTimestampPrecision(0);

        $config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];
    }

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
     * @return array<string, mixed>
     */
    private function column(
        string $name,
        string $data_type,
        string $column_type,
        ?int $maximum_length = null,
        ?string $default = null,
        bool $nullable = true,
        ?int $datetime_precision = null
    ): array {
        return [
            'COLUMN_NAME' => $name,
            'COLUMN_COMMENT' => '',
            'COLUMN_DEFAULT' => $default,
            'IS_NULLABLE' => $nullable ? 'YES' : 'NO',
            'DATA_TYPE' => $data_type,
            'COLUMN_TYPE' => $column_type,
            'CHARACTER_MAXIMUM_LENGTH' => $maximum_length,
            'NUMERIC_PRECISION' => null,
            'NUMERIC_SCALE' => null,
            'DATETIME_PRECISION' => $datetime_precision,
            'GENERATION_EXPRESSION' => ''
        ];
    }

    /**
     * Read synthetic column metadata through the actual task.
     *
     * @param list<array<string, mixed>> $rows Database metadata.
     *
     * @return list<array<string, mixed>>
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
            'generated_db_canonical_for_test'
        );

        self::assertIsArray($result);

        return $result;
    }

    /**
     * Apply synthetic primary key metadata.
     *
     * @param list<array<string, mixed>> $fields Model fields.
     * @param list<array{COLUMN_NAME: string, EXTRA: string}> $keys
     *        Primary key metadata.
     *
     * @return array<string, mixed>
     */
    private function applyPrimaryKeys(
        array $fields,
        array $keys
    ): array {
        $this->pdo->next_rows = $keys;

        $task = new GenerateModelFromDBTask();

        $method = new ReflectionMethod(
            $task,
            'getPK'
        );

        $result = $method->invoke(
            $task,
            [
                'name' => 'generated_db_canonical_for_test',
                'fields' => $fields
            ]
        );

        self::assertIsArray($result);

        return $result;
    }

    /**
     * @return array<string, array{
     *     string,
     *     string,
     *     string,
     *     string,
     *     bool,
     *     ?int
     * }>
     */
    public static function canonicalPrimaryKeyProvider(): array {
        return [
            'TINYINT' => [
                'Tinyint',
                'tinyint',
                'tinyint(4)',
                OField::TINYINT,
                true,
                null
            ],
            'TINYINT with boolean display width' => [
                'TinyintWidthOne',
                'tinyint',
                'tinyint(1)',
                OField::TINYINT,
                true,
                null
            ],
            'SMALLINT' => [
                'Smallint',
                'smallint',
                'smallint(6)',
                OField::SMALLINT,
                true,
                null
            ],
            'MEDIUMINT' => [
                'Mediumint',
                'mediumint',
                'mediumint(9)',
                OField::MEDIUMINT,
                true,
                null
            ],
            'INT' => [
                'Int',
                'int',
                'int(11)',
                OField::INT,
                true,
                null
            ],
            'BIGINT' => [
                'Bigint',
                'bigint',
                'bigint(20)',
                OField::BIGINT,
                true,
                null
            ],
            'VARCHAR' => [
                'Varchar',
                'varchar',
                'varchar(36)',
                OField::VARCHAR,
                false,
                36
            ]
        ];
    }

    /**
     * Verify complete metadata, PHP and SQL round-trip with
     * canonical primary keys and regular fields.
     */
    #[DataProvider('canonicalPrimaryKeyProvider')]
    public function testCanonicalModelRoundTrip(
        string $suffix,
        string $data_type,
        string $column_type,
        string $expected_type,
        bool $incremental,
        ?int $maximum_length
    ): void {
        if (
            $expected_type === OField::BIGINT &&
            PHP_INT_SIZE < 8
        ) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $fields = $this->readColumns([
            $this->column(
                'id',
                $data_type,
                $column_type,
                maximum_length: $maximum_length,
                nullable: false
            ),
            $this->column(
                'tiny',
                'tinyint',
                'tinyint(4)',
                default: '-128'
            ),
            $this->column(
                'small',
                'smallint',
                'smallint(6)',
                default: '32767'
            ),
            $this->column(
                'medium',
                'mediumint',
                'mediumint(9)',
                default: '8388607'
            ),
            $this->column(
                'quantity',
                'int',
                'int(11)',
                default: '-2147483648'
            ),
            $this->column(
                'label',
                'varchar',
                'varchar(100)',
                maximum_length: 100,
                default: "'O''Reilly'",
                nullable: false
            ),
            $this->column(
                'active',
                'tinyint',
                'tinyint(1)',
                default: '0',
                nullable: false
            ),
            $this->column(
                'created_at',
                'datetime',
                'datetime',
                datetime_precision: 0
            ),
            $this->column(
                'updated_at',
                'datetime',
                'datetime',
                datetime_precision: 0
            )
        ]);

        $definition = $this->applyPrimaryKeys(
            $fields,
            [
                [
                    'COLUMN_NAME' => 'id',
                    'EXTRA' => $incremental
                        ? 'auto_increment'
                        : ''
                ]
            ]
        );

        $by_name = array_column(
            $definition['fields'],
            null,
            'name'
        );

        self::assertSame(
            'OPK',
            $by_name['id']['decorator']
        );

        self::assertSame(
            'OField::' . $expected_type,
            $by_name['id']['type']
        );

        self::assertSame(
            $incremental,
            $by_name['id']['incr']
        );

        self::assertFalse(
            $by_name['id']['nullable']
        );

        self::assertSame(
            $expected_type === OField::VARCHAR
                ? 'string'
                : 'int',
            $by_name['id']['attribute_type']
        );

        self::assertSame(
            'OField::TINYINT',
            $by_name['tiny']['type']
        );

        self::assertSame(
            'OField::SMALLINT',
            $by_name['small']['type']
        );

        self::assertSame(
            'OField::MEDIUMINT',
            $by_name['medium']['type']
        );

        self::assertSame(
            'OField::INT',
            $by_name['quantity']['type']
        );

        self::assertSame(
            'OField::VARCHAR',
            $by_name['label']['type']
        );

        self::assertSame(
            'OField::BOOL',
            $by_name['active']['type']
        );

        $short_class_name =
            'GeneratedDbCanonical' . $suffix . 'ForTest';

        $path = $this->project->getPath(
            $short_class_name . '.php'
        );

        self::assertSame(
            'ok',
            OBuild::addModelClass([
                'table_name' => $short_class_name,
                'class_file' => $path,
                'fields' => $definition['fields'],
                'refs' => []
            ])
        );

        self::assertFileExists($path);

        $content = file_get_contents($path);

        self::assertIsString($content);

        self::assertStringNotContainsString(
            'type: OField::NUMBER',
            $content
        );

        self::assertStringNotContainsString(
            'type: OField::TEXT,',
            $content
        );

        require_once $path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\'
            . $short_class_name;

        $model = new $class_name();

        $schema = $model->getModel()['fields'];

        self::assertSame(
            $expected_type,
            $schema['id']['type']
        );

        self::assertSame(
            -128,
            $schema['tiny']['default']
        );

        self::assertSame(
            32767,
            $schema['small']['default']
        );

        self::assertSame(
            8388607,
            $schema['medium']['default']
        );

        self::assertSame(
            -2147483647 - 1,
            $schema['quantity']['default']
        );

        self::assertSame(
            "O'Reilly",
            $schema['label']['default']
        );

        self::assertFalse(
            $schema['active']['default']
        );

        $key_sql_type = $expected_type === OField::VARCHAR
            ? "VARCHAR({$maximum_length}) COLLATE utf8mb4_unicode_ci"
            : $expected_type;

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`id` ' . $key_sql_type . ' NOT NULL'
                . ($incremental ? ' AUTO_INCREMENT' : ''),
            $sql
        );

        foreach (
            [
                '`tiny` TINYINT DEFAULT -128',
                '`small` SMALLINT DEFAULT 32767',
                '`medium` MEDIUMINT DEFAULT 8388607',
                '`quantity` INT DEFAULT -2147483648',
                "`label` VARCHAR(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'O''Reilly'",
                '`active` TINYINT(1) NOT NULL DEFAULT 0',
                'PRIMARY KEY (`id`)'
            ] as $expected_sql
        ) {
            self::assertStringContainsString(
                $expected_sql,
                $sql
            );
        }

        if (!$incremental) {
            self::assertStringNotContainsString(
                'AUTO_INCREMENT',
                $sql
            );
        }
    }

    /**
     * Verify that composite primary keys retain their original types.
     */
    public function testCompositePrimaryKeyTypesArePreserved(): void {
        $fields = $this->readColumns([
            $this->column(
                'tenant_id',
                'smallint',
                'smallint(6)',
                nullable: false
            ),
            $this->column(
                'code',
                'varchar',
                'varchar(36)',
                maximum_length: 36,
                nullable: false
            )
        ]);

        $definition = $this->applyPrimaryKeys(
            $fields,
            [
                [
                    'COLUMN_NAME' => 'tenant_id',
                    'EXTRA' => ''
                ],
                [
                    'COLUMN_NAME' => 'code',
                    'EXTRA' => ''
                ]
            ]
        );

        $by_name = array_column(
            $definition['fields'],
            null,
            'name'
        );

        self::assertSame(
            'OPK',
            $by_name['tenant_id']['decorator']
        );

        self::assertSame(
            'OField::SMALLINT',
            $by_name['tenant_id']['type']
        );

        self::assertFalse(
            $by_name['tenant_id']['incr']
        );

        self::assertSame(
            'OPK',
            $by_name['code']['decorator']
        );

        self::assertSame(
            'OField::VARCHAR',
            $by_name['code']['type']
        );

        self::assertSame(
            36,
            $by_name['code']['max']
        );

        self::assertFalse(
            $by_name['code']['incr']
        );
    }

    /**
     * Verify rejection of unsupported auto-increment definitions.
     */
    public function testRejectsAutoIncrementVarchar(): void {
        $fields = $this->readColumns([
            $this->column(
                'id',
                'varchar',
                'varchar(36)',
                maximum_length: 36,
                nullable: false
            )
        ]);

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'must use an integer ORM field type'
        );

        $this->applyPrimaryKeys(
            $fields,
            [
                [
                    'COLUMN_NAME' => 'id',
                    'EXTRA' => 'auto_increment'
                ]
            ]
        );
    }
}

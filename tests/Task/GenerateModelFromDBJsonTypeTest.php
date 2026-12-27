<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromDBJsonTypeTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $config = new OConfig($this->project->getBasePath());

        $config->setOrmTimestampPrecision(0);

        $config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'db_container' => new SqlContractConnectionContainer($this->pdo)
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
     * Create an introspection task for the synthetic database.
     */
    private function createTask(): GenerateModelFromDBTask {
        $task = new GenerateModelFromDBTask();

        $db_name = new ReflectionProperty($task, 'db_name');

        $db_name->setValue($task, 'test_db');

        return $task;
    }

    /**
     * Build synthetic MariaDB JSON column metadata.
     *
     * @return array<string, mixed>
     */
    private function column(
        string $name,
        ?string $default = null,
        bool $nullable = true,
        string $charset = 'utf8mb4',
        string $collation = 'utf8mb4_bin',
        int|string|null $has_json_valid_check = 1
    ): array {
        return [
            'COLUMN_NAME' => $name,
            'COLUMN_COMMENT' => '',
            'COLUMN_DEFAULT_HEX' => $default === null
                ? null
                : strtoupper(bin2hex($default)),
            'COLUMN_DEFAULT_CHARSET' => 'utf8mb3',
            'IS_NULLABLE' => $nullable ? 'YES' : 'NO',
            'DATA_TYPE' => 'longtext',
            'COLUMN_TYPE' => 'longtext',
            'CHARACTER_MAXIMUM_LENGTH' => '4294967295',
            'CHARACTER_SET_NAME' => $charset,
            'COLLATION_NAME' => $collation,
            'NUMERIC_PRECISION' => null,
            'NUMERIC_SCALE' => null,
            'DATETIME_PRECISION' => null,
            'GENERATION_EXPRESSION' => '',
            'HAS_JSON_VALID_CHECK' => $has_json_valid_check
        ];
    }

    /**
     * Read synthetic column metadata through the actual task.
     *
     * @param list<array<string, mixed>> $rows Column metadata.
     *
     * @return list<array<string, mixed>>
     */
    private function readColumns(array $rows): array {
        $this->pdo->next_rows = $rows;

        $task = $this->createTask();

        $method = new ReflectionMethod($task, 'getColumns');

        $result = $method->invoke($task, 'json_records');

        self::assertIsArray($result);

        return $result;
    }

    /**
     * @return array<string, array{
     *     string,
     *     string,
     *     int|string|null,
     *     string
     * }>
     */
    public static function jsonDetectionProvider(): array {
        return [
            'native JSON' => [
                'utf8mb4',
                'utf8mb4_bin',
                1,
                'OField::JSON'
            ],
            'equivalent column check' => [
                'utf8mb4',
                'utf8mb4_bin',
                1,
                'OField::JSON'
            ],
            'equivalent table check' => [
                'utf8mb4',
                'utf8mb4_bin',
                '1',
                'OField::JSON'
            ],
            'ordinary LONGTEXT' => [
                'utf8mb4',
                'utf8mb4_unicode_ci',
                0,
                'OField::LONGTEXT'
            ],
            'binary LONGTEXT without check' => [
                'utf8mb4',
                'utf8mb4_bin',
                '0',
                'OField::LONGTEXT'
            ],
            'compound check' => [
                'utf8mb4',
                'utf8mb4_bin',
                0,
                'OField::LONGTEXT'
            ],
            'nonbinary JSON check' => [
                'utf8mb4',
                'utf8mb4_unicode_ci',
                1,
                'OField::LONGTEXT'
            ],
            'different character set' => [
                'utf8mb3',
                'utf8mb3_bin',
                1,
                'OField::LONGTEXT'
            ],
            'unavailable check metadata' => [
                'utf8mb4',
                'utf8mb4_bin',
                null,
                'OField::LONGTEXT'
            ]
        ];
    }

    #[DataProvider('jsonDetectionProvider')]
    public function testJsonDetectionRequiresPhysicalSignature(
        string $charset,
        string $collation,
        int|string|null $has_json_valid_check,
        string $expected_type
    ): void {
        $fields = $this->readColumns([
            $this->column(
                'payload',
                charset: $charset,
                collation: $collation,
                has_json_valid_check: $has_json_valid_check
            )
        ]);

        self::assertCount(1, $fields);
        self::assertSame($expected_type, $fields[0]['type']);
        self::assertSame('string', $fields[0]['attribute_type']);
        self::assertArrayNotHasKey('max', $fields[0]);

        self::assertCount(1, $this->pdo->queries);

        $sql = $this->pdo->lastSql();

        self::assertStringContainsString(
            'INFORMATION_SCHEMA.`CHECK_CONSTRAINTS`',
            $sql
        );

        self::assertStringContainsString(
            'cc.`CONSTRAINT_SCHEMA` = c.`TABLE_SCHEMA`',
            $sql
        );

        self::assertStringContainsString(
            'cc.`TABLE_NAME` = c.`TABLE_NAME`',
            $sql
        );

        self::assertStringContainsString(
            'CAST(cc.`CHECK_CLAUSE` AS BINARY)',
            $sql
        );

        self::assertStringContainsString(
            'AS `HAS_JSON_VALID_CHECK`',
            $sql
        );
    }

    /**
     * Verify compatibility with metadata that does not contain
     * JSON detection information.
     */
    public function testMissingJsonMetadataPreservesLongtext(): void {
        $column = $this->column('payload');

        unset(
            $column['CHARACTER_SET_NAME'],
            $column['COLLATION_NAME'],
            $column['HAS_JSON_VALID_CHECK']
        );

        $fields = $this->readColumns([$column]);

        self::assertSame('OField::LONGTEXT', $fields[0]['type']);
    }

    /**
     * Verify that a JSON check does not change the type of
     * another textual column.
     */
    public function testJsonCheckDoesNotConvertMediumtext(): void {
        $column = $this->column('payload');

        $column['DATA_TYPE'] = 'mediumtext';
        $column['COLUMN_TYPE'] = 'mediumtext';

        $fields = $this->readColumns([$column]);

        self::assertSame('OField::MEDIUMTEXT', $fields[0]['type']);
    }

    /**
     * Verify metadata-to-PHP-to-SQL generation without decoding
     * or re-encoding JSON documents.
     */
    public function testJsonModelRoundTrip(): void {
        $unicode_default =
            '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}';

        $escaped_default = '{"line":"\n\t","path":"C:\\\\tmp"}';

        $escaped_hex = strtoupper(bin2hex($escaped_default));

        $duplicate_keys = '{"value":1,"value":2}';

        $fields = $this->readColumns([
            $this->column('payload', 'NULL'),
            $this->column('json_null_value', "'null'", false),
            $this->column(
                'unicode_value',
                "'" . $unicode_default . "'",
                false
            ),
            $this->column(
                'escaped_value',
                "convert(unhex('{$escaped_hex}') using utf8mb4)",
                false
            ),
            $this->column(
                'duplicate_keys',
                "'" . $duplicate_keys . "'"
            ),
            $this->column('numeric_value', "'18446744073709551615'"),
            $this->column('literal_string', "'\"NULL\"'")
        ]);

        $by_name = array_column($fields, null, 'name');

        self::assertArrayNotHasKey('default', $by_name['payload']);

        self::assertSame(
            'null',
            $by_name['json_null_value']['default']
        );

        self::assertSame(
            $unicode_default,
            $by_name['unicode_value']['default']
        );

        self::assertSame(
            $escaped_default,
            $by_name['escaped_value']['default']
        );

        $short_class_name = 'GeneratedDbJsonContractForTest';

        $path = $this->project->getPath($short_class_name . '.php');

        self::assertSame(
            'ok',
            OBuild::addModelClass([
                'table_name' => $short_class_name,
                'class_file' => $path,
                'fields' => [
                    [
                        'name' => 'id',
                        'decorator' => 'OPK'
                    ],
                    [
                        'name' => 'created_at',
                        'decorator' => 'OCreatedAt'
                    ],
                    [
                        'name' => 'updated_at',
                        'decorator' => 'OUpdatedAt'
                    ],
                    ...$fields
                ],
                'refs' => []
            ])
        );

        self::assertFileExists($path);

        $source = file_get_contents($path);

        self::assertIsString($source);

        require_once $path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

        $model = new $class_name();

        self::assertInstanceOf(OModel::class, $model);

        $schema = $model->getModel()['fields'];

        $defaults = [
            'payload' => null,
            'json_null_value' => 'null',
            'unicode_value' => $unicode_default,
            'escaped_value' => $escaped_default,
            'duplicate_keys' => $duplicate_keys,
            'numeric_value' => '18446744073709551615',
            'literal_string' => '"NULL"'
        ];

        foreach ($defaults as $name => $default) {
            self::assertStringContainsString(
                'public ?string $' . $name . ';',
                $source
            );

            self::assertSame(OField::JSON, $schema[$name]['type']);

            self::assertSame($default, $schema[$name]['default']);

            self::assertSame(
                OTextType::getMaximumByteLength(OField::LONGTEXT),
                $schema[$name]['max']
            );
        }

        self::assertTrue($schema['payload']['nullable']);
        self::assertFalse($schema['json_null_value']['nullable']);

        $sql = $model->toSQL();

        self::assertStringContainsString(
            "`json_null_value` JSON NOT NULL DEFAULT 'null'",
            $sql
        );

        self::assertStringContainsString(
            "`unicode_value` JSON NOT NULL DEFAULT '{$unicode_default}'",
            $sql
        );

        self::assertStringContainsString(
            "`escaped_value` JSON NOT NULL DEFAULT " .
                "(CONVERT(UNHEX('{$escaped_hex}') USING utf8mb4))",
            $sql
        );

        self::assertStringNotContainsString(
            '`payload` JSON DEFAULT',
            $sql
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidDefaultProvider(): array {
        return [
            'empty document' => [
                "''",
                'must contain valid JSON'
            ],
            'invalid document' => [
                "'{invalid}'",
                'must contain valid JSON'
            ],
            'quoted uppercase null' => [
                "'NULL'",
                'must contain valid JSON'
            ],
            'arbitrary expression' => [
                'json_object()',
                'cannot be represented as an ORM default value'
            ],
            'invalid encoded document' => [
                "convert(unhex('7B') using utf8mb4)",
                'must contain valid JSON'
            ]
        ];
    }

    #[DataProvider('invalidDefaultProvider')]
    public function testInvalidJsonDefaultsAreRejected(
        string $metadata,
        string $message
    ): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage($message);

        $this->readColumns([
            $this->column('payload', $metadata)
        ]);
    }

    public function testJsonPrimaryKeyIsRejected(): void {
        $fields = $this->readColumns([
            $this->column('payload', nullable: false)
        ]);

        $this->pdo->next_rows = [
            [
                'COLUMN_NAME' => 'payload',
                'EXTRA' => ''
            ]
        ];

        $task = $this->createTask();

        $method = new ReflectionMethod($task, 'getPK');

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            "Primary key field 'payload' cannot use OField::JSON"
        );

        $method->invoke($task, [
            'name' => 'json_records',
            'fields' => $fields
        ]);
    }

    public function testJsonForeignKeyIsRejected(): void {
        $fields = $this->readColumns([
            $this->column('payload')
        ]);

        $this->pdo->next_rows = [
            [
                'TABLE_NAME' => 'json_records',
                'COLUMN_NAME' => 'payload',
                'REFERENCED_TABLE_NAME' => 'parent_records',
                'REFERENCED_COLUMN_NAME' => 'id'
            ]
        ];

        $task = $this->createTask();

        $method = new ReflectionMethod($task, 'getRefs');

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            "Foreign key field 'payload' cannot use OField::JSON"
        );

        $method->invoke($task, [
            [
                'name' => 'json_records',
                'fields' => $fields
            ]
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function jsonDefaultRecoveryProvider(): array {
        return [
            'single replacement character' => [
                '{"name":"é?"}',
                '{"name":"é🚀"}'
            ],
            'four replacement characters' => [
                '{"name":"é????"}',
                '{"name":"é🚀"}'
            ],
            'native metadata probe' => [
                '{"name":"é????","id":18446744073709551615,"amount":12.3400}',
                '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}'
            ],
            'multiple supplementary characters' => [
                '{"value":"????????"}',
                '{"value":"🚀🌌"}'
            ],
            'literal question marks' => [
                '{"value":"????"}',
                '{"value":"????"}'
            ],
            'mixed literal and replaced characters' => [
                '{"value":"A?????B"}',
                '{"value":"A?🚀B"}'
            ]
        ];
    }

    #[DataProvider('jsonDefaultRecoveryProvider')]
    public function testAmbiguousJsonDefaultsAreRecovered(
        string $metadata,
        string $expected
    ): void {
        $task = $this->createTask();

        $this->pdo->next_rows = [
            [
                'default_hex' => strtoupper(bin2hex($expected))
            ]
        ];

        $method = new ReflectionMethod(
            $task,
            'recoverTextualColumnDefault'
        );

        self::assertSame(
            $expected,
            $method->invoke(
                $task,
                'json_records',
                'payload',
                OField::JSON,
                $metadata,
                'utf8mb3'
            )
        );

        self::assertCount(1, $this->pdo->queries);

        $sql = $this->pdo->lastSql();

        self::assertStringContainsString(
            'DEFAULT(t.`payload`)',
            $sql
        );

        self::assertStringContainsString(
            'LEFT JOIN `test_db`.`json_records` AS t ON 1 = 0',
            $sql
        );
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function unrecoverableDefaultProvider(): array {
        return [
            'missing row' => [[]],
            'missing default' => [[['default_hex' => null]]],
            'missing metadata' => [[['unexpected' => '41']]],
            'invalid hexadecimal' => [[['default_hex' => 'XYZ']]],
            'different document' => [
                [
                    [
                        'default_hex' => strtoupper(
                            bin2hex('{"value":"different"}')
                        )
                    ]
                ]
            ],
            'unrelated supplementary characters' => [
                [
                    [
                        'default_hex' => strtoupper(
                            bin2hex('{"other":"🚀"}')
                        )
                    ]
                ]
            ]
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows Native result rows.
     */
    #[DataProvider('unrecoverableDefaultProvider')]
    public function testUnsafeJsonDefaultRecoveryIsRejected(
        array $rows
    ): void {
        $task = $this->createTask();

        $this->pdo->next_rows = $rows;

        $method = new ReflectionMethod(
            $task,
            'recoverTextualColumnDefault'
        );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            "Cannot safely recover textual default for 'json_records.payload'"
        );

        $method->invoke(
            $task,
            'json_records',
            'payload',
            OField::JSON,
            '{"value":"????"}',
            'utf8mb3'
        );
    }

    public function testCompleteUtf8DefaultRequiresNoRecovery(): void {
        $default = '{"value":"🚀?"}';

        $column = $this->column(
            'payload',
            "'" . $default . "'"
        );

        $column['COLUMN_DEFAULT_CHARSET'] = 'utf8mb4';

        $fields = $this->readColumns([$column]);

        self::assertSame($default, $fields[0]['default']);

        self::assertCount(1, $this->pdo->queries);
    }

    public function testEncodedDefaultRequiresNoRecovery(): void {
        $default = '{"value":"🚀?"}';

        $hex = strtoupper(bin2hex($default));

        $fields = $this->readColumns([
            $this->column(
                'payload',
                "convert(unhex('{$hex}') using utf8mb4)"
            )
        ]);

        self::assertSame($default, $fields[0]['default']);

        self::assertCount(1, $this->pdo->queries);
    }
}

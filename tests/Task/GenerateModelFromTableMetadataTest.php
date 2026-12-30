<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Task\GenerateModelFromTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromTableMetadataTest extends TestCase {
    private TemporaryProject $project;
    private bool $had_core;
    private mixed $previous_core;

    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $config = new OConfig($this->project->getBasePath());

        $config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $model_path = $config->getDir('app_model');

        if (!mkdir($model_path, 0755, true) && !is_dir($model_path)) {
            throw new \RuntimeException(
                'Could not create temporary model directory.'
            );
        }

        $translate = new OTranslate();

        $translate->setTranslation(
            'TASK_GENERATE_MODEL_FROM_OK',
            'Generated %s in %s'
        );

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'translate' => $translate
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
     * @return list<array<string, mixed>>
     */
    private function baseFields(string $comment = ''): array {
        return [
            [
                'name' => 'id',
                'decorator' => 'OPK',
                'comment' => '0'
            ],
            [
                'name' => 'label',
                'decorator' => 'OField',
                'attribute_type' => 'string',
                'type' => 'OField::VARCHAR',
                'max' => 100,
                'comment' => $comment
            ],
            [
                'name' => 'created_at',
                'decorator' => 'OCreatedAt',
                'comment' => 'Creation timestamp'
            ],
            [
                'name' => 'updated_at',
                'decorator' => 'OUpdatedAt',
                'comment' => 'Update timestamp'
            ]
        ];
    }

    /**
     * Generate models from a complete JSON document.
     *
     * @param list<array<string, mixed>> $models Model definitions.
     */
    private function runGenerator(array $models): void {
        $content = json_encode(
            ['model' => $models],
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
        );

        $path = $this->project->getPath('model.json');

        self::assertNotFalse(
            file_put_contents($path, $content, LOCK_EX)
        );

        $buffer_level = ob_get_level();

        self::assertTrue(ob_start());

        try {
            $task = new GenerateModelFromTask();

            $task->run([
                'file' => 'model.json'
            ]);
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Load a generated model after converting its file to CRLF.
     *
     * This verifies that generated comments are independent of
     * the source file line endings.
     */
    private function loadGeneratedModel(string $class_name): OModel {
        $path = $this->project->getPath(
            'src/Model/' . $class_name . '.php'
        );

        self::assertFileExists($path);

        $source = file_get_contents($path);

        self::assertIsString($source);

        $source = str_replace("\r\n", "\n", $source);
        $source = str_replace("\n", "\r\n", $source);

        self::assertNotFalse(
            file_put_contents($path, $source, LOCK_EX)
        );

        require_once $path;

        $qualified_class =
            'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

        $model = $qualified_class::create();

        self::assertInstanceOf(OModel::class, $model);

        return $model;
    }

    /**
     * @return array<string, array{bool, string, string}>
     */
    public static function generationModes(): array {
        return [
            'JSON generator' => [
                false,
                'schema_metadata_json_record',
                'SchemaMetadataJsonRecord'
            ],
            'direct builder' => [
                true,
                'schema_metadata_direct_record',
                'SchemaMetadataDirectRecord'
            ]
        ];
    }

    #[DataProvider('generationModes')]
    public function testTableMetadataRoundTrip(
        bool $direct,
        string $model_name,
        string $class_name
    ): void {
        $table_name = 'Contract__Records';

        $table_comment =
            "Iñigo's table — \$42 {{fields}}\nline2\tend\r";

        $column_comment =
            "Label {{table_attribute}} — O'Brien";

        $table = [
            'name' => $table_name,
            'comment' => $table_comment
        ];

        $fields = $this->baseFields($column_comment);

        $path = $this->project->getPath(
            'src/Model/' . $class_name . '.php'
        );

        if ($direct) {
            self::assertSame(
                'ok',
                OBuild::addModelClass([
                    'table_name' => $class_name,
                    'table' => $table,
                    'class_file' => $path,
                    'fields' => $fields,
                    'refs' => []
                ])
            );
        } else {
            $this->runGenerator([
                [
                    'name' => $model_name,
                    'table' => $table,
                    'fields' => $fields
                ]
            ]);
        }

        self::assertFileExists($path);

        $source = file_get_contents($path);

        self::assertIsString($source);

        self::assertStringContainsString(
            'use Osumi\\OsumiFramework\\ORM\\OTable;',
            $source
        );

        self::assertStringContainsString('#[OTable(', $source);

        self::assertStringContainsString(
            "name: 'Contract__Records'",
            $source
        );

        $model = $this->loadGeneratedModel($class_name);

        $schema = $model->getModel();

        self::assertSame(
            $table_name,
            $schema['table_name']
        );

        self::assertSame(
            $table_comment,
            $schema['table_comment']
        );

        self::assertSame(
            $column_comment,
            $schema['fields']['label']['comment']
        );

        self::assertSame(
            '0',
            $schema['fields']['id']['comment']
        );

        self::assertSame(
            'Creation timestamp',
            $schema['fields']['created_at']['comment']
        );

        self::assertSame(
            'Update timestamp',
            $schema['fields']['updated_at']['comment']
        );

        $sql = $model->toSQL();

        self::assertStringContainsString(
            'CREATE TABLE `Contract__Records`',
            $sql
        );

        self::assertStringContainsString(
            "COMMENT 'Label {{table_attribute}} — O''Brien'",
            $sql
        );

        self::assertStringContainsString(
            "COMMENT '0'",
            $sql
        );

        self::assertStringEndsWith(
            "COMMENT='" .
                str_replace("'", "''", $table_comment) .
                "';",
            $sql
        );
    }

    public function testLegacyJsonDefinitionsRemainCompatible(): void {
        $this->runGenerator([
            [
                'name' => 'SchemaMetadataLegacyRecord',
                'fields' => $this->baseFields()
            ],
            [
                'name' => 'schema_metadata_empty_record',
                'table' => [],
                'fields' => $this->baseFields()
            ]
        ]);

        foreach (
            [
                'SchemaMetadataLegacyRecord' =>
                'schema_metadata_legacy_record',
                'SchemaMetadataEmptyRecord' =>
                'schema_metadata_empty_record'
            ] as $class_name => $table_name
        ) {
            $path = $this->project->getPath(
                'src/Model/' . $class_name . '.php'
            );

            $source = file_get_contents($path);

            self::assertIsString($source);

            self::assertStringNotContainsString('OTable', $source);

            $model = $this->loadGeneratedModel($class_name);

            self::assertSame(
                $table_name,
                $model->getModel()['table_name']
            );

            self::assertSame(
                '',
                $model->getModel()['table_comment']
            );
        }
    }

    public function testCommentOnlyTableMetadata(): void {
        $this->runGenerator([
            [
                'name' => 'schema_metadata_comment_only_record',
                'table' => [
                    'name' => null,
                    'comment' => '0'
                ],
                'fields' => $this->baseFields()
            ]
        ]);

        $model = $this->loadGeneratedModel(
            'SchemaMetadataCommentOnlyRecord'
        );

        $schema = $model->getModel();

        self::assertSame(
            'schema_metadata_comment_only_record',
            $schema['table_name']
        );

        self::assertSame('0', $schema['table_comment']);

        self::assertStringEndsWith(
            "COMMENT='0';",
            $model->toSQL()
        );
    }

    public function testUnsupportedSqlCommentsArePreservedInPhp(): void {
        $table_comment =
            "é🚀\r\nC:\\tmp\\file\t\$value\0end";

        $column_comment =
            "Column\r\nwith \\ and 🚀";

        $this->runGenerator([
            [
                'name' => 'schema_metadata_external_record',
                'table' => [
                    'name' => 'external_records',
                    'comment' => $table_comment
                ],
                'fields' => $this->baseFields($column_comment)
            ]
        ]);

        $model = $this->loadGeneratedModel(
            'SchemaMetadataExternalRecord'
        );

        $schema = $model->getModel();

        self::assertSame(
            $table_comment,
            $schema['table_comment']
        );

        self::assertSame(
            $column_comment,
            $schema['fields']['label']['comment']
        );

        $this->expectException(LogicException::class);

        $model->toSQL();
    }

    public function testDirectBuilderPreservesNonUtf8Metadata(): void {
        $comment = "\xC3\x28";

        $class_name = 'SchemaMetadataBinaryCommentRecord';

        $path = $this->project->getPath(
            'src/Model/' . $class_name . '.php'
        );

        self::assertSame(
            'ok',
            OBuild::addModelClass([
                'table_name' => $class_name,
                'table' => ['comment' => $comment],
                'class_file' => $path,
                'fields' => $this->baseFields($comment),
                'refs' => []
            ])
        );

        $source = file_get_contents($path);

        self::assertIsString($source);

        self::assertSame(1, preg_match('//u', $source));

        $model = $this->loadGeneratedModel($class_name);

        $schema = $model->getModel();

        self::assertSame(
            $comment,
            $schema['table_comment']
        );

        self::assertSame(
            $comment,
            $schema['fields']['label']['comment']
        );

        $this->expectException(LogicException::class);

        $model->toSQL();
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidTableMetadata(): array {
        return [
            'null metadata' => [
                null,
                'must be an array'
            ],
            'string metadata' => [
                'customers',
                'must be an array'
            ],
            'list metadata' => [
                ['customers'],
                'unsupported property'
            ],
            'unknown property' => [
                ['collation' => 'utf8mb4_bin'],
                'unsupported property'
            ],
            'empty name' => [
                ['name' => ''],
                'must be a valid identifier or null'
            ],
            'integer name' => [
                ['name' => 42],
                'must be a valid identifier or null'
            ],
            'unsafe identifier' => [
                ['name' => 'table`name'],
                'must be a valid identifier or null'
            ],
            'trailing newline' => [
                ['name' => "customers\n"],
                'must be a valid identifier or null'
            ],
            'null comment' => [
                ['comment' => null],
                'must be a string'
            ],
            'integer comment' => [
                ['comment' => 42],
                'must be a string'
            ]
        ];
    }

    #[DataProvider('invalidTableMetadata')]
    public function testInvalidJsonMetadataPreventsPartialGeneration(
        mixed $table,
        string $message
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            $this->runGenerator([
                [
                    'name' => 'schema_metadata_valid_first_record',
                    'fields' => $this->baseFields()
                ],
                [
                    'name' => 'schema_metadata_invalid_record',
                    'table' => $table,
                    'fields' => $this->baseFields()
                ]
            ]);
        } finally {
            self::assertFileDoesNotExist(
                $this->project->getPath(
                    'src/Model/SchemaMetadataValidFirstRecord.php'
                )
            );

            self::assertFileDoesNotExist(
                $this->project->getPath(
                    'src/Model/SchemaMetadataInvalidRecord.php'
                )
            );
        }
    }

    #[DataProvider('invalidTableMetadata')]
    public function testDirectBuilderRejectsInvalidMetadata(
        mixed $table,
        string $message
    ): void {
        $path = $this->project->getPath(
            'src/Model/SchemaMetadataInvalidDirectRecord.php'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        try {
            OBuild::addModelClass([
                'table_name' => 'SchemaMetadataInvalidDirectRecord',
                'table' => $table,
                'class_file' => $path,
                'fields' => $this->baseFields(),
                'refs' => []
            ]);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testDirectBuilderRejectsInvalidColumnComment(): void {
        $fields = $this->baseFields();

        $fields[0]['comment'] = 42;

        $path = $this->project->getPath(
            'src/Model/SchemaMetadataInvalidColumnRecord.php'
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Field 'id' property 'comment' must be a string."
        );

        try {
            OBuild::addModelClass([
                'table_name' => 'SchemaMetadataInvalidColumnRecord',
                'class_file' => $path,
                'fields' => $fields,
                'refs' => []
            ]);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }
}

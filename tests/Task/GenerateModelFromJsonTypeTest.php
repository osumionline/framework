<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use InvalidArgumentException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\Task\GenerateModelFromTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\Tools\OPipeFunctions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromJsonTypeTest extends TestCase {
    private TemporaryProject $project;
    private bool $had_core;
    private mixed $previous_core;

    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $config = new OConfig(
            $this->project->getBasePath()
        );

        $config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $model_path = $config->getDir('app_model');

        if (
            !mkdir($model_path, 0755, true) &&
            !is_dir($model_path)
        ) {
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
    private function baseFields(): array {
        return [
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
            ]
        ];
    }

    /**
     * @param list<array<string, mixed>> $models Model definitions.
     */
    private function runGenerator(array $models): void {
        $content = json_encode(
            ['model' => $models],
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_UNICODE |
                JSON_THROW_ON_ERROR
        );

        $path = $this->project->getPath('model.json');

        self::assertNotFalse(
            file_put_contents($path, $content, LOCK_EX)
        );

        $buffer_level = ob_get_level();

        self::assertTrue(ob_start());

        try {
            (new GenerateModelFromTask())->run([
                'file' => 'model.json'
            ]);
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Verify lossless JSON model generation and metadata.
     */
    public function testJsonModelRoundTrip(): void {
        $complex_default =
            " \r\n\t" .
            '{"name":"O\'Brien 🚀",' .
            '"id":18446744073709551615,' .
            '"amount":12.3400,' .
            '"path":"C:\\\\tmp",' .
            '"token":"$payload",' .
            '"line":"\n"}' .
            "\r\n";

        $defaults = [
            'payload' => $complex_default,
            'json_null' => 'null',
            'sql_null' => null,
            'empty_object' => '{}',
            'empty_array' => '[]',
            'numeric_document' => '18446744073709551615'
        ];

        $fields = $this->baseFields();

        foreach ($defaults as $name => $default) {
            $fields[] = [
                'name' => $name,
                'decorator' => 'OField',
                'type' => 'OField::JSON',
                'attribute_type' => 'string',
                'nullable' => $name !== 'json_null',
                'default' => $default,
                'max' => 1
            ];
        }

        $this->runGenerator([
            [
                'name' => 'generated_json_contract_for_test',
                'fields' => $fields,
                'refs' => []
            ]
        ]);

        $class_name = 'GeneratedJsonContractForTest';

        $path = $this->project->getPath(
            'src/Model/' . $class_name . '.php'
        );

        self::assertFileExists($path);

        $source = file_get_contents($path);

        self::assertIsString($source);

        self::assertStringNotContainsString(
            'max: 1',
            $source
        );

        self::assertStringContainsString(
            '\r\n\t',
            $source
        );

        self::assertStringContainsString(
            '\$payload',
            $source
        );

        foreach ($defaults as $name => $default) {
            self::assertStringContainsString(
                'public ?string $' . $name . ';',
                $source
            );
        }

        require_once $path;

        $qualified_class =
            'Osumi\\OsumiFramework\\App\\Model\\' .
            $class_name;

        $model = new $qualified_class();

        self::assertInstanceOf(OModel::class, $model);

        $schema = $model->getModel()['fields'];

        foreach ($defaults as $name => $default) {
            self::assertSame(
                OField::JSON,
                $schema[$name]['type']
            );

            self::assertSame(
                $default,
                $schema[$name]['default']
            );

            self::assertSame(
                OTextType::getMaximumByteLength(
                    OField::LONGTEXT
                ),
                $schema[$name]['max']
            );
        }

        self::assertFalse(
            $schema['json_null']['nullable']
        );

        self::assertTrue(
            $schema['sql_null']['nullable']
        );

        $sql = $model->toSQL();

        $hex = strtoupper(bin2hex($complex_default));

        self::assertStringContainsString(
            "`payload` JSON DEFAULT " .
                "(CONVERT(UNHEX('{$hex}') USING utf8mb4))",
            $sql
        );

        self::assertStringContainsString(
            "`json_null` JSON NOT NULL DEFAULT 'null'",
            $sql
        );

        self::assertStringContainsString(
            "`empty_object` JSON DEFAULT '{}'",
            $sql
        );

        self::assertStringContainsString(
            "`empty_array` JSON DEFAULT '[]'",
            $sql
        );

        self::assertStringContainsString(
            "`numeric_document` JSON DEFAULT '18446744073709551615'",
            $sql
        );

        self::assertStringNotContainsString(
            '`sql_null` JSON DEFAULT',
            $sql
        );

        $hydrated = $qualified_class::from([
            'id' => 7,
            ...$defaults
        ]);

        foreach ($defaults as $name => $default) {
            self::assertSame(
                $default,
                $hydrated->get($name)
            );
        }

        $this->assertGeneratedComponent(
            $model,
            $class_name
        );

        $encoded = OPipeFunctions::getStringPlainValue(
            $complex_default
        );

        self::assertSame(
            $complex_default,
            json_decode(
                $encoded,
                true,
                512,
                JSON_THROW_ON_ERROR
            )
        );
    }

    /**
     * Verify the generated JSON component expressions.
     */
    private function assertGeneratedComponent(
        OModel $model,
        string $class_name
    ): void {
        $components = $this->project->getPath(
            'src/Component/Model/'
        );

        $model_name_lower = strtolower($class_name);

        $component_folder =
            $components . '/' . $class_name . '/';

        $template_file =
            $class_name . 'Template.php';

        self::assertSame(
            'ok',
            OBuild::addModelComponent([
                'model_name' => $class_name,
                'model_name_lower' => $model_name_lower,
                'model_path_namespace' => $class_name,
                'model_class' => $model::class,
                'model' => $model->getModel(),
                'list_name' => $class_name . 'ListComponent',
                'list_folder' =>
                $components . '/' . $class_name . 'List/',
                'list_file' => $class_name . 'ListComponent.php',
                'list_template_file' =>
                $class_name . 'ListTemplate.php',
                'component_folder' => $component_folder,
                'component_file' => $class_name . 'Component.php',
                'component_template_file' => $template_file
            ])
        );

        $template = file_get_contents(
            $component_folder . $template_file
        );

        self::assertIsString($template);

        self::assertStringContainsString(
            '"payload": {{ ' .
                $model_name_lower .
                '.payload | plain }}',
            $template
        );

        self::assertStringNotContainsString(
            '.payload | string',
            $template
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidDefinitionProvider(): array {
        $field = [
            'name' => 'invalid',
            'decorator' => 'OField',
            'type' => 'OField::JSON',
            'attribute_type' => 'string'
        ];

        return [
            'incompatible property' => [
                [...$field, 'attribute_type' => 'int'],
                'incompatible with PHP attribute type'
            ],
            'invalid document' => [
                [...$field, 'default' => '{"value":'],
                'must contain valid JSON'
            ],
            'empty document' => [
                [...$field, 'default' => ''],
                'must contain valid JSON'
            ],
            'numeric default' => [
                [...$field, 'default' => 123],
                'default value must be a string'
            ],
            'boolean default' => [
                [...$field, 'default' => true],
                'default value must be a string'
            ],
            'array default' => [
                [...$field, 'default' => [1, 2]],
                'default value'
            ],
            'object default' => [
                [...$field, 'default' => ['a' => 1]],
                'default value'
            ],
            'primary key' => [
                [
                    ...$field,
                    'decorator' => 'OPK',
                    'incr' => false
                ],
                'Primary key field'
            ],
            'foreign key' => [
                [...$field, 'ref' => 'other_table.id'],
                'Foreign key field'
            ],
            'unsigned' => [
                [...$field, 'unsigned' => true],
                'does not support UNSIGNED'
            ],
            'precision' => [
                [...$field, 'precision' => 10],
                'Precision and scale can only be defined'
            ],
            'timestamp precision' => [
                [...$field, 'timestamp_precision' => 3],
                'Timestamp precision can only be defined'
            ],
            'invalid maximum' => [
                [...$field, 'max' => 0],
                'must be a positive integer'
            ],
            'dynamic default' => [
                [...$field, 'default' => OField::CURRENT_TIMESTAMP],
                'CURRENT_TIMESTAMP default can only be used'
            ]
        ];
    }

    /**
     * Reject invalid definitions before generating any files.
     *
     * @param array<string, mixed> $invalid_field
     */
    #[DataProvider('invalidDefinitionProvider')]
    public function testInvalidDefinitionsAreRejected(
        array $invalid_field,
        string $message
    ): void {
        $base_fields = $this->baseFields();

        $invalid_fields = [
            ...$base_fields,
            $invalid_field
        ];

        try {
            $this->runGenerator([
                [
                    'name' => 'valid_json_document_first',
                    'fields' => $base_fields,
                    'refs' => []
                ],
                [
                    'name' => 'invalid_json_document_second',
                    'fields' => $invalid_fields,
                    'refs' => []
                ]
            ]);

            self::fail(
                'Invalid JSON field definition was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                $message,
                $exception->getMessage()
            );
        }

        self::assertFileDoesNotExist(
            $this->project->getPath(
                'src/Model/ValidJsonDocumentFirst.php'
            )
        );

        self::assertFileDoesNotExist(
            $this->project->getPath(
                'src/Model/InvalidJsonDocumentSecond.php'
            )
        );

        $direct_path = $this->project->getPath(
            'src/Model/InvalidDirectJsonModel.php'
        );

        try {
            OBuild::addModelClass([
                'table_name' => 'InvalidDirectJsonModel',
                'class_file' => $direct_path,
                'fields' => $invalid_fields,
                'refs' => []
            ]);

            self::fail(
                'Invalid direct JSON definition was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                $message,
                $exception->getMessage()
            );
        }

        self::assertFileDoesNotExist($direct_path);
    }

    /**
     * Reject invalid UTF-8 through direct builder calls.
     */
    public function testDirectBuilderRejectsInvalidUtf8(): void {
        $path = $this->project->getPath(
            'src/Model/InvalidJsonEncoding.php'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'must contain valid JSON'
        );

        try {
            OBuild::addModelClass([
                'table_name' => 'InvalidJsonEncoding',
                'class_file' => $path,
                'fields' => [
                    ...$this->baseFields(),
                    [
                        'name' => 'payload',
                        'decorator' => 'OField',
                        'type' => 'OField::JSON',
                        'attribute_type' => 'string',
                        'default' => "\"\xC3\x28\""
                    ]
                ],
                'refs' => []
            ]);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }
}

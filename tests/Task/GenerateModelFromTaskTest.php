<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\Task\GenerateModelFromTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromTaskTest extends TestCase {
    private TemporaryProject $project;
    private bool $core_existed = false;
    private mixed $previous_core = null;

    /**
     * Prepare an isolated model generation environment.
     *
     * @return void
     *
     * @throws \RuntimeException If the model directory cannot be created.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();

        $this->core_existed = array_key_exists(
            'core',
            $GLOBALS
        );

        $this->previous_core = $GLOBALS['core']
            ?? null;

        $config = new OConfig(
            $this->project->getBasePath()
        );

        $model_path = $config->getDir(
            'app_model'
        );

        if (
            !mkdir(
                $model_path,
                0755,
                true
            ) &&
            !is_dir($model_path)
        ) {
            throw new \RuntimeException(
                "Could not create test model directory '{$model_path}'."
            );
        }

        $config->setDir(
            'ofw_template',
            dirname(
                __DIR__,
                2
            )
                . '/src/Assets/template/'
        );

        $translate = new OTranslate();

        $translate->setTranslation(
            'TASK_GENERATE_MODEL_FROM_OK',
            'Generated %s in %s'
        );

        $core = new \stdClass();
        $core->config = $config;
        $core->translate = $translate;

        $GLOBALS['core'] = $core;
    }

    /**
     * Restore global state and remove temporary files.
     *
     * @return void
     */
    protected function tearDown(): void {
        if ($this->core_existed) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset(
                $GLOBALS['core']
            );
        }

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Write a model definition file.
     *
     * @param array<string, mixed> $definition Model definition.
     *
     * @return string Relative file path.
     *
     * @throws \JsonException If the definition cannot be encoded.
     * @throws \RuntimeException If the file cannot be written.
     */
    private function writeDefinition(
        array $definition
    ): string {
        $relative_path = 'model.json';

        $content = json_encode(
            $definition,
            JSON_PRETTY_PRINT |
                JSON_UNESCAPED_SLASHES |
                JSON_PRESERVE_ZERO_FRACTION |
                JSON_THROW_ON_ERROR
        );

        $path = $this->project->getPath(
            $relative_path
        );

        if (
            file_put_contents(
                $path,
                $content,
                LOCK_EX
            ) === false
        ) {
            throw new \RuntimeException(
                "Could not write model definition '{$path}'."
            );
        }

        return $relative_path;
    }

    /**
     * Run the generator while capturing CLI output.
     *
     * @param string $relative_path Model definition file.
     *
     * @return string Captured task output.
     *
     * @throws \RuntimeException If output buffering cannot be used.
     */
    private function runGenerator(
        string $relative_path
    ): string {
        $buffer_level = ob_get_level();

        if (!ob_start()) {
            throw new \RuntimeException(
                'Could not start generator test output buffer.'
            );
        }

        try {
            $task = new GenerateModelFromTask();

            $task->run(
                [
                    'file' => $relative_path
                ]
            );

            $output = ob_get_contents();

            if ($output === false) {
                throw new \RuntimeException(
                    'Could not read generator test output.'
                );
            }

            return $output;
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Test generation of textual primary keys and deleted-at fields.
     *
     * @return void
     *
     * @throws \RuntimeException If the generated model cannot be read.
     */
    public function testGeneratesStrictModelDefinition(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'users',
                        'fields' => [
                            [
                                'name' => 'code',
                                'decorator' => 'OPK',
                                'attribute_type' => 'string',
                                'type' => 'OField::TEXT',
                                'incr' => false,
                                'nullable' => false,
                                'max' => 36
                            ],
                            [
                                'name' => 'name',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::TEXT',
                                'nullable' => false,
                                'default' => 'Anonymous',
                                'max' => 100
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ],
                            [
                                'name' => 'deleted_at',
                                'decorator' => 'ODeletedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->runGenerator(
            $file
        );

        $generated_path = $this->project->getPath(
            'src/Model/Users.php'
        );

        self::assertFileExists(
            $generated_path
        );

        $content = file_get_contents(
            $generated_path
        );

        if ($content === false) {
            throw new \RuntimeException(
                'Could not read generated model.'
            );
        }

        self::assertStringContainsString(
            '#[OPK(',
            $content
        );

        self::assertStringContainsString(
            'type: OField::TEXT',
            $content
        );

        self::assertStringContainsString(
            'incr: false',
            $content
        );

        self::assertStringContainsString(
            'max: 36',
            $content
        );

        self::assertStringContainsString(
            'public ?string $code;',
            $content
        );

        self::assertStringContainsString(
            '#[ODeletedAt(',
            $content
        );
    }

    /**
     * Test incompatible ORM and PHP field types.
     *
     * @return void
     */
    public function testRejectsIncompatibleFieldTypes(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'users',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'name',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::NUMBER'
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test that every model is validated before any output file is generated.
     *
     * @return void
     */
    public function testCompleteDocumentIsValidatedBeforeGeneration(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'first_table',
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
                            ]
                        ],
                        'refs' => []
                    ],
                    [
                        'name' => 'second_table',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'invalid',
                                'decorator' => 'OField',
                                'attribute_type' => 'array'
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        try {
            $this->runGenerator(
                $file
            );

            self::fail(
                'The invalid model document was expected to fail validation.'
            );
        } catch (\InvalidArgumentException) {
            self::assertFileDoesNotExist(
                $this->project->getPath(
                    'src/Model/FirstTable.php'
                )
            );
        }
    }

    /**
     * Test generation and SQL round-trip of a DECIMAL model field.
     *
     * @return void
     *
     * @throws \RuntimeException If the generated model cannot be read.
     */
    public function testGeneratesDecimalModelDefinition(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'generated_decimal_model_for_test',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'amount',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DECIMAL',
                                'nullable' => false,
                                'default' => '12,5',
                                'precision' => 12,
                                'scale' => 2
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->runGenerator(
            $file
        );

        $generated_path = $this->project->getPath(
            'src/Model/GeneratedDecimalModelForTest.php'
        );

        self::assertFileExists(
            $generated_path
        );

        $content = file_get_contents(
            $generated_path
        );

        if ($content === false) {
            throw new \RuntimeException(
                'Could not read generated DECIMAL model.'
            );
        }

        self::assertStringContainsString(
            'type: OField::DECIMAL',
            $content
        );

        self::assertStringContainsString(
            'precision: 12',
            $content
        );

        self::assertStringContainsString(
            'scale: 2',
            $content
        );

        self::assertStringContainsString(
            "default: '12,5'",
            $content
        );

        self::assertStringContainsString(
            'public ?string $amount;',
            $content
        );

        require_once $generated_path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\GeneratedDecimalModelForTest';

        $model = new $class_name();

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`amount` DECIMAL(12,2) NOT NULL DEFAULT 12.50',
            $sql
        );
    }

    /**
     * Test that DECIMAL fields require string PHP properties.
     *
     * @return void
     */
    public function testRejectsDecimalWithFloatAttributeType(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'invalid_decimal',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'amount',
                                'decorator' => 'OField',
                                'attribute_type' => 'float',
                                'type' => 'OField::DECIMAL'
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test that precision cannot be used by non-DECIMAL fields.
     *
     * @return void
     */
    public function testRejectsPrecisionOnNonDecimalField(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'invalid_precision',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'name',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::TEXT',
                                'precision' => 12
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test that DECIMAL cannot be used as a primary key.
     *
     * @return void
     */
    public function testRejectsDecimalPrimaryKeyDefinition(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'invalid_decimal_pk',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK',
                                'attribute_type' => 'string',
                                'type' => 'OField::DECIMAL',
                                'incr' => false
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->expectExceptionMessageIs(
            "Primary key field 'id' cannot use OField::DECIMAL."
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test that DECIMAL defaults must remain exact strings.
     *
     * @return void
     */
    public function testRejectsDecimalFloatDefault(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'invalid_decimal_default',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'amount',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DECIMAL',
                                'default' => 12.5
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->expectExceptionMessageIs(
            "DECIMAL field 'amount' default value must be a string."
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test that DECIMAL scale cannot exceed precision.
     *
     * @return void
     */
    public function testRejectsDecimalScaleGreaterThanPrecision(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'invalid_decimal_scale',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK'
                            ],
                            [
                                'name' => 'amount',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DECIMAL',
                                'precision' => 5,
                                'scale' => 6
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->runGenerator(
            $file
        );
    }

    /**
     * Test generation and SQL round-trip of DATE, DATETIME and BIGINT fields.
     *
     * @return void
     *
     * @throws \RuntimeException If the generated model cannot be read.
     */
    public function testGeneratesTemporalAndBigIntModelDefinition(): void {
        $file = $this->writeDefinition(
            [
                'model' => [
                    [
                        'name' => 'generated_temporal_bigint_model_for_test',
                        'fields' => [
                            [
                                'name' => 'id',
                                'decorator' => 'OPK',
                                'type' => 'OField::BIGINT',
                                'incr' => true,
                                'nullable' => false
                            ],
                            [
                                'name' => 'business_date',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DATE',
                                'nullable' => false
                            ],
                            [
                                'name' => 'processed_at',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DATETIME',
                                'nullable' => true
                            ],
                            [
                                'name' => 'created_at',
                                'decorator' => 'OCreatedAt'
                            ],
                            [
                                'name' => 'updated_at',
                                'decorator' => 'OUpdatedAt'
                            ],
                            [
                                'name' => 'joined_at',
                                'decorator' => 'OField',
                                'attribute_type' => 'string',
                                'type' => 'OField::DATETIME',
                                'nullable' => false,
                                'default' => OField::CURRENT_TIMESTAMP
                            ]
                        ],
                        'refs' => []
                    ]
                ]
            ]
        );

        $this->runGenerator(
            $file
        );

        $generated_path = $this->project->getPath(
            'src/Model/GeneratedTemporalBigintModelForTest.php'
        );

        self::assertFileExists(
            $generated_path
        );

        $content = file_get_contents(
            $generated_path
        );

        if ($content === false) {
            throw new \RuntimeException(
                'Could not read generated temporal/BIGINT model.'
            );
        }

        self::assertStringContainsString(
            'type: OField::BIGINT',
            $content
        );

        self::assertStringContainsString(
            'public ?int $id;',
            $content
        );

        self::assertStringContainsString(
            'type: OField::DATE',
            $content
        );

        self::assertStringContainsString(
            'public ?string $business_date;',
            $content
        );

        self::assertStringContainsString(
            'type: OField::DATETIME',
            $content
        );

        self::assertStringContainsString(
            'public ?string $processed_at;',
            $content
        );

        self::assertStringContainsString(
            'default: OField::CURRENT_TIMESTAMP',
            $content
        );

        require_once $generated_path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\GeneratedTemporalBigintModelForTest';

        $model = new $class_name();

        $sql = $model->toSQL();

        self::assertStringContainsString(
            '`id` BIGINT NOT NULL AUTO_INCREMENT',
            $sql
        );

        self::assertStringContainsString(
            '`business_date` DATE NOT NULL',
            $sql
        );

        self::assertStringContainsString(
            '`processed_at` DATETIME',
            $sql
        );

        self::assertStringContainsString(
            '`created_at` DATETIME',
            $sql
        );

        self::assertStringContainsString(
            '`updated_at` DATETIME',
            $sql
        );

        self::assertStringContainsString(
            '`joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            $sql
        );
    }

    /**
     * Verify generation of regular and automatic timestamps with
     * explicit, inherited and omitted precision definitions.
     *
     * @return void
     */
    public function testGeneratesTimestampPrecisionDefinition(): void {
        $file = $this->writeDefinition([
            'model' => [
                [
                    'name' => 'generated_json_timestamp_precision_for_test',
                    'fields' => [
                        [
                            'name' => 'id',
                            'decorator' => 'OPK'
                        ],
                        [
                            'name' => 'occurred_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME',
                            'timestamp_precision' => 6,
                            'default' => '2026-12-23 10:34:12.123456'
                        ],
                        [
                            'name' => 'processed_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME',
                            'timestamp_precision' => 3,
                            'default' => '2026-12-23 10:34:12.123000'
                        ],
                        [
                            'name' => 'received_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME',
                            'nullable' => false,
                            'timestamp_precision' => 3,
                            'default' => OField::CURRENT_TIMESTAMP
                        ],
                        [
                            'name' => 'legacy_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME',
                            'timestamp_precision' => 0
                        ],
                        [
                            'name' => 'explicit_null_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME',
                            'timestamp_precision' => null
                        ],
                        [
                            'name' => 'omitted_at',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DATETIME'
                        ],
                        [
                            'name' => 'created_at',
                            'decorator' => 'OCreatedAt',
                            'timestamp_precision' => 0
                        ],
                        [
                            'name' => 'updated_at',
                            'decorator' => 'OUpdatedAt',
                            'timestamp_precision' => null
                        ],
                        [
                            'name' => 'deleted_at',
                            'decorator' => 'ODeletedAt'
                        ],
                        [
                            'name' => 'amount',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'type' => 'OField::DECIMAL',
                            'precision' => 12,
                            'scale' => 4,
                            'default' => '12.3400'
                        ]
                    ],
                    'refs' => []
                ]
            ]
        ]);

        $this->runGenerator($file);

        $generated_path = $this->project->getPath(
            'src/Model/GeneratedJsonTimestampPrecisionForTest.php'
        );

        self::assertFileExists($generated_path);

        require_once $generated_path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\'
            . 'GeneratedJsonTimestampPrecisionForTest';

        $model = new $class_name();

        $config = $GLOBALS['core']->config;

        foreach (range(0, 6) as $global_precision) {
            $config->setOrmTimestampPrecision(
                $global_precision
            );

            $fields = $model->getModel()['fields'];

            $expected = [
                'occurred_at' => 6,
                'processed_at' => 3,
                'received_at' => 3,
                'legacy_at' => 0,
                'explicit_null_at' => 0,
                'omitted_at' => 0,
                'created_at' => 0,
                'updated_at' => $global_precision,
                'deleted_at' => $global_precision
            ];

            foreach ($expected as $name => $precision) {
                self::assertSame(
                    $precision,
                    $fields[$name]['timestamp_precision'],
                    "Unexpected timestamp precision for {$name}."
                );
            }

            self::assertSame(
                '2026-12-23 10:34:12.123456',
                $fields['occurred_at']['default']
            );

            self::assertSame(
                '2026-12-23 10:34:12.123',
                $fields['processed_at']['default']
            );

            self::assertSame(
                OField::CURRENT_TIMESTAMP,
                $fields['received_at']['default']
            );

            self::assertSame(12, $fields['amount']['precision']);
            self::assertSame(4, $fields['amount']['scale']);

            $sql = $model->toSQL();

            $automatic_type = $global_precision === 0
                ? 'DATETIME'
                : "DATETIME({$global_precision})";

            self::assertStringContainsString(
                "`occurred_at` DATETIME(6) DEFAULT '2026-12-23 10:34:12.123456'",
                $sql
            );

            self::assertStringContainsString(
                "`processed_at` DATETIME(3) DEFAULT '2026-12-23 10:34:12.123'",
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

            self::assertMatchesRegularExpression(
                '/`updated_at` '
                    . preg_quote($automatic_type, '/')
                    . '(?=[\s,])/',
                $sql
            );

            self::assertMatchesRegularExpression(
                '/`deleted_at` '
                    . preg_quote($automatic_type, '/')
                    . '(?=[\s,])/',
                $sql
            );

            self::assertStringContainsString(
                '`amount` DECIMAL(12,4)',
                $sql
            );
        }
    }

    /**
     * Verify that invalid timestamp definitions are rejected before
     * generating any model files.
     *
     * @param array<string, mixed> $invalid_field Invalid field definition.
     * @param string $expected_message Expected validation error fragment.
     *
     * @return void
     */
    #[DataProvider('invalidTimestampDefinitionProvider')]
    public function testRejectsInvalidTimestampDefinitions(
        array $invalid_field,
        string $expected_message
    ): void {
        $base_fields = [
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

        $file = $this->writeDefinition([
            'model' => [
                [
                    'name' => 'valid_timestamp_document_first',
                    'fields' => $base_fields,
                    'refs' => []
                ],
                [
                    'name' => 'invalid_timestamp_document_second',
                    'fields' => [
                        ...$base_fields,
                        $invalid_field
                    ],
                    'refs' => []
                ]
            ]
        ]);

        try {
            $this->runGenerator($file);

            self::fail(
                'Invalid timestamp definition was expected to be rejected.'
            );
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString(
                $expected_message,
                $e->getMessage()
            );

            self::assertFileDoesNotExist(
                $this->project->getPath(
                    'src/Model/ValidTimestampDocumentFirst.php'
                )
            );

            self::assertFileDoesNotExist(
                $this->project->getPath(
                    'src/Model/InvalidTimestampDocumentSecond.php'
                )
            );
        }
    }

    /**
     * Provide invalid timestamp precision and DATETIME default definitions.
     *
     * @return array<string, array{
     *     array<string, mixed>,
     *     string
     * }>
     */
    public static function invalidTimestampDefinitionProvider(): array {
        $datetime = [
            'name' => 'invalid',
            'decorator' => 'OField',
            'attribute_type' => 'string',
            'type' => 'OField::DATETIME'
        ];

        $precision_message =
            'timestamp_precision must be null or an integer between 0 and 6';

        $type_message =
            'Timestamp precision can only be defined for DATETIME';

        $default_message =
            'DATETIME default for field';

        $cases = [];

        foreach (
            [
                'negative' => -1,
                'too large' => 7,
                'numeric string' => '3',
                'float' => 3.0,
                'boolean' => true,
                'array' => [3]
            ] as $name => $precision
        ) {
            $cases['precision: ' . $name] = [
                [
                    ...$datetime,
                    'timestamp_precision' => $precision
                ],
                $precision_message
            ];
        }

        foreach (['OCreatedAt', 'OUpdatedAt', 'ODeletedAt'] as $decorator) {
            $cases['automatic precision: ' . $decorator] = [
                [
                    'name' => 'invalid',
                    'decorator' => $decorator,
                    'timestamp_precision' => 7
                ],
                $precision_message
            ];
        }

        foreach (
            [
                'OField::TEXT' => 'string',
                'OField::DATE' => 'string',
                'OField::DECIMAL' => 'string',
                'OField::NUMBER' => 'int'
            ] as $type => $attribute_type
        ) {
            $cases['unsupported type: ' . $type] = [
                [
                    'name' => 'invalid',
                    'decorator' => 'OField',
                    'attribute_type' => $attribute_type,
                    'type' => $type,
                    'timestamp_precision' => 3
                ],
                $type_message
            ];
        }

        $cases['null precision on non-DATETIME'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'attribute_type' => 'string',
                'type' => 'OField::TEXT',
                'timestamp_precision' => null
            ],
            $type_message
        ];

        $cases['precision on primary key'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OPK',
                'type' => 'OField::DATETIME',
                'incr' => false,
                'timestamp_precision' => 0
            ],
            "unsupported property 'timestamp_precision'"
        ];

        $invalid_defaults = [
            'fractional information loss' => [
                '2026-12-23 10:34:12.123456',
                3
            ],
            'fractional value at second precision' => [
                '2026-12-23 10:34:12.001',
                0
            ],
            'fractional value with null precision' => [
                '2026-12-23 10:34:12.001',
                null
            ],
            'excess fractional digits' => [
                '2026-12-23 10:34:12.1234560',
                6
            ],
            'invalid calendar date' => [
                '2026-02-30 10:34:12.123',
                3
            ],
            'invalid time' => [
                '2026-12-23 25:34:12.000',
                3
            ],
            'date without time' => [
                '2026-12-23',
                3
            ],
            'numeric default' => [
                123,
                3
            ],
            'boolean default' => [
                true,
                3
            ],
            'raw SQL expression' => [
                'CURRENT_TIMESTAMP(3)',
                3
            ]
        ];

        foreach ($invalid_defaults as $name => [$default, $precision]) {
            $cases['default: ' . $name] = [
                [
                    ...$datetime,
                    'timestamp_precision' => $precision,
                    'default' => $default
                ],
                $default_message
            ];
        }

        $cases['fractional default with omitted precision'] = [
            [
                ...$datetime,
                'default' => '2026-12-23 10:34:12.001'
            ],
            $default_message
        ];

        return $cases;
    }

    /**
     * Verify generation and SQL round-trip of canonical field types.
     */
    public function testGeneratesCanonicalFieldTypes(): void {
        $file = $this->writeDefinition([
            'model' => [
                [
                    'name' => 'generated_canonical_model_for_test',
                    'fields' => [
                        [
                            'name' => 'id',
                            'decorator' => 'OPK',
                            'type' => 'OField::INT'
                        ],
                        [
                            'name' => 'tiny',
                            'decorator' => 'OField',
                            'type' => 'OField::TINYINT',
                            'attribute_type' => 'int',
                            'default' => -128
                        ],
                        [
                            'name' => 'small',
                            'decorator' => 'OField',
                            'type' => 'OField::SMALLINT',
                            'attribute_type' => 'int',
                            'default' => '32767'
                        ],
                        [
                            'name' => 'medium',
                            'decorator' => 'OField',
                            'type' => 'OField::MEDIUMINT',
                            'attribute_type' => 'int',
                            'default' => 8388607
                        ],
                        [
                            'name' => 'quantity',
                            'decorator' => 'OField',
                            'type' => 'OField::INT',
                            'attribute_type' => 'int',
                            'default' => '-2147483648'
                        ],
                        [
                            'name' => 'label',
                            'decorator' => 'OField',
                            'type' => 'OField::VARCHAR',
                            'attribute_type' => 'string',
                            'max' => 100,
                            'nullable' => false,
                            'default' => 'Example'
                        ],
                        [
                            'name' => 'inferred_int',
                            'decorator' => 'OField',
                            'attribute_type' => 'int',
                            'default' => 2147483647
                        ],
                        [
                            'name' => 'inferred_text',
                            'decorator' => 'OField',
                            'attribute_type' => 'string',
                            'max' => 30
                        ],
                        [
                            'name' => 'legacy_number',
                            'decorator' => 'OField',
                            'type' => 'OField::NUMBER',
                            'attribute_type' => 'int'
                        ],
                        [
                            'name' => 'legacy_text',
                            'decorator' => 'OField',
                            'type' => 'OField::TEXT',
                            'attribute_type' => 'string',
                            'max' => 50
                        ],
                        [
                            'name' => 'created_at',
                            'decorator' => 'OCreatedAt'
                        ],
                        [
                            'name' => 'updated_at',
                            'decorator' => 'OUpdatedAt'
                        ]
                    ],
                    'refs' => []
                ]
            ]
        ]);

        $this->runGenerator($file);

        $generated_path = $this->project->getPath(
            'src/Model/GeneratedCanonicalModelForTest.php'
        );

        self::assertFileExists($generated_path);

        $content = file_get_contents($generated_path);

        self::assertIsString($content);

        foreach (
            [
                'TINYINT',
                'SMALLINT',
                'MEDIUMINT',
                'INT',
                'VARCHAR',
                'NUMBER',
                'TEXT'
            ] as $type
        ) {
            self::assertStringContainsString(
                'type: OField::' . $type,
                $content
            );
        }

        self::assertStringContainsString(
            'public ?int $quantity;',
            $content
        );

        self::assertStringContainsString(
            'public ?string $label;',
            $content
        );

        require_once $generated_path;

        $class_name =
            'Osumi\\OsumiFramework\\App\\Model\\GeneratedCanonicalModelForTest';

        $model = new $class_name();

        $fields = $model->getModel()['fields'];

        self::assertSame(
            OField::INT,
            $fields['inferred_int']['type']
        );

        self::assertSame(
            OField::VARCHAR,
            $fields['inferred_text']['type']
        );

        self::assertSame(
            -128,
            $fields['tiny']['default']
        );

        self::assertSame(
            32767,
            $fields['small']['default']
        );

        self::assertSame(
            8388607,
            $fields['medium']['default']
        );

        self::assertSame(
            -2147483647 - 1,
            $fields['quantity']['default']
        );

        $sql = $model->toSQL();

        foreach (
            [
                '`id` INT NOT NULL AUTO_INCREMENT',
                '`tiny` TINYINT DEFAULT -128',
                '`small` SMALLINT DEFAULT 32767',
                '`medium` MEDIUMINT DEFAULT 8388607',
                '`quantity` INT DEFAULT -2147483648',
                '`label` VARCHAR(100)',
                '`inferred_int` INT DEFAULT 2147483647',
                '`inferred_text` VARCHAR(30)',
                '`legacy_number` INT(11)',
                '`legacy_text` VARCHAR(50)'
            ] as $definition
        ) {
            self::assertStringContainsString(
                $definition,
                $sql
            );
        }
    }

    /**
     * @return array<string, array{?string, bool, string}>
     */
    public static function canonicalPrimaryKeyProvider(): array {
        return [
            'inferred INT' => [
                null,
                true,
                'int'
            ],
            'TINYINT' => [
                'OField::TINYINT',
                true,
                'int'
            ],
            'SMALLINT' => [
                'OField::SMALLINT',
                true,
                'int'
            ],
            'MEDIUMINT' => [
                'OField::MEDIUMINT',
                true,
                'int'
            ],
            'INT' => [
                'OField::INT',
                true,
                'int'
            ],
            'VARCHAR' => [
                'OField::VARCHAR',
                false,
                'string'
            ]
        ];
    }

    /**
     * Verify generation of canonical primary keys without an explicit
     * PHP attribute type.
     */
    #[DataProvider('canonicalPrimaryKeyProvider')]
    public function testGeneratesCanonicalPrimaryKeys(
        ?string $type,
        bool $incr,
        string $attribute_type
    ): void {
        $primary_key = [
            'name' => 'id',
            'decorator' => 'OPK',
            'incr' => $incr
        ];

        if ($type !== null) {
            $primary_key['type'] = $type;
        }

        if ($type === 'OField::VARCHAR') {
            $primary_key['max'] = 36;
        }

        $file = $this->writeDefinition([
            'model' => [
                [
                    'name' => 'canonical_primary_key_test',
                    'fields' => [
                        $primary_key,
                        [
                            'name' => 'created_at',
                            'decorator' => 'OCreatedAt'
                        ],
                        [
                            'name' => 'updated_at',
                            'decorator' => 'OUpdatedAt'
                        ]
                    ],
                    'refs' => []
                ]
            ]
        ]);

        $this->runGenerator($file);

        $generated_path = $this->project->getPath(
            'src/Model/CanonicalPrimaryKeyTest.php'
        );

        self::assertFileExists($generated_path);

        $content = file_get_contents($generated_path);

        self::assertIsString($content);

        self::assertStringContainsString(
            'public ?' . $attribute_type . ' $id;',
            $content
        );

        self::assertStringContainsString(
            'incr: ' . ($incr ? 'true' : 'false'),
            $content
        );

        if ($type !== null) {
            self::assertStringContainsString(
                'type: ' . $type,
                $content
            );
        } else {
            self::assertStringNotContainsString(
                'type: OField::',
                $content
            );
        }

        if ($type === 'OField::VARCHAR') {
            self::assertStringContainsString(
                'max: 36',
                $content
            );
        }
    }

    /**
     * Provide invalid canonical field definitions.
     *
     * @return array<string, array{
     *     array<string, mixed>,
     *     string
     * }>
     */
    public static function invalidCanonicalFieldProvider(): array {
        $cases = [];

        $integer_ranges = [
            'TINYINT' => [-129, 128],
            'SMALLINT' => [-32769, 32768],
            'MEDIUMINT' => [-8388609, 8388608],
            'INT' => ['-2147483649', '2147483648']
        ];

        foreach (
            $integer_ranges as $type => [$underflow, $overflow]
        ) {
            $field = [
                'name' => 'invalid',
                'decorator' => 'OField',
                'type' => 'OField::' . $type,
                'attribute_type' => 'int'
            ];

            foreach (
                [
                    'underflow' => $underflow,
                    'overflow' => $overflow,
                    'boolean' => true,
                    'float' => 1.5,
                    'integer as float' => 1.0,
                    'fractional string' => '1.5',
                    'scientific notation' => '1e3',
                    'empty string' => ''
                ] as $name => $default
            ) {
                $cases[$type . ' ' . $name] = [
                    [
                        ...$field,
                        'default' => $default
                    ],
                    'signed ' . $type . ' range'
                ];
            }

            $cases[$type . ' incompatible property'] = [
                [
                    ...$field,
                    'attribute_type' => 'string'
                ],
                'incompatible with PHP attribute type'
            ];
        }

        $cases['inferred INT overflow'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'attribute_type' => 'int',
                'default' => '2147483648'
            ],
            'signed INT range'
        ];

        $cases['inferred INT primary key overflow'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OPK',
                'incr' => false,
                'default' => '2147483648'
            ],
            'signed INT range'
        ];

        $cases['inferred INT incompatible primary key'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OPK',
                'attribute_type' => 'string'
            ],
            'incompatible with PHP attribute type'
        ];

        $cases['VARCHAR incompatible property'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'type' => 'OField::VARCHAR',
                'attribute_type' => 'int'
            ],
            'incompatible with PHP attribute type'
        ];

        $cases['VARCHAR invalid default'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'type' => 'OField::VARCHAR',
                'attribute_type' => 'string',
                'default' => 123
            ],
            'default value must be a string'
        ];

        $cases['inferred VARCHAR invalid default'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'attribute_type' => 'string',
                'default' => 123
            ],
            'default value must be a string'
        ];

        $cases['VARCHAR invalid length'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OField',
                'type' => 'OField::VARCHAR',
                'attribute_type' => 'string',
                'max' => 0
            ],
            'must be a positive integer'
        ];

        $cases['VARCHAR auto-increment'] = [
            [
                'name' => 'invalid',
                'decorator' => 'OPK',
                'type' => 'OField::VARCHAR',
                'incr' => true,
                'max' => 36
            ],
            'must use an integer ORM field type'
        ];

        return $cases;
    }

    /**
     * Verify rejection of invalid canonical definitions before
     * generating any model file.
     *
     * @param array<string, mixed> $invalid_field Invalid field definition.
     * @param string $expected_message Expected validation error.
     */
    #[DataProvider('invalidCanonicalFieldProvider')]
    public function testRejectsInvalidCanonicalDefinitions(
        array $invalid_field,
        string $expected_message
    ): void {
        $base_fields = [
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

        $file = $this->writeDefinition([
            'model' => [
                [
                    'name' => 'valid_canonical_document_first',
                    'fields' => $base_fields,
                    'refs' => []
                ],
                [
                    'name' => 'invalid_canonical_document_second',
                    'fields' => [
                        ...$base_fields,
                        $invalid_field
                    ],
                    'refs' => []
                ]
            ]
        ]);

        try {
            $this->runGenerator($file);

            self::fail(
                'Invalid canonical definition was expected to be rejected.'
            );
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                $expected_message,
                $exception->getMessage()
            );
        }

        self::assertFileDoesNotExist(
            $this->project->getPath(
                'src/Model/ValidCanonicalDocumentFirst.php'
            )
        );

        self::assertFileDoesNotExist(
            $this->project->getPath(
                'src/Model/InvalidCanonicalDocumentSecond.php'
            )
        );
    }
}

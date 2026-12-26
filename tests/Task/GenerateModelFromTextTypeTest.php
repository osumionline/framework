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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromTextTypeTest extends TestCase {
	private TemporaryProject $project;
	private bool $had_core;
	private mixed $previous_core;

	protected function setUp(): void {
		parent::setUp();

		$this->project = new TemporaryProject();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;

		$config = new OConfig($this->project->getBasePath());

		$config->setDir('ofw_template', dirname(__DIR__, 2) . '/src/Assets/template/');

		$model_path = $config->getDir('app_model');

		if (!mkdir($model_path, 0755, true) && !is_dir($model_path)) {
			throw new \RuntimeException('Could not create temporary model directory.');
		}

		$translate = new OTranslate();

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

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
	 * Generate models from an isolated JSON definition.
	 *
	 * @param list<array<string, mixed>> $models Model definitions.
	 *
	 * @return void
	 */
	private function runGenerator(array $models): void {
		$content = json_encode(
			['model' => $models],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);

		$path = $this->project->getPath('model.json');

		self::assertNotFalse(file_put_contents($path, $content, LOCK_EX));

		$buffer_level = ob_get_level();

		self::assertTrue(ob_start());

		try {
			new GenerateModelFromTask()->run([
				'file' => 'model.json'
			]);
		} finally {
			while (ob_get_level() > $buffer_level) {
				ob_end_clean();
			}
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function primaryKeyProvider(): array {
		return [
			'CHAR' => [OField::CHAR],
			'VARCHAR' => [OField::VARCHAR]
		];
	}

	/**
	 * Verify JSON-to-PHP-to-SQL generation and component templates.
	 */
	#[DataProvider('primaryKeyProvider')]
	public function testTextualModelRoundTrip(string $primary_type): void {
		$suffix = ucfirst(strtolower($primary_type));

		$table_name = 'generated_' . strtolower($primary_type) . '_text_contract_for_test';

		$class_name = 'Generated' . $suffix . 'TextContractForTest';

		$primary_key = [
			'name' => 'id',
			'decorator' => 'OPK',
			'type' => 'OField::' . $primary_type,
			'incr' => false,
			'max' => 4
		];

		$tiny_default = str_repeat('🚀', 63) . 'abc';

		$medium_default = str_repeat('á', 256);

		$long_default = "O'Reilly 🚀";

		$fields = $this->baseFields();
		$fields[0] = $primary_key;

		$fields = [
			...$fields,
			[
				'name' => 'fixed_text',
				'decorator' => 'OField',
				'type' => 'OField::CHAR',
				'attribute_type' => 'string',
				'max' => 255,
				'default' => 'á🚀'
			],
			[
				'name' => 'variable_text',
				'decorator' => 'OField',
				'type' => 'OField::VARCHAR',
				'attribute_type' => 'string',
				'max' => 4,
				'default' => 'aé🚀ñ'
			],
			[
				'name' => 'inferred_text',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'max' => 4,
				'default' => '🚀🌍🌙☀'
			],
			[
				'name' => 'tiny_text',
				'decorator' => 'OField',
				'type' => 'OField::TINYTEXT',
				'attribute_type' => 'string',
				'max' => 1,
				'default' => $tiny_default
			],
			[
				'name' => 'medium_text',
				'decorator' => 'OField',
				'type' => 'OField::MEDIUMTEXT',
				'attribute_type' => 'string',
				'default' => $medium_default
			],
			[
				'name' => 'long_text',
				'decorator' => 'OField',
				'type' => 'OField::LONGTEXT',
				'attribute_type' => 'string',
				'default' => $long_default
			],
			[
				'name' => 'legacy_text',
				'decorator' => 'OField',
				'type' => 'OField::TEXT',
				'attribute_type' => 'string',
				'max' => 4,
				'default' => 'old'
			]
		];

		$this->runGenerator([
			[
				'name' => $table_name,
				'fields' => $fields,
				'refs' => []
			]
		]);

		$path = $this->project->getPath('src/Model/' . $class_name . '.php');

		self::assertFileExists($path);

		$source = file_get_contents($path);

		self::assertIsString($source);

		self::assertStringNotContainsString('max: 1', $source);

		foreach (
			[
				'id',
				'fixed_text',
				'variable_text',
				'inferred_text',
				'tiny_text',
				'medium_text',
				'long_text',
				'legacy_text'
			]
			as $property
		) {
			self::assertStringContainsString('public ?string $' . $property . ';', $source);
		}

		require_once $path;

		$qualified_class = 'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

		$model = new $qualified_class();

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel()['fields'];

		self::assertSame($primary_type, $schema['id']['type']);

		self::assertFalse($schema['id']['auto_increment']);

		$expected_types = [
			'fixed_text' => OField::CHAR,
			'variable_text' => OField::VARCHAR,
			'inferred_text' => OField::VARCHAR,
			'tiny_text' => OField::TINYTEXT,
			'medium_text' => OField::MEDIUMTEXT,
			'long_text' => OField::LONGTEXT,
			'legacy_text' => OField::TEXT
		];

		foreach ($expected_types as $field => $type) {
			self::assertSame($type, $schema[$field]['type']);
		}

		$expected_defaults = [
			'fixed_text' => 'á🚀',
			'variable_text' => 'aé🚀ñ',
			'inferred_text' => '🚀🌍🌙☀',
			'tiny_text' => $tiny_default,
			'medium_text' => $medium_default,
			'long_text' => $long_default,
			'legacy_text' => 'old'
		];

		foreach ($expected_defaults as $field => $default) {
			self::assertSame($default, $schema[$field]['default']);
		}

		self::assertSame(255, $schema['fixed_text']['max']);
		self::assertSame(4, $schema['variable_text']['max']);
		self::assertSame(255, $schema['tiny_text']['max']);
		self::assertSame(16777215, $schema['medium_text']['max']);

		self::assertSame(
			OTextType::getMaximumByteLength(OField::LONGTEXT),
			$schema['long_text']['max']
		);

		self::assertSame(4, $schema['legacy_text']['max']);

		$sql = $model->toSQL();

		$expected_sql = [
			"`id` {$primary_type}(4) COLLATE utf8mb4_unicode_ci NOT NULL",
			'`fixed_text` CHAR(255)',
			'`variable_text` VARCHAR(4)',
			'`inferred_text` VARCHAR(4)',
			'`tiny_text` TINYTEXT COLLATE utf8mb4_unicode_ci',
			'`medium_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci',
			"`long_text` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT 'O''Reilly 🚀'",
			'`legacy_text` VARCHAR(4)',
			'PRIMARY KEY (`id`)'
		];

		foreach ($expected_sql as $definition) {
			self::assertStringContainsString($definition, $sql);
		}

		self::assertStringNotContainsString('AUTO_INCREMENT', $sql);

		$hydrated = $qualified_class::from([
			'id' => 'á🚀'
		]);

		self::assertSame('á🚀', $hydrated->id);

		$this->assertGeneratedComponent($model, $class_name);
	}

	/**
	 * Verify textual component template expressions.
	 */
	private function assertGeneratedComponent(OModel $model, string $class_name): void {
		$components = $this->project->getPath('src/Component/Model/');

		$model_name_lower = strtolower($class_name);

		$component_folder = $components . '/' . $class_name . '/';

		$template_file = $class_name . 'Template.php';

		$values = [
			'model_name' => $class_name,
			'model_name_lower' => $model_name_lower,
			'model_path_namespace' => $class_name,
			'model_class' => $model::class,
			'model' => $model->getModel(),
			'list_name' => $class_name . 'ListComponent',
			'list_folder' => $components . '/' . $class_name . 'List/',
			'list_file' => $class_name . 'ListComponent.php',
			'list_template_file' => $class_name . 'ListTemplate.php',
			'component_folder' => $component_folder,
			'component_file' => $class_name . 'Component.php',
			'component_template_file' => $template_file
		];

		self::assertSame('ok', OBuild::addModelComponent($values));

		$template = file_get_contents($component_folder . $template_file);

		self::assertIsString($template);

		self::assertStringContainsString('"id": {{ ' . $model_name_lower . '.id | plain }}', $template);

		foreach (
			[
				'fixed_text' => 'fixedText',
				'variable_text' => 'variableText',
				'inferred_text' => 'inferredText',
				'tiny_text' => 'tinyText',
				'medium_text' => 'mediumText',
				'long_text' => 'longText',
				'legacy_text' => 'legacyText'
			]
			as $field => $json_name
		) {
			self::assertStringContainsString(
				'"' . $json_name . '": {{ ' . $model_name_lower . '.' . $field . ' | string }}',
				$template
			);
		}
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidDefinitionProvider(): array {
		$cases = [];

		foreach (['CHAR', 'VARCHAR', 'TINYTEXT', 'MEDIUMTEXT', 'LONGTEXT'] as $type) {
			$field = [
				'name' => 'invalid',
				'decorator' => 'OField',
				'type' => 'OField::' . $type,
				'attribute_type' => 'string'
			];

			$cases[$type . ' incompatible property'] = [
				[...$field, 'attribute_type' => 'int'],
				'incompatible with PHP attribute type'
			];

			$cases[$type . ' invalid default type'] = [
				[...$field, 'default' => 123],
				'default value must be a string'
			];

			$cases[$type . ' unsigned'] = [[...$field, 'unsigned' => true], 'does not support UNSIGNED'];
		}

		foreach (['TINYTEXT', 'MEDIUMTEXT', 'LONGTEXT'] as $type) {
			$cases[$type . ' primary key'] = [
				[
					'name' => 'invalid',
					'decorator' => 'OPK',
					'type' => 'OField::' . $type,
					'incr' => false
				],
				'cannot use OField::' . $type
			];

			$cases[$type . ' foreign key'] = [
				[
					'name' => 'invalid',
					'decorator' => 'OField',
					'type' => 'OField::' . $type,
					'attribute_type' => 'string',
					'ref' => 'other_table.id'
				],
				'Foreign key field'
			];
		}

		$char = [
			'name' => 'invalid',
			'decorator' => 'OField',
			'type' => 'OField::CHAR',
			'attribute_type' => 'string'
		];

		$cases['CHAR zero length'] = [[...$char, 'max' => 0], 'must be a positive integer'];

		$cases['CHAR invalid maximum'] = [[...$char, 'max' => 256], 'maximum length greater than 255'];

		$cases['CHAR Unicode default overflow'] = [
			[...$char, 'max' => 2, 'default' => '🚀áé'],
			'longer than 2 characters'
		];

		$cases['VARCHAR Unicode default overflow'] = [
			[...$char, 'type' => 'OField::VARCHAR', 'max' => 2, 'default' => '🚀áé'],
			'longer than 2 characters'
		];

		$cases['inferred VARCHAR default overflow'] = [
			[
				'name' => 'invalid',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'default' => str_repeat('🚀', 51)
			],
			'longer than 50 characters'
		];

		$cases['TINYTEXT byte overflow'] = [
			[...$char, 'type' => 'OField::TINYTEXT', 'default' => str_repeat('🚀', 64)],
			'longer than 255 bytes'
		];

		$cases['CHAR auto-increment'] = [
			[
				'name' => 'invalid',
				'decorator' => 'OPK',
				'type' => 'OField::CHAR',
				'incr' => true
			],
			'must use an integer ORM field type'
		];

		$cases['LONGTEXT dynamic timestamp default'] = [
			[...$char, 'type' => 'OField::LONGTEXT', 'default' => OField::CURRENT_TIMESTAMP],
			'CURRENT_TIMESTAMP default can only be used with DATETIME'
		];

		return $cases;
	}

	/**
	 * Verify that invalid JSON definitions are rejected before creating
	 * any model files and that direct OBuild calls are also protected.
	 *
	 * @param array<string, mixed> $invalid_field
	 */
	#[DataProvider('invalidDefinitionProvider')]
	public function testInvalidDefinitionsAreRejected(array $invalid_field, string $message): void {
		$base_fields = $this->baseFields();

		$invalid_fields = [...$base_fields, $invalid_field];

		try {
			$this->runGenerator([
				[
					'name' => 'valid_text_document_first',
					'fields' => $base_fields,
					'refs' => []
				],
				[
					'name' => 'invalid_text_document_second',
					'fields' => $invalid_fields,
					'refs' => []
				]
			]);

			self::fail('Invalid textual JSON definition was accepted.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString($message, $exception->getMessage());
		}

		self::assertFileDoesNotExist($this->project->getPath('src/Model/ValidTextDocumentFirst.php'));

		self::assertFileDoesNotExist(
			$this->project->getPath('src/Model/InvalidTextDocumentSecond.php')
		);

		$direct_path = $this->project->getPath('src/Model/InvalidDirectTextModel.php');

		try {
			OBuild::addModelClass([
				'table_name' => 'InvalidDirectTextModel',
				'class_file' => $direct_path,
				'fields' => $invalid_fields,
				'refs' => []
			]);

			self::fail('Invalid direct OBuild definition was accepted.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString($message, $exception->getMessage());
		}

		self::assertFileDoesNotExist($direct_path);
	}

	/**
	 * Verify UTF-8 validation when bypassing JSON decoding.
	 */
	public function testDirectBuilderRejectsInvalidUtf8(): void {
		$path = $this->project->getPath('src/Model/InvalidTextEncoding.php');

		$this->expectException(InvalidArgumentException::class);

		$this->expectExceptionMessage('valid UTF-8');

		try {
			OBuild::addModelClass([
				'table_name' => 'InvalidTextEncoding',
				'class_file' => $path,
				'fields' => [
					...$this->baseFields(),
					[
						'name' => 'value',
						'decorator' => 'OField',
						'type' => 'OField::LONGTEXT',
						'attribute_type' => 'string',
						'default' => "\xC3\x28"
					]
				],
				'refs' => []
			]);
		} finally {
			self::assertFileDoesNotExist($path);
		}
	}
}

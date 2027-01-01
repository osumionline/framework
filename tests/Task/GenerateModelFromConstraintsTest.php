<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use InvalidArgumentException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Task\GenerateModelFromTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromConstraintsTest extends TestCase {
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
	private static function baseFields(): array {
		return [
			[
				'name' => 'id',
				'decorator' => 'OPK'
			],
			[
				'name' => 'tenant_id',
				'decorator' => 'OField',
				'attribute_type' => 'int',
				'nullable' => false
			],
			[
				'name' => 'customer_code',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'max' => 30
			],
			[
				'name' => 'region_id',
				'decorator' => 'OField',
				'attribute_type' => 'int'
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
	 * @return array<string, mixed>
	 */
	private static function tableMetadata(): array {
		return [
			'name' => 'generated_constraint_records',
			'comment' => 'Constraint metadata',

			'indexes' => [
				[
					'name' => 'idx_customer_date',
					'columns' => ['tenant_id', 'customer_code', 'created_at'],
					'unique' => false
				],
				[
					'name' => 'uq_region',
					'columns' => ['region_id'],
					'unique' => true
				]
			],

			'foreign_keys' => [
				[
					'name' => 'fk_customer',
					'columns' => ['tenant_id', 'customer_code'],
					'referenced_table' => 'customers',
					'referenced_columns' => ['tenant_id', 'code'],
					'on_delete' => 'RESTRICT',
					'on_update' => 'CASCADE'
				],
				[
					'name' => 'fk_region',
					'columns' => ['region_id'],
					'referenced_table' => 'regions',
					'referenced_columns' => ['id'],
					'on_delete' => 'SET NULL'
				]
			]
		];
	}

	/**
	 * @param list<array<string, mixed>> $models Model definitions.
	 */
	private function runGenerator(array $models): void {
		$content = json_encode(['model' => $models], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

		self::assertNotFalse(
			file_put_contents($this->project->getPath('model.json'), $content, LOCK_EX)
		);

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

	private function loadGeneratedModel(string $class_name): OModel {
		$path = $this->project->getPath('src/Model/' . $class_name . '.php');

		self::assertFileExists($path);

		require_once $path;

		$qualified_class = 'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

		$model = $qualified_class::create();

		self::assertInstanceOf(OModel::class, $model);

		return $model;
	}

	/**
	 * @return array<string, array{bool, string, string}>
	 */
	public static function generationModes(): array {
		return [
			'JSON generator' => [false, 'constraint_json_record', 'ConstraintJsonRecord'],
			'direct builder' => [true, 'constraint_direct_record', 'ConstraintDirectRecord']
		];
	}

	#[DataProvider('generationModes')]
	public function testConstraintMetadataRoundTrip(
		bool $direct,
		string $model_name,
		string $class_name
	): void {
		$table = self::tableMetadata();

		$path = $this->project->getPath('src/Model/' . $class_name . '.php');

		if ($direct) {
			self::assertSame(
				'ok',
				OBuild::addModelClass([
					'table_name' => $class_name,
					'table' => $table,
					'class_file' => $path,
					'fields' => self::baseFields(),
					'refs' => []
				])
			);
		} else {
			$this->runGenerator([
				[
					'name' => $model_name,
					'table' => $table,
					'fields' => self::baseFields()
				]
			]);
		}

		$model = $this->loadGeneratedModel($class_name);

		$schema = $model->getModel();

		$expected_foreign_keys = $table['foreign_keys'];

		$expected_foreign_keys[1]['on_update'] = 'NO ACTION';

		self::assertSame($table['name'], $schema['table_name']);

		self::assertSame($table['comment'], $schema['table_comment']);

		self::assertSame($table['indexes'], $schema['table_indexes']);

		self::assertSame($expected_foreign_keys, $schema['table_foreign_keys']);

		$sql = $model->toSQL();

		self::assertStringContainsString(
			'KEY `idx_customer_date` USING BTREE ' . '(`tenant_id`, `customer_code`, `created_at`)',
			$sql
		);

		self::assertStringContainsString('UNIQUE KEY `uq_region` USING BTREE (`region_id`)', $sql);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_customer` ' .
				'FOREIGN KEY (`tenant_id`, `customer_code`) ' .
				'REFERENCES `customers` (`tenant_id`, `code`) ' .
				'ON DELETE RESTRICT ON UPDATE CASCADE',
			$sql
		);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_region` FOREIGN KEY (`region_id`) ' .
				'REFERENCES `regions` (`id`) ' .
				'ON DELETE SET NULL ON UPDATE NO ACTION',
			$sql
		);

		self::assertStringNotContainsString('ADD KEY', $sql);
	}

	public function testEmptyConstraintsDoNotGenerateTableAttribute(): void {
		$this->runGenerator([
			[
				'name' => 'constraint_empty_record',
				'table' => [
					'indexes' => [],
					'foreign_keys' => []
				],
				'fields' => self::baseFields()
			]
		]);

		$source = file_get_contents($this->project->getPath('src/Model/ConstraintEmptyRecord.php'));

		self::assertIsString($source);
		self::assertStringNotContainsString('OTable', $source);

		$model = $this->loadGeneratedModel('ConstraintEmptyRecord');

		self::assertSame([], $model->getModel()['table_indexes']);

		self::assertSame([], $model->getModel()['table_foreign_keys']);
	}

	public function testPrimaryKeyCanSupportGeneratedForeignKey(): void {
		$this->runGenerator([
			[
				'name' => 'constraint_primary_key_record',
				'table' => [
					'foreign_keys' => [
						[
							'name' => 'fk_shared_id',
							'columns' => ['id'],
							'referenced_table' => 'parents',
							'referenced_columns' => ['id']
						]
					]
				],
				'fields' => self::baseFields()
			]
		]);

		$model = $this->loadGeneratedModel('ConstraintPrimaryKeyRecord');

		self::assertSame([], $model->getModel()['table_indexes']);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_shared_id` FOREIGN KEY (`id`) ' .
				'REFERENCES `parents` (`id`) ' .
				'ON DELETE NO ACTION ON UPDATE NO ACTION',
			$model->toSQL()
		);
	}

	/**
	 * @return array<string, array{
	 *     array<string, mixed>,
	 *     list<array<string, mixed>>,
	 *     string
	 * }>
	 */
	public static function invalidConstraints(): array {
		$table = self::tableMetadata();
		$fields = self::baseFields();

		$unknown_column = $table;
		$unknown_column['indexes'][0]['columns'] = ['missing'];

		$missing_index = $table;
		$missing_index['indexes'] = [$table['indexes'][1]];

		$wrong_order = $table;
		$wrong_order['indexes'][0]['columns'] = ['customer_code', 'tenant_id'];

		$set_null = $table;
		$set_null['foreign_keys'][0]['on_delete'] = 'SET NULL';

		$overlapping_ref = $fields;
		$overlapping_ref[2]['ref'] = 'customers.code';

		$generated = $fields;
		$generated[2]['generated'] = 'OField::STORED';

		$json = $fields;
		$json[2]['type'] = 'OField::JSON';
		unset($json[2]['max']);

		$unsupported_value = $table;
		$unsupported_value['indexes'][0]['unique'] = 'false';

		$unsupported_action = $table;
		$unsupported_action['foreign_keys'][0]['on_update'] = 'SET DEFAULT';

		$duplicate_field = $fields;
		$duplicate_field[] = $fields[1];

		return [
			'null indexes' => [['indexes' => null], $fields, "property 'indexes' must be"],
			'null foreign keys' => [['foreign_keys' => null], $fields, "property 'foreign_keys' must be"],
			'unknown index column' => [$unknown_column, $fields, "unknown model column 'missing'"],
			'missing supporting index' => [$missing_index, $fields, 'requires a supporting index'],
			'incorrect index column order' => [$wrong_order, $fields, 'requires a supporting index'],
			'non-nullable foreign key' => [$set_null, $fields, 'uses SET NULL on non-nullable column'],
			'legacy reference overlap' => [$table, $overlapping_ref, 'conflicts with legacy ref'],
			'generated foreign key column' => [$table, $generated, 'cannot use generated column'],
			'unsupported indexed field' => [$table, $json, "of type 'JSON'"],
			'non-boolean index uniqueness' => [$unsupported_value, $fields, 'unique as a boolean'],
			'unsupported action' => [$unsupported_action, $fields, 'unsupported referential action'],
			'duplicate model field' => [$table, $duplicate_field, 'Duplicate model field name']
		];
	}

	#[DataProvider('invalidConstraints')]
	public function testDirectBuilderRejectsInvalidConstraints(
		array $table,
		array $fields,
		string $message
	): void {
		$path = $this->project->getPath('src/Model/ConstraintInvalidDirectRecord.php');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		try {
			OBuild::addModelClass([
				'table_name' => 'ConstraintInvalidDirectRecord',
				'table' => $table,
				'class_file' => $path,
				'fields' => $fields,
				'refs' => []
			]);
		} finally {
			self::assertFileDoesNotExist($path);
		}
	}

	#[DataProvider('invalidConstraints')]
	public function testInvalidConstraintsPreventPartialGeneration(
		array $table,
		array $fields,
		string $message
	): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		try {
			$this->runGenerator([
				[
					'name' => 'constraint_valid_first_record',
					'fields' => self::baseFields()
				],
				[
					'name' => 'constraint_invalid_record',
					'table' => $table,
					'fields' => $fields
				]
			]);
		} finally {
			self::assertFileDoesNotExist(
				$this->project->getPath('src/Model/ConstraintValidFirstRecord.php')
			);

			self::assertFileDoesNotExist(
				$this->project->getPath('src/Model/ConstraintInvalidRecord.php')
			);
		}
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalidJsonLists(): array {
		$table = self::tableMetadata();

		$index = $table['indexes'][0];

		$object_columns = $index;
		$object_columns['columns'] = (object) [
			0 => 'tenant_id'
		];

		$foreign_key = $table['foreign_keys'][0];

		$foreign_key['referenced_columns'] = (object) [
			0 => 'tenant_id',
			1 => 'code'
		];

		return [
			'empty index object' => [['indexes' => (object) []]],
			'empty foreign key object' => [['foreign_keys' => (object) []]],
			'numeric index object' => [['indexes' => (object) [0 => $index]]],
			'numeric column object' => [['indexes' => [$object_columns]]],
			'numeric referenced column object' => [['foreign_keys' => [$foreign_key]]]
		];
	}

	#[DataProvider('invalidJsonLists')]
	public function testJsonObjectsCannotReplaceConstraintLists(array $table): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('must be a JSON array');

		try {
			$this->runGenerator([
				[
					'name' => 'constraint_invalid_list_record',
					'table' => $table,
					'fields' => self::baseFields()
				]
			]);
		} finally {
			self::assertFileDoesNotExist(
				$this->project->getPath('src/Model/ConstraintInvalidListRecord.php')
			);
		}
	}
}

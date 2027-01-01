<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromDBForeignKeyTest extends TestCase {
	private const string DATABASE = 'ofw_foreign_key_metadata_spy';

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

		$config->setDB('name', self::DATABASE);

		$config->setDir('ofw_template', dirname(__DIR__, 2) . '/src/Assets/template/');

		$translate = new OTranslate();

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

		$this->pdo = new SqlContractPDO();

		$GLOBALS['core'] = (object) [
			'config' => $config,
			'translate' => $translate,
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
	 * @return array<string, mixed>
	 */
	private static function integerField(string $name, bool $nullable = true): array {
		return [
			'name' => $name,
			'decorator' => 'OField',
			'type' => 'OField::INT',
			'attribute_type' => 'int',
			'nullable' => $nullable
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function primaryField(string $name): array {
		return [
			'name' => $name,
			'decorator' => 'OPK',
			'type' => 'OField::INT',
			'attribute_type' => 'int',
			'incr' => false,
			'nullable' => false
		];
	}

	/**
	 * @param list<array<string, mixed>> $fields Model fields.
	 * @param list<array<string, mixed>> $indexes Model indexes.
	 *
	 * @return array<string, mixed>
	 */
	private static function model(string $name, array $fields, array $indexes = []): array {
		return [
			'name' => $name,
			'comment' => '',
			'collation' => 'utf8mb4_unicode_ci',
			'indexes' => $indexes,
			'fields' => [
				...$fields,
				[
					'name' => 'created_at',
					'decorator' => 'OCreatedAt'
				],
				[
					'name' => 'updated_at',
					'decorator' => 'OUpdatedAt'
				]
			]
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function models(): array {
		return [
			self::model('db_fk_customers', [
				self::primaryField('tenant_id'),
				[
					'name' => 'code',
					'decorator' => 'OPK',
					'type' => 'OField::VARCHAR',
					'attribute_type' => 'string',
					'incr' => false,
					'nullable' => false,
					'max' => 30
				]
			]),
			self::model(
				'db_fk_orders',
				[
					self::primaryField('id'),
					self::integerField('tenant_id', false),
					[
						'name' => 'customer_code',
						'decorator' => 'OField',
						'type' => 'OField::VARCHAR',
						'attribute_type' => 'string',
						'max' => 30
					],
					self::integerField('region_id')
				],
				[
					[
						'name' => 'fk_customer',
						'columns' => ['tenant_id', 'customer_code', 'created_at'],
						'unique' => false
					],
					[
						'name' => 'idx_region',
						'columns' => ['region_id'],
						'unique' => false
					]
				]
			),
			self::model('db_fk_regions', [self::primaryField('id')])
		];
	}

	/**
	 * @param array<string, mixed> $overrides Metadata overrides.
	 *
	 * @return array<string, mixed>
	 */
	private static function foreignKeyRow(
		string $name,
		string $column,
		string $referenced_table,
		string $referenced_column,
		int $position = 1,
		array $overrides = []
	): array {
		return array_replace(
			[
				'CONSTRAINT_SCHEMA' => self::DATABASE,
				'TABLE_NAME' => 'db_fk_orders',
				'CONSTRAINT_NAME' => $name,
				'COLUMN_NAME' => $column,
				'CONSTRAINT_REFERENCED_TABLE_NAME' => $referenced_table,
				'REFERENCED_TABLE_SCHEMA' => self::DATABASE,
				'REFERENCED_TABLE_NAME' => $referenced_table,
				'REFERENCED_COLUMN_NAME' => $referenced_column,
				'ORDINAL_POSITION' => $position,
				'MATCH_OPTION' => 'NONE',
				'DELETE_RULE' => 'RESTRICT',
				'UPDATE_RULE' => 'CASCADE'
			],
			$overrides
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function foreignKeyRows(): array {
		return [
			self::foreignKeyRow('fk_customer', 'tenant_id', 'db_fk_customers', 'tenant_id'),
			self::foreignKeyRow('fk_customer', 'customer_code', 'db_fk_customers', 'code', 2, [
				'ORDINAL_POSITION' => '2'
			]),
			self::foreignKeyRow('fk_region', 'region_id', 'db_fk_regions', 'id', 1, [
				'DELETE_RULE' => 'SET NULL',
				'UPDATE_RULE' => 'NO ACTION'
			])
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function expectedForeignKeys(): array {
		return [
			[
				'name' => 'fk_customer',
				'columns' => ['tenant_id', 'customer_code'],
				'referenced_table' => 'db_fk_customers',
				'referenced_columns' => ['tenant_id', 'code'],
				'on_delete' => 'RESTRICT',
				'on_update' => 'CASCADE'
			],
			[
				'name' => 'fk_region',
				'columns' => ['region_id'],
				'referenced_table' => 'db_fk_regions',
				'referenced_columns' => ['id'],
				'on_delete' => 'SET NULL',
				'on_update' => 'NO ACTION'
			]
		];
	}

	private function createTask(): GenerateModelFromDBTask {
		$task = new GenerateModelFromDBTask();

		$property = new ReflectionProperty($task, 'db_name');

		$property->setValue($task, self::DATABASE);

		return $task;
	}

	/**
	 * @param list<array<string, mixed>> $rows Physical metadata.
	 * @param list<array<string, mixed>>|null $models Model definitions.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function introspectForeignKeys(array $rows, ?array $models = null): array {
		$this->pdo->next_rows = $rows;

		$task = $this->createTask();

		$method = new ReflectionMethod($task, 'getForeignKeys');

		$result = $method->invoke($task, $models ?? self::models());

		self::assertIsArray($result);

		return $result;
	}

	public function testPhysicalForeignKeysAreRecovered(): void {
		$models = $this->introspectForeignKeys(self::foreignKeyRows());

		self::assertSame([], $models[0]['foreign_keys']);

		self::assertSame(self::expectedForeignKeys(), $models[1]['foreign_keys']);

		self::assertSame([], $models[2]['foreign_keys']);

		foreach (self::models() as $position => $original) {
			self::assertSame($original['fields'], $models[$position]['fields']);

			self::assertSame($original['indexes'], $models[$position]['indexes']);

			self::assertArrayNotHasKey('refs', $models[$position]);
		}

		self::assertCount(1, $this->pdo->queries);

		$sql = $this->pdo->queries[0];

		self::assertStringContainsString('INFORMATION_SCHEMA.`REFERENTIAL_CONSTRAINTS`', $sql);

		self::assertStringContainsString('LEFT JOIN INFORMATION_SCHEMA.`KEY_COLUMN_USAGE`', $sql);

		self::assertStringContainsString('CAST(kcu.`TABLE_NAME` AS BINARY)', $sql);

		self::assertStringContainsString('CAST(kcu.`CONSTRAINT_NAME` AS BINARY)', $sql);

		self::assertStringContainsString('kcu.`REFERENCED_TABLE_NAME` IS NOT NULL', $sql);

		self::assertStringContainsString('kcu.`ORDINAL_POSITION`', $sql);
	}

	/**
	 * Derive inverse helpers without performing any additional metadata queries.
	 *
	 * @param list<array<string, mixed>> $models Model definitions.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function deriveInverseRefs(array $models): array {
		$task = $this->createTask();

		$method = new ReflectionMethod($task, 'getInverseRefs');

		$result = $method->invoke($task, $models);

		self::assertIsArray($result);

		return $result;
	}

	public function testOnlySingleColumnRelationshipsGenerateInverseHelpers(): void {
		$models = $this->introspectForeignKeys(self::foreignKeyRows());

		$result = $this->deriveInverseRefs($models);

		self::assertSame([], $result[0]['refs']);
		self::assertSame([], $result[1]['refs']);
		self::assertSame(
			[
				[
					'to' => 'db_fk_orders',
					'field_from' => 'id',
					'field_to' => 'region_id'
				]
			],
			$result[2]['refs']
		);

		foreach ($models as $position => $model) {
			self::assertSame($model['foreign_keys'], $result[$position]['foreign_keys']);
			self::assertSame($model['fields'], $result[$position]['fields']);
		}

		self::assertCount(1, $this->pdo->queries);
	}

	public function testMultipleRelationshipsToTheSameTableDoNotGenerateInverseHelpers(): void {
		$rows = self::foreignKeyRows();

		$rows[] = self::foreignKeyRow('fk_region_backup', 'tenant_id', 'db_fk_regions', 'id');

		$models = $this->introspectForeignKeys($rows);

		$result = $this->deriveInverseRefs($models);

		foreach ($result as $model) {
			self::assertSame([], $model['refs']);
		}

		self::assertCount(3, $result[1]['foreign_keys']);
		self::assertSame($models[1]['foreign_keys'], $result[1]['foreign_keys']);
		self::assertCount(1, $this->pdo->queries);
	}

	public function testInverseHelperDoesNotOverwritePhysicalField(): void {
		$models = self::models();

		$models[2]['fields'][] = self::integerField('db_fk_orderss');

		$models = $this->introspectForeignKeys(self::foreignKeyRows(), $models);

		$result = $this->deriveInverseRefs($models);

		self::assertSame([], $result[2]['refs']);
		self::assertSame($models[2]['fields'], $result[2]['fields']);
		self::assertSame(self::expectedForeignKeys(), $result[1]['foreign_keys']);
		self::assertCount(1, $this->pdo->queries);
	}

	public function testTablesWithoutForeignKeys(): void {
		$models = $this->introspectForeignKeys([]);

		foreach ($models as $model) {
			self::assertSame([], $model['foreign_keys']);
		}
	}

	public function testConstraintNamesAreScopedToTheirTable(): void {
		$models = self::models();

		$other = $models[1];

		$other['name'] = 'db_fk_other_orders';

		$models[] = $other;

		$rows = self::foreignKeyRows();

		$other_rows = [];

		foreach (array_slice($rows, 0, 2) as $row) {
			$row['TABLE_NAME'] = 'db_fk_other_orders';

			$other_rows[] = $row;
		}

		$result = $this->introspectForeignKeys([...$rows, ...$other_rows], $models);

		self::assertSame(self::expectedForeignKeys(), $result[1]['foreign_keys']);

		self::assertSame([self::expectedForeignKeys()[0]], $result[3]['foreign_keys']);
	}

	public function testForeignKeysRoundTripToGeneratedModel(): void {
		$models = $this->introspectForeignKeys(self::foreignKeyRows());

		$definition = $models[1];

		$model_path = $GLOBALS['core']->config->getDir('app_model');

		if (!mkdir($model_path, 0755, true) && !is_dir($model_path)) {
			throw new RuntimeException('Could not create temporary model directory.');
		}

		$task = $this->createTask();

		$method = new ReflectionMethod($task, 'generateTable');

		$buffer_level = ob_get_level();

		self::assertTrue(ob_start());

		try {
			$method->invoke($task, $definition);
		} finally {
			while (ob_get_level() > $buffer_level) {
				ob_end_clean();
			}
		}

		$path = $model_path . 'DbFkOrders.php';

		self::assertFileExists($path);

		require_once $path;

		$class_name = 'Osumi\\OsumiFramework\\App\\Model\\DbFkOrders';

		$model = $class_name::create();

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel();

		self::assertSame(self::expectedForeignKeys(), $schema['table_foreign_keys']);

		self::assertSame($definition['indexes'], $schema['table_indexes']);

		foreach ($schema['fields'] as $field) {
			self::assertEmpty($field['ref']);
		}

		$sql = $model->toSQL();

		self::assertStringContainsString(
			'KEY `fk_customer` USING BTREE ' . '(`tenant_id`, `customer_code`, `created_at`)',
			$sql
		);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_customer` ' .
				'FOREIGN KEY (`tenant_id`, `customer_code`) ' .
				'REFERENCES `db_fk_customers` (`tenant_id`, `code`) ' .
				'ON DELETE RESTRICT ON UPDATE CASCADE',
			$sql
		);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_region` FOREIGN KEY (`region_id`) ' .
				'REFERENCES `db_fk_regions` (`id`) ' .
				'ON DELETE SET NULL ON UPDATE NO ACTION',
			$sql
		);

		self::assertStringNotContainsString('ADD KEY', $sql);

		self::assertSame(2, substr_count($sql, 'ADD CONSTRAINT'));
	}

	/**
	 * @return array<string, array{
	 *     array<string, mixed>,
	 *     string
	 * }>
	 */
	public static function invalidMetadata(): array {
		return [
			'invalid constraint name' => [
				['CONSTRAINT_NAME' => 'fk-invalid'],
				'Invalid foreign key identity metadata'
			],
			'missing referenced schema' => [
				['REFERENCED_TABLE_SCHEMA' => null],
				'invalid schema metadata'
			],
			'cross-database reference' => [
				['REFERENCED_TABLE_SCHEMA' => 'other_database'],
				'references a different database'
			],
			'inconsistent referenced table' => [
				['CONSTRAINT_REFERENCED_TABLE_NAME' => 'other_table'],
				'inconsistent referenced table metadata'
			],
			'unknown source table' => [['TABLE_NAME' => 'unknown_records'], 'unknown model table'],
			'unknown referenced table' => [
				[
					'CONSTRAINT_REFERENCED_TABLE_NAME' => 'unknown_records',
					'REFERENCED_TABLE_NAME' => 'unknown_records'
				],
				'unknown model table'
			],
			'unknown referenced column' => [
				['REFERENCED_COLUMN_NAME' => 'missing'],
				"unknown column 'db_fk_customers.missing'"
			],
			'missing local column metadata' => [['COLUMN_NAME' => null], 'invalid column metadata'],
			'missing referenced column metadata' => [
				['REFERENCED_COLUMN_NAME' => null],
				'invalid column metadata'
			],
			'unsupported MATCH' => [['MATCH_OPTION' => 'FULL'], 'unsupported MATCH metadata'],
			'invalid first position' => [['ORDINAL_POSITION' => 2], 'invalid column sequence metadata'],
			'missing position' => [['ORDINAL_POSITION' => null], 'invalid column sequence metadata'],
			'unsupported delete action' => [
				['DELETE_RULE' => 'SET DEFAULT'],
				'unsupported referential action'
			],
			'missing update action' => [['UPDATE_RULE' => null], 'unsupported referential action'],
			'SET NULL on non-nullable column' => [
				['DELETE_RULE' => 'SET NULL'],
				'uses SET NULL on non-nullable column'
			]
		];
	}

	#[DataProvider('invalidMetadata')]
	public function testInvalidForeignKeyMetadataIsRejected(array $overrides, string $message): void {
		$rows = self::foreignKeyRows();

		$rows[0] = array_replace($rows[0], $overrides);

		/*
		 * Keep constraint-level action metadata consistent
		 * when testing unsupported referential actions.
		 */
		foreach (['DELETE_RULE', 'UPDATE_RULE'] as $key) {
			if (array_key_exists($key, $overrides)) {
				$rows[1][$key] = $overrides[$key];
			}
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);

		$this->introspectForeignKeys($rows);
	}

	public function testInconsistentReferentialActionsAreRejected(): void {
		$rows = self::foreignKeyRows();

		$rows[1]['UPDATE_RULE'] = 'RESTRICT';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('inconsistent metadata');

		$this->introspectForeignKeys($rows);
	}

	public function testForeignKeyColumnSequenceGapIsRejected(): void {
		$rows = self::foreignKeyRows();

		$rows[1]['ORDINAL_POSITION'] = 3;

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('invalid column sequence metadata');

		$this->introspectForeignKeys($rows);
	}

	public function testDuplicateLocalForeignKeyColumnIsRejected(): void {
		$rows = self::foreignKeyRows();

		$rows[1]['COLUMN_NAME'] = 'tenant_id';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('duplicate column');

		$this->introspectForeignKeys($rows);
	}

	public function testForeignKeyWithoutSupportingIndexIsRejected(): void {
		$models = self::models();

		$models[1]['indexes'] = [$models[1]['indexes'][1]];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('requires a supporting index');

		$this->introspectForeignKeys(self::foreignKeyRows(), $models);
	}

	public function testGeneratedLocalColumnIsRejected(): void {
		$models = self::models();

		$models[1]['fields'][2]['generated'] = 'OField::STORED';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('cannot use generated column');

		$this->introspectForeignKeys(self::foreignKeyRows(), $models);
	}

	public function testGeneratedReferencedColumnIsRejected(): void {
		$models = self::models();

		$models[0]['fields'][1]['generated'] = 'OField::STORED';

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('cannot be referenced by a foreign key');

		$this->introspectForeignKeys(self::foreignKeyRows(), $models);
	}
}

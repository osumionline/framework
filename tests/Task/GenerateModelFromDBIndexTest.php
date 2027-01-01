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

final class GenerateModelFromDBIndexTest extends TestCase {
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

		$config->setDB('name', 'ofw_index_metadata_spy');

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
	private static function modelDefinition(): array {
		return [
			'name' => 'db_index_metadata_records',
			'comment' => '',
			'collation' => 'utf8mb4_unicode_ci',
			'fields' => [
				[
					'name' => 'tenant_id',
					'decorator' => 'OPK',
					'type' => 'OField::INT',
					'attribute_type' => 'int',
					'incr' => false,
					'nullable' => false
				],
				[
					'name' => 'id',
					'decorator' => 'OPK',
					'type' => 'OField::INT',
					'attribute_type' => 'int',
					'incr' => false,
					'nullable' => false
				],
				[
					'name' => 'label',
					'decorator' => 'OField',
					'type' => 'OField::VARCHAR',
					'attribute_type' => 'string',
					'max' => 40
				],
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
	 * Build synthetic MariaDB index column metadata.
	 *
	 * @param string $name Physical index name.
	 * @param string $column Column name.
	 * @param int $position Column position in the index.
	 * @param int $non_unique Physical uniqueness flag.
	 * @param array<string, mixed> $overrides Metadata overrides.
	 *
	 * @return array<string, mixed>
	 */
	private static function indexRow(
		string $name,
		string $column,
		int $position = 1,
		int $non_unique = 1,
		array $overrides = []
	): array {
		return array_replace(
			[
				'INDEX_NAME' => $name,
				'COLUMN_NAME' => $column,
				'NON_UNIQUE' => $non_unique,
				'SEQ_IN_INDEX' => $position,
				'INDEX_TYPE' => 'BTREE',
				'COLLATION' => 'A',
				'SUB_PART' => null,
				'PACKED' => null,
				'IGNORED' => 'NO',
				'COMMENT' => '',
				'INDEX_COMMENT' => ''
			],
			$overrides
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function primaryRows(): array {
		return [self::indexRow('PRIMARY', 'tenant_id', 1, 0), self::indexRow('PRIMARY', 'id', 2, 0)];
	}

	private function createTask(): GenerateModelFromDBTask {
		$task = new GenerateModelFromDBTask();

		$property = new ReflectionProperty($task, 'db_name');

		$property->setValue($task, 'ofw_index_metadata_spy');

		return $task;
	}

	/**
	 * @param list<array<string, mixed>> $rows Physical index metadata.
	 *
	 * @return array<string, mixed>
	 */
	private function introspectIndexes(array $rows): array {
		$this->pdo->next_rows = $rows;

		$task = $this->createTask();

		$method = new ReflectionMethod($task, 'getIndexes');

		$model = $method->invoke($task, self::modelDefinition());

		self::assertIsArray($model);

		return $model;
	}

	public function testPhysicalIndexesAreRecovered(): void {
		$model = $this->introspectIndexes([
			...self::primaryRows(),
			self::indexRow('idx_created', 'created_at'),
			self::indexRow('uq_label_tenant', 'label', 1, 0),
			self::indexRow('uq_label_tenant', 'tenant_id', 2, 0, [
				'NON_UNIQUE' => '0',
				'SEQ_IN_INDEX' => '2'
			])
		]);

		self::assertSame(
			[
				[
					'name' => 'idx_created',
					'columns' => ['created_at'],
					'unique' => false
				],
				[
					'name' => 'uq_label_tenant',
					'columns' => ['label', 'tenant_id'],
					'unique' => true
				]
			],
			$model['indexes']
		);

		self::assertSame(self::modelDefinition()['fields'], $model['fields']);

		self::assertCount(1, $this->pdo->queries);

		$sql = $this->pdo->queries[0];

		self::assertStringContainsString('INFORMATION_SCHEMA.`STATISTICS`', $sql);

		self::assertStringContainsString('s.`TABLE_SCHEMA` = :db_name', $sql);

		self::assertStringContainsString(
			'CAST(s.`TABLE_SCHEMA` AS BINARY) = CAST(:db_name_exact AS BINARY)',
			$sql
		);

		self::assertStringContainsString(
			'CAST(s.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)',
			$sql
		);

		self::assertStringContainsString(
			'ORDER BY CAST(s.`INDEX_NAME` AS BINARY), s.`SEQ_IN_INDEX`',
			$sql
		);
	}

	public function testPrimaryIndexIsNotAddedToExplicitIndexes(): void {
		$model = $this->introspectIndexes(self::primaryRows());

		self::assertSame([], $model['indexes']);
	}

	public function testIntrospectedIndexesRoundTripToModel(): void {
		$definition = $this->introspectIndexes([
			...self::primaryRows(),
			self::indexRow('idx_created', 'created_at'),
			self::indexRow('uq_label_tenant', 'label', 1, 0),
			self::indexRow('uq_label_tenant', 'tenant_id', 2, 0)
		]);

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

		$path = $model_path . 'DbIndexMetadataRecords.php';

		self::assertFileExists($path);

		require_once $path;

		$class_name = 'Osumi\\OsumiFramework\\App\\Model\\DbIndexMetadataRecords';

		$model = $class_name::create();

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel();

		self::assertSame($definition['name'], $schema['table_name']);

		self::assertSame($definition['indexes'], $schema['table_indexes']);

		self::assertSame(['tenant_id', 'id'], $schema['primary_key']);

		$sql = $model->toSQL();

		self::assertStringContainsString('PRIMARY KEY (`tenant_id`, `id`)', $sql);

		self::assertStringContainsString('KEY `idx_created` USING BTREE (`created_at`)', $sql);

		self::assertStringContainsString(
			'UNIQUE KEY `uq_label_tenant` USING BTREE (`label`, `tenant_id`)',
			$sql
		);

		self::assertStringNotContainsString('ALTER TABLE', $sql);
	}

	/**
	 * @return array<string, array{
	 *     list<array<string, mixed>>,
	 *     string
	 * }>
	 */
	public static function unsupportedIndexes(): array {
		$primary = self::primaryRows();

		$valid = self::indexRow('idx_label', 'label');

		return [
			'FULLTEXT' => [
				[
					...$primary,
					array_replace($valid, [
						'INDEX_TYPE' => 'FULLTEXT'
					])
				],
				'requires BTREE metadata'
			],
			'HASH' => [
				[
					...$primary,
					array_replace($valid, [
						'INDEX_TYPE' => 'HASH'
					])
				],
				'requires BTREE metadata'
			],
			'descending column' => [
				[
					...$primary,
					array_replace($valid, [
						'COLLATION' => 'D'
					])
				],
				'requires ascending columns'
			],
			'missing column order' => [
				[
					...$primary,
					array_replace($valid, [
						'COLLATION' => null
					])
				],
				'requires ascending columns'
			],
			'prefix index' => [
				[
					...$primary,
					array_replace($valid, [
						'SUB_PART' => 10
					])
				],
				'requires full-column indexing'
			],
			'missing prefix metadata' => [
				[...$primary, array_diff_key($valid, ['SUB_PART' => true])],
				'requires full-column indexing'
			],
			'packed index' => [
				[
					...$primary,
					array_replace($valid, [
						'PACKED' => 'YES'
					])
				],
				'unsupported packing metadata'
			],
			'ignored index' => [
				[
					...$primary,
					array_replace($valid, [
						'IGNORED' => 'YES'
					])
				],
				'unsupported ignored-index metadata'
			],
			'index comment' => [
				[
					...$primary,
					array_replace($valid, [
						'INDEX_COMMENT' => 'Label lookup'
					])
				],
				'unsupported comment metadata'
			],
			'disabled index' => [
				[
					...$primary,
					array_replace($valid, [
						'COMMENT' => 'disabled'
					])
				],
				'unsupported comment metadata'
			],
			'unsupported index name' => [
				[
					...$primary,
					array_replace($valid, [
						'INDEX_NAME' => 'idx-label'
					])
				],
				'Invalid index name metadata'
			],
			'unsupported expression' => [
				[
					...$primary,
					array_replace($valid, [
						'COLUMN_NAME' => null
					])
				],
				'invalid column name'
			],
			'unknown model column' => [
				[
					...$primary,
					array_replace($valid, [
						'COLUMN_NAME' => 'missing'
					])
				],
				"unknown model column 'missing'"
			],
			'invalid uniqueness metadata' => [
				[
					...$primary,
					array_replace($valid, [
						'NON_UNIQUE' => 2
					])
				],
				'invalid uniqueness metadata'
			],
			'non-canonical uniqueness metadata' => [
				[
					...$primary,
					array_replace($valid, [
						'NON_UNIQUE' => '01'
					])
				],
				'invalid uniqueness metadata'
			],
			'inconsistent uniqueness' => [
				[...$primary, $valid, self::indexRow('idx_label', 'tenant_id', 2, 0)],
				'inconsistent metadata'
			],
			'conflicting index name case' => [
				[...$primary, $valid, self::indexRow('IDX_LABEL', 'tenant_id', 2)],
				'inconsistent metadata'
			],
			'invalid first position' => [
				[
					...$primary,
					array_replace($valid, [
						'SEQ_IN_INDEX' => 2
					])
				],
				'invalid column sequence metadata'
			],
			'column sequence gap' => [
				[...$primary, $valid, self::indexRow('idx_label', 'tenant_id', 3)],
				'invalid column sequence metadata'
			],
			'duplicate column' => [
				[...$primary, $valid, self::indexRow('idx_label', 'label', 2)],
				'duplicate column'
			],
			'missing primary index' => [[$valid], 'Primary index columns or their order'],
			'incorrect primary order' => [
				[self::indexRow('PRIMARY', 'id', 1, 0), self::indexRow('PRIMARY', 'tenant_id', 2, 0)],
				'Primary index columns or their order'
			],
			'non-unique primary index' => [
				[self::indexRow('PRIMARY', 'tenant_id'), self::indexRow('PRIMARY', 'id', 2)],
				'Invalid primary index metadata'
			]
		];
	}

	#[DataProvider('unsupportedIndexes')]
	public function testUnsupportedIndexMetadataIsRejected(array $rows, string $message): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);

		try {
			$this->introspectIndexes($rows);
		} finally {
			self::assertDirectoryDoesNotExist($this->project->getPath('src/Model'));
		}
	}
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use LogicException;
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

final class GenerateModelFromDBTableMetadataTest extends TestCase {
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

		$config->setDB('name', 'ofw_schema_metadata_spy');

		$config->setOrmTimestampPrecision(0);

		$config->setDir('ofw_template', dirname(__DIR__, 2) . '/src/Assets/template/');

		$translate = new OTranslate();

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_ERROR_EXISTS', 'Model already exists: %s');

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
	 * Build synthetic MariaDB column metadata.
	 *
	 * @param array<string, mixed> $overrides Metadata overrides.
	 *
	 * @return array<string, mixed>
	 */
	private function column(string $name, array $overrides = []): array {
		return array_replace(
			[
				'COLUMN_NAME' => $name,
				'COLUMN_COMMENT' => '',
				'COLUMN_DEFAULT_HEX' => null,
				'COLUMN_DEFAULT_CHARSET' => 'utf8mb3',
				'IS_NULLABLE' => 'YES',
				'DATA_TYPE' => 'int',
				'COLUMN_TYPE' => 'int(11)',
				'CHARACTER_MAXIMUM_LENGTH' => null,
				'NUMERIC_PRECISION' => 10,
				'NUMERIC_SCALE' => 0,
				'DATETIME_PRECISION' => null,
				'CHARACTER_SET_NAME' => null,
				'COLLATION_NAME' => null,
				'HAS_JSON_VALID_CHECK' => 0,
				'IS_GENERATED' => 'NEVER',
				'GENERATION_EXPRESSION' => null,
				'EXTRA' => ''
			],
			$overrides
		);
	}

	/**
	 * Build an automatic timestamp column definition.
	 *
	 * @return array<string, mixed>
	 */
	private function timestampColumn(string $name, string $comment, int $precision): array {
		return $this->column($name, [
			'COLUMN_COMMENT' => $comment,
			'DATA_TYPE' => 'datetime',
			'COLUMN_TYPE' => "datetime({$precision})",
			'NUMERIC_PRECISION' => null,
			'NUMERIC_SCALE' => null,
			'DATETIME_PRECISION' => $precision
		]);
	}

	/**
	 * Configure the metadata queries for a single physical table.
	 */
	private function configureTable(
		string $table_name,
		string $table_comment,
		string $column_comment,
		string $table_collation = 'utf8mb4_bin'
	): void {
		$this->pdo->setResponseForQuery(0, [
			[
				'table_name' => $table_name,
				'table_comment' => $table_comment,
				'table_collation' => $table_collation
			]
		]);

		$this->pdo->setResponseForQuery(1, [
			$this->column('id', [
				'COLUMN_COMMENT' => '0',
				'IS_NULLABLE' => 'NO',
				'EXTRA' => 'auto_increment'
			]),
			$this->column('label', [
				'COLUMN_COMMENT' => $column_comment,
				'DATA_TYPE' => 'varchar',
				'COLUMN_TYPE' => 'varchar(100)',
				'CHARACTER_MAXIMUM_LENGTH' => 100,
				'NUMERIC_PRECISION' => null,
				'NUMERIC_SCALE' => null,
				'CHARACTER_SET_NAME' => 'utf8mb4',
				'COLLATION_NAME' => 'utf8mb4_unicode_ci'
			]),
			$this->timestampColumn('created_at', 'Creation timestamp', 3),
			$this->timestampColumn('updated_at', 'Update timestamp', 6),
			$this->timestampColumn('deleted_at', 'Deletion timestamp', 3)
		]);

		$this->pdo->setResponseForQuery(2, [
			[
				'TABLE_SCHEMA' => 'ofw_schema_metadata_spy',
				'TABLE_NAME' => $table_name,
				'COLUMN_NAME' => 'id',
				'ORDINAL_POSITION' => 1,
				'EXTRA' => 'auto_increment'
			]
		]);

		$this->pdo->setResponseForQuery(3, [$this->indexRow('PRIMARY', 'id', true)]);
		$this->pdo->setResponseForQuery(4, []);
	}

	/**
	 * Build synthetic MariaDB index metadata.
	 *
	 * @return array<string, mixed>
	 */
	private function indexRow(string $name, string $column, bool $unique): array {
		return [
			'INDEX_NAME' => $name,
			'COLUMN_NAME' => $column,
			'NON_UNIQUE' => $unique ? 0 : 1,
			'SEQ_IN_INDEX' => 1,
			'INDEX_TYPE' => 'BTREE',
			'COLLATION' => 'A',
			'SUB_PART' => null,
			'PACKED' => null,
			'IGNORED' => 'NO',
			'COMMENT' => '',
			'INDEX_COMMENT' => ''
		];
	}

	/**
	 * Run the complete database model generator.
	 *
	 * @return string Captured task output.
	 */
	private function runGenerator(): string {
		$buffer_level = ob_get_level();

		self::assertTrue(ob_start());

		try {
			$task = new GenerateModelFromDBTask();

			$task->run();

			$output = ob_get_contents();

			self::assertIsString($output);

			return $output;
		} finally {
			while (ob_get_level() > $buffer_level) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Load a generated model.
	 */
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
	 * @return array<string, array{
	 *     string,
	 *     string,
	 *     string,
	 *     string,
	 *     bool
	 * }>
	 */
	public static function metadataCases(): array {
		return [
			'physical name and Unicode comments' => [
				'DbMeta__Physical_Records',
				'DbMetaPhysicalRecords',
				"Iñigo's table?\r\nline\t42  ",
				"Column {{fields}} — O'Brien",
				true
			],
			'zero comments' => ['db_metadata_zero_records', 'DbMetadataZeroRecords', '0', '0', true],
			'empty comments' => ['db_metadata_empty_records', 'DbMetadataEmptyRecords', '', '', true],
			'mode-dependent table comment' => [
				'db_metadata_external_table_records',
				'DbMetadataExternalTableRecords',
				'C:\\tmp\\file',
				'Ordinary column',
				false
			],
			'mode-dependent column comment' => [
				'db_metadata_external_column_records',
				'DbMetadataExternalColumnRecords',
				'Ordinary table',
				'Column C:\\tmp\\file',
				false
			]
		];
	}

	#[DataProvider('metadataCases')]
	public function testIntrospectedModelRoundTrip(
		string $table_name,
		string $class_name,
		string $table_comment,
		string $column_comment,
		bool $supports_ddl
	): void {
		$this->configureTable($table_name, $table_comment, $column_comment);

		$output = $this->runGenerator();

		self::assertStringContainsString("Generated {$class_name}", $output);

		$path = $this->project->getPath('src/Model/' . $class_name . '.php');

		self::assertFileExists($path);

		$source = file_get_contents($path);

		self::assertIsString($source);

		self::assertStringContainsString('use Osumi\\OsumiFramework\\ORM\\OTable;', $source);

		self::assertStringContainsString('#[OTable(', $source);

		self::assertStringContainsString("name: '{$table_name}'", $source);

		self::assertStringContainsString("collation: 'utf8mb4_bin'", $source);

		$model = $this->loadGeneratedModel($class_name);

		$schema = $model->getModel();

		self::assertSame($table_name, $schema['table_name']);

		self::assertSame($table_comment, $schema['table_comment']);

		self::assertSame('utf8mb4_bin', $schema['table_collation']);

		self::assertSame('utf8mb4_unicode_ci', $schema['fields']['label']['collation']);

		self::assertSame(['id'], $schema['primary_key']);

		self::assertTrue($schema['fields']['id']['auto_increment']);

		self::assertSame('0', $schema['fields']['id']['comment']);

		self::assertSame($column_comment, $schema['fields']['label']['comment']);

		self::assertSame('Creation timestamp', $schema['fields']['created_at']['comment']);

		self::assertSame(3, $schema['fields']['created_at']['timestamp_precision']);

		self::assertSame('Update timestamp', $schema['fields']['updated_at']['comment']);

		self::assertSame(6, $schema['fields']['updated_at']['timestamp_precision']);

		self::assertSame('Deletion timestamp', $schema['fields']['deleted_at']['comment']);

		self::assertSame(3, $schema['fields']['deleted_at']['timestamp_precision']);

		self::assertCount(5, $this->pdo->queries);

		if (!$supports_ddl) {
			$this->expectException(LogicException::class);

			$model->toSQL();

			return;
		}

		$sql = $model->toSQL();

		self::assertStringContainsString("CREATE TABLE `{$table_name}`", $sql);

		self::assertStringContainsString(
			'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
			$sql
		);

		self::assertStringContainsString('`label` VARCHAR(100) COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringContainsString("COMMENT '0'", $sql);

		if ($column_comment !== '') {
			self::assertStringContainsString(
				"COMMENT '" . str_replace("'", "''", $column_comment) . "'",
				$sql
			);
		}

		if ($table_comment === '') {
			self::assertStringEndsWith('COLLATE=utf8mb4_bin;', $sql);
		} else {
			self::assertStringEndsWith("COMMENT='" . str_replace("'", "''", $table_comment) . "';", $sql);
		}
	}

	public function testMetadataQueriesPreservePhysicalIdentity(): void {
		$this->configureTable('db_metadata_query_records', 'Table comment', 'Column comment');

		$this->runGenerator();

		self::assertCount(5, $this->pdo->queries);

		self::assertStringContainsString(
			'CAST(CONVERT(t.`TABLE_COMMENT` USING utf8mb4) AS BINARY) AS `table_comment`',
			$this->pdo->queries[0]
		);

		self::assertStringContainsString(
			't.`TABLE_COLLATION` AS `table_collation`',
			$this->pdo->queries[0]
		);

		self::assertStringContainsString(
			'CAST(CONVERT(c.`COLUMN_COMMENT` USING utf8mb4) AS BINARY) AS `COLUMN_COMMENT`',
			$this->pdo->queries[1]
		);

		self::assertStringContainsString(
			'CAST(c.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)',
			$this->pdo->queries[1]
		);

		self::assertStringContainsString(
			'CAST(kcu.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)',
			$this->pdo->queries[2]
		);

		self::assertStringContainsString('INFORMATION_SCHEMA.`STATISTICS`', $this->pdo->queries[3]);

		self::assertStringContainsString(
			'CAST(s.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)',
			$this->pdo->queries[3]
		);

		self::assertStringContainsString('kcu.`TABLE_NAME` = rc.`TABLE_NAME`', $this->pdo->queries[4]);
	}

	/**
	 * Exercise the full metadata-to-PHP path, including a named foreign key.
	 */
	public function testRunPreservesExplicitConstraintsAndSimpleInverseHelper(): void {
		$parent = 'db_metadata_inverse_parent';
		$child = 'db_metadata_inverse_child';
		$database = 'ofw_schema_metadata_spy';

		$this->pdo->setResponseForQuery(0, [
			[
				'table_name' => $parent,
				'table_comment' => '',
				'table_collation' => 'utf8mb4_bin'
			],
			[
				'table_name' => $child,
				'table_comment' => '',
				'table_collation' => 'utf8mb4_bin'
			]
		]);

		$this->pdo->setResponseForQuery(1, [
			$this->column('id', [
				'IS_NULLABLE' => 'NO',
				'EXTRA' => 'auto_increment'
			]),
			$this->timestampColumn('created_at', '', 3),
			$this->timestampColumn('updated_at', '', 3)
		]);

		$this->pdo->setResponseForQuery(2, [
			[
				'TABLE_SCHEMA' => $database,
				'TABLE_NAME' => $parent,
				'COLUMN_NAME' => 'id',
				'ORDINAL_POSITION' => 1,
				'EXTRA' => 'auto_increment'
			]
		]);

		$this->pdo->setResponseForQuery(3, [$this->indexRow('PRIMARY', 'id', true)]);

		$this->pdo->setResponseForQuery(4, [
			$this->column('id', [
				'IS_NULLABLE' => 'NO',
				'EXTRA' => 'auto_increment'
			]),
			$this->column('parent_id'),
			$this->timestampColumn('created_at', '', 3),
			$this->timestampColumn('updated_at', '', 3)
		]);

		$this->pdo->setResponseForQuery(5, [
			[
				'TABLE_SCHEMA' => $database,
				'TABLE_NAME' => $child,
				'COLUMN_NAME' => 'id',
				'ORDINAL_POSITION' => 1,
				'EXTRA' => 'auto_increment'
			]
		]);

		$this->pdo->setResponseForQuery(6, [
			$this->indexRow('PRIMARY', 'id', true),
			$this->indexRow('idx_parent', 'parent_id', false)
		]);

		$this->pdo->setResponseForQuery(7, [
			[
				'CONSTRAINT_SCHEMA' => $database,
				'TABLE_NAME' => $child,
				'CONSTRAINT_NAME' => 'fk_parent',
				'COLUMN_NAME' => 'parent_id',
				'CONSTRAINT_REFERENCED_TABLE_NAME' => $parent,
				'REFERENCED_TABLE_SCHEMA' => $database,
				'REFERENCED_TABLE_NAME' => $parent,
				'REFERENCED_COLUMN_NAME' => 'id',
				'ORDINAL_POSITION' => 1,
				'MATCH_OPTION' => 'NONE',
				'DELETE_RULE' => 'SET NULL',
				'UPDATE_RULE' => 'CASCADE'
			]
		]);

		$output = $this->runGenerator();

		self::assertStringContainsString('Generated DbMetadataInverseParent', $output);
		self::assertStringContainsString('Generated DbMetadataInverseChild', $output);

		$parent_model = $this->loadGeneratedModel('DbMetadataInverseParent');
		$child_model = $this->loadGeneratedModel('DbMetadataInverseChild');
		$schema = $child_model->getModel();

		self::assertSame(
			[
				[
					'name' => 'idx_parent',
					'columns' => ['parent_id'],
					'unique' => false
				]
			],
			$schema['table_indexes']
		);

		self::assertSame(
			[
				[
					'name' => 'fk_parent',
					'columns' => ['parent_id'],
					'referenced_table' => $parent,
					'referenced_columns' => ['id'],
					'on_delete' => 'SET NULL',
					'on_update' => 'CASCADE'
				]
			],
			$schema['table_foreign_keys']
		);

		self::assertEmpty($schema['fields']['parent_id']['ref']);

		$sql = $child_model->toSQL();

		self::assertStringContainsString('KEY `idx_parent` USING BTREE (`parent_id`)', $sql);

		self::assertStringContainsString(
			"ADD CONSTRAINT `fk_parent` FOREIGN KEY (`parent_id`) REFERENCES `{$parent}` (`id`) " .
				'ON DELETE SET NULL ON UPDATE CASCADE',
			$sql
		);

		self::assertStringNotContainsString('ADD KEY', $sql);

		self::assertTrue(method_exists($parent_model, 'getDbMetadataInverseChilds'));

		$parent_model->id = null;

		self::assertSame([], $parent_model->getDbMetadataInverseChilds());

		self::assertCount(8, $this->pdo->queries);

		$parent_model->setDbMetadataInverseChilds([$child_model]);

		self::assertSame([$child_model], $parent_model->getDbMetadataInverseChilds());

		self::assertCount(8, $this->pdo->queries);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function tableNameCollisions(): array {
		return [
			'underscore normalization' => ['db_metadata__collision', 'db_metadata_collision'],
			'case-insensitive PHP class names' => ['DbMetadata_Collision', 'dbmetadata_collision']
		];
	}

	#[DataProvider('tableNameCollisions')]
	public function testClassNameCollisionsAreRejectedBeforeGeneration(
		string $first_table,
		string $second_table
	): void {
		$this->pdo->setResponseForQuery(0, [
			[
				'table_name' => $first_table,
				'table_comment' => '',
				'table_collation' => 'utf8mb4_unicode_ci'
			],
			[
				'table_name' => $second_table,
				'table_comment' => '',
				'table_collation' => 'utf8mb4_unicode_ci'
			]
		]);

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage('produce conflicting PHP model class names');

		try {
			$this->runGenerator();
		} finally {
			self::assertCount(1, $this->pdo->queries);

			self::assertDirectoryDoesNotExist($this->project->getPath('src/Model'));
		}
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidMetadataCases(): array {
		return [
			'unsupported physical name' => [
				[
					'table_name' => 'invalid-table',
					'table_comment' => '',
					'table_collation' => 'utf8mb4_unicode_ci'
				],
				'cannot be represented by the ORM'
			],
			'invalid generated class identifier' => [
				[
					'table_name' => '_42records',
					'table_comment' => '',
					'table_collation' => 'utf8mb4_unicode_ci'
				],
				'cannot produce a valid PHP class identifier'
			],
			'missing table comment' => [
				[
					'table_name' => 'db_metadata_records',
					'table_collation' => 'utf8mb4_unicode_ci'
				],
				'Invalid database table metadata'
			],
			'invalid table comment' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => null,
					'table_collation' => 'utf8mb4_unicode_ci'
				],
				'Invalid database table metadata'
			],
			'missing table collation' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => ''
				],
				'Missing or invalid collation metadata'
			],
			'null table collation' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => null
				],
				'Missing or invalid collation metadata'
			],
			'invalid table collation type' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => 42
				],
				'Missing or invalid collation metadata'
			],
			'empty table collation' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => ''
				],
				'Invalid utf8mb4 collation'
			],
			'unsupported table character set' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => 'latin1_swedish_ci'
				],
				'Invalid utf8mb4 collation'
			],
			'unsafe table collation' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => 'utf8mb4_bin;'
				],
				'Invalid utf8mb4 collation'
			],
			'uppercase table collation' => [
				[
					'table_name' => 'db_metadata_records',
					'table_comment' => '',
					'table_collation' => 'UTF8MB4_BIN'
				],
				'Invalid utf8mb4 collation'
			]
		];
	}

	/**
	 * @param array<string, mixed> $metadata Invalid table metadata.
	 */
	#[DataProvider('invalidMetadataCases')]
	public function testInvalidMetadataPreventsPartialGeneration(
		array $metadata,
		string $message
	): void {
		$this->pdo->setResponseForQuery(0, [
			[
				'table_name' => 'db_metadata_valid_first_record',
				'table_comment' => '',
				'table_collation' => 'utf8mb4_unicode_ci'
			],
			$metadata
		]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage($message);

		try {
			$this->runGenerator();
		} finally {
			self::assertCount(1, $this->pdo->queries);

			self::assertDirectoryDoesNotExist($this->project->getPath('src/Model'));
		}
	}

	public function testExistingModelIsNotOverwritten(): void {
		$this->configureTable(
			'db_metadata_existing_records',
			'New database comment',
			'New column comment'
		);

		$model_path = $this->project->getPath('src/Model');

		if (!mkdir($model_path, 0755, true) && !is_dir($model_path)) {
			throw new RuntimeException('Could not create temporary model directory.');
		}

		$path = $this->project->getPath('src/Model/DbMetadataExistingRecords.php');

		$original = "<?php\n// Existing application model.\n";

		self::assertNotFalse(file_put_contents($path, $original, LOCK_EX));

		$output = $this->runGenerator();

		self::assertStringContainsString('Model already exists:', $output);

		self::assertSame($original, file_get_contents($path));
	}

	public function testPhysicalDefaultTableCollationRemainsExplicit(): void {
		$this->configureTable('db_metadata_default_collation_records', '', '', 'utf8mb4_unicode_ci');

		$this->runGenerator();

		$model = $this->loadGeneratedModel('DbMetadataDefaultCollationRecords');

		$schema = $model->getModel();

		self::assertSame('utf8mb4_unicode_ci', $schema['table_collation']);

		self::assertSame('utf8mb4_unicode_ci', $schema['fields']['label']['collation']);

		self::assertStringEndsWith(
			'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;',
			$model->toSQL()
		);
	}
}

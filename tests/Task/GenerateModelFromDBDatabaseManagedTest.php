<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use LogicException;
use ReflectionMethod;
use RuntimeException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tools\OBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromDBDatabaseManagedTest extends TestCase {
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

		$config->setDir('ofw_template', dirname(__DIR__, 2) . '/src/Assets/template/');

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
	 * Build synthetic generated column metadata.
	 *
	 * @param array<string, mixed> $overrides Metadata overrides.
	 *
	 * @return array<string, mixed>
	 */
	private function generatedColumn(
		string $name,
		string $mode = 'VIRTUAL GENERATED',
		array $overrides = []
	): array {
		return $this->column(
			$name,
			array_replace(
				[
					'IS_GENERATED' => 'ALWAYS',
					'GENERATION_EXPRESSION' => '`quantity` * 2',
					'EXTRA' => $mode
				],
				$overrides
			)
		);
	}

	/**
	 * Invoke a database metadata reader using simulated result rows.
	 *
	 * @param list<array<string, mixed>> $rows Metadata rows.
	 *
	 * @return array<array-key, mixed>
	 */
	private function queryMetadata(string $method_name, array $rows, mixed ...$arguments): array {
		$this->pdo->next_rows = $rows;

		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, $method_name);

		$result = $method->invoke($task, ...$arguments);

		self::assertIsArray($result);

		return $result;
	}

	/**
	 * @param list<array<string, mixed>> $rows Column metadata.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function readColumns(array $rows): array {
		return $this->queryMetadata('getColumns', $rows, 'generated_db_managed_records');
	}

	/**
	 * Verify introspection and PHP model generation.
	 */
	public function testGeneratedModelRoundTrip(): void {
		$expression = '`quantity` * `price`';

		$fields = $this->readColumns([
			$this->column('id', [
				'IS_NULLABLE' => 'NO',
				'EXTRA' => 'auto_increment'
			]),
			$this->column('quantity', [
				'COLUMN_DEFAULT_HEX' => bin2hex('2')
			]),
			$this->generatedColumn(
				'virtual_amount',
				overrides: [
					'DATA_TYPE' => 'decimal',
					'COLUMN_TYPE' => 'decimal(12,4)',
					'NUMERIC_PRECISION' => 12,
					'NUMERIC_SCALE' => 4,
					'GENERATION_EXPRESSION' => $expression,
					'COLUMN_COMMENT' => 'Calculated amount',
					'IS_NULLABLE' => 'NO'
				]
			),
			$this->generatedColumn('stored_identifier', 'STORED GENERATED', [
				'DATA_TYPE' => 'bigint',
				'COLUMN_TYPE' => 'bigint(20) unsigned',
				'NUMERIC_PRECISION' => 20
			]),
			$this->generatedColumn(
				'calculated_text',
				overrides: [
					'DATA_TYPE' => 'varchar',
					'COLUMN_TYPE' => 'varchar(100)',
					'CHARACTER_MAXIMUM_LENGTH' => 100,
					'COLUMN_DEFAULT_HEX' => bin2hex("'?'"),
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'COLLATION_NAME' => 'utf8mb4_general_ci'
				]
			),
			$this->generatedColumn('calculated_at', 'STORED GENERATED', [
				'DATA_TYPE' => 'datetime',
				'COLUMN_TYPE' => 'datetime(6)',
				'DATETIME_PRECISION' => 6
			]),
			$this->generatedColumn(
				'calculated_json',
				overrides: [
					'DATA_TYPE' => 'longtext',
					'COLUMN_TYPE' => 'longtext',
					'CHARACTER_SET_NAME' => 'utf8mb4',
					'COLLATION_NAME' => 'utf8mb4_bin',
					'HAS_JSON_VALID_CHECK' => 1,
					'COLUMN_DEFAULT_HEX' => bin2hex('NULL')
				]
			),
			$this->column('created_at', [
				'DATA_TYPE' => 'datetime',
				'COLUMN_TYPE' => 'datetime',
				'DATETIME_PRECISION' => 0
			]),
			$this->column('updated_at', [
				'DATA_TYPE' => 'datetime',
				'COLUMN_TYPE' => 'datetime(3)',
				'DATETIME_PRECISION' => 3
			])
		]);

		self::assertCount(1, $this->pdo->queries);

		self::assertStringContainsString('c.`IS_GENERATED`', $this->pdo->lastSql());

		$by_name = array_column($fields, null, 'name');

		$managed_fields = [
			'virtual_amount',
			'stored_identifier',
			'calculated_text',
			'calculated_at',
			'calculated_json'
		];

		foreach ($managed_fields as $name) {
			self::assertSame('OField', $by_name[$name]['decorator']);
			self::assertTrue($by_name[$name]['database_managed']);

			self::assertArrayNotHasKey('default', $by_name[$name]);

			self::assertArrayNotHasKey('generation_expression', $by_name[$name]);
		}

		self::assertSame('OField::VIRTUAL', $by_name['virtual_amount']['generated']);

		self::assertSame('OField::STORED', $by_name['stored_identifier']['generated']);

		self::assertFalse($by_name['virtual_amount']['nullable']);

		self::assertSame('Calculated amount', $by_name['virtual_amount']['comment']);

		self::assertSame(12, $by_name['virtual_amount']['precision']);
		self::assertSame(4, $by_name['virtual_amount']['scale']);
		self::assertTrue($by_name['stored_identifier']['unsigned']);
		self::assertSame(100, $by_name['calculated_text']['max']);
		self::assertSame('utf8mb4_general_ci', $by_name['calculated_text']['collation']);

		self::assertArrayNotHasKey('collation', $by_name['calculated_json']);
		self::assertSame(6, $by_name['calculated_at']['timestamp_precision']);
		self::assertSame('OField::JSON', $by_name['calculated_json']['type']);
		self::assertSame(2, $by_name['quantity']['default']);

		self::assertArrayNotHasKey('database_managed', $by_name['quantity']);

		$definition = $this->queryMetadata(
			'getPK',
			[
				[
					'COLUMN_NAME' => 'id',
					'EXTRA' => 'auto_increment'
				]
			],
			[
				'name' => 'generated_db_managed_records',
				'fields' => $fields
			]
		);

		$class_name = 'GeneratedDbManagedRecords';

		$path = $this->project->getPath($class_name . '.php');

		self::assertSame(
			'ok',
			OBuild::addModelClass([
				'table_name' => $class_name,
				'class_file' => $path,
				'fields' => $definition['fields'],
				'refs' => []
			])
		);

		$source = file_get_contents($path);

		self::assertIsString($source);

		self::assertStringContainsString('generated: OField::VIRTUAL', $source);

		self::assertStringContainsString('generated: OField::STORED', $source);

		self::assertStringNotContainsString($expression, $source);

		self::assertStringNotContainsString('generation_expression', $source);

		require_once $path;

		$qualified_class = 'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

		$document = ' { "amount": 12.3400 } ';

		$model = $qualified_class::from([
			'id' => 7,
			'quantity' => 2,
			'virtual_amount' => '12.34',
			'stored_identifier' => '18446744073709551615',
			'calculated_text' => 'Calculated 🚀',
			'calculated_at' => '2026-12-28 15:30:45.123456',
			'calculated_json' => $document
		]);

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel();

		self::assertSame('utf8mb4_general_ci', $schema['fields']['calculated_text']['collation']);

		self::assertNull($schema['fields']['calculated_json']['collation']);

		self::assertSame($managed_fields, $schema['database_managed_fields']);

		self::assertSame(OField::VIRTUAL, $schema['fields']['virtual_amount']['generated']);

		self::assertSame(OField::STORED, $schema['fields']['stored_identifier']['generated']);

		foreach ($managed_fields as $name) {
			self::assertTrue($schema['fields'][$name]['database_managed']);

			self::assertNull($schema['fields'][$name]['default']);
		}

		self::assertSame('12.3400', $model->get('virtual_amount'));

		self::assertSame('18446744073709551615', $model->get('stored_identifier'));

		self::assertSame('Calculated 🚀', $model->get('calculated_text'));

		self::assertSame('2026-12-28 15:30:45.123456', $model->toArray()['calculated_at']);

		self::assertSame('2026-12-28 15:30:45.123456', $model->get('calculated_at', 'Y-m-d H:i:s.u'));

		self::assertSame($document, $model->get('calculated_json'));

		self::assertFalse($schema['fields']['quantity']['database_managed']);

		$this->expectException(LogicException::class);

		$this->expectExceptionMessage('Cannot generate SQL for database-managed field');

		$model->toSQL();
	}

	/**
	 * Do not infer database management from ordinary defaults or EXTRA flags.
	 */
	public function testOrdinaryColumnRemainsCompatible(): void {
		$fields = $this->readColumns([
			$this->column('processed_at', [
				'DATA_TYPE' => 'datetime',
				'COLUMN_TYPE' => 'datetime(3)',
				'DATETIME_PRECISION' => 3,
				'COLUMN_DEFAULT_HEX' => bin2hex('current_timestamp(3)'),
				'EXTRA' => 'on update current_timestamp(3)'
			])
		]);

		self::assertSame('OField::DATETIME', $fields[0]['type']);

		self::assertSame(OField::CURRENT_TIMESTAMP, $fields[0]['default']);

		self::assertArrayNotHasKey('database_managed', $fields[0]);
		self::assertArrayNotHasKey('generated', $fields[0]);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidGenerationMetadataProvider(): array {
		return [
			'missing generation flag' => [
				['IS_GENERATED' => null],
				'Missing or invalid generation metadata'
			],
			'missing extra' => [['EXTRA' => null], 'Missing or invalid generation metadata'],
			'invalid expression type' => [
				['GENERATION_EXPRESSION' => false],
				'Invalid generation expression metadata'
			],
			'unknown generation flag' => [
				['IS_GENERATED' => 'UNKNOWN'],
				'Inconsistent generation metadata'
			],
			'ordinary column with expression' => [
				['GENERATION_EXPRESSION' => '1 + 1'],
				'Inconsistent generation metadata'
			],
			'ordinary column with generated extra' => [
				['EXTRA' => 'VIRTUAL GENERATED'],
				'Inconsistent generation metadata'
			],
			'generated column without expression' => [
				[
					'IS_GENERATED' => 'ALWAYS',
					'EXTRA' => 'STORED GENERATED'
				],
				'Inconsistent generation metadata'
			],
			'unknown generated mode' => [
				[
					'IS_GENERATED' => 'ALWAYS',
					'GENERATION_EXPRESSION' => '1 + 1',
					'EXTRA' => 'GENERATED'
				],
				'Unsupported generated column mode'
			],
			'invisible generated column' => [
				[
					'IS_GENERATED' => 'ALWAYS',
					'GENERATION_EXPRESSION' => '1 + 1',
					'EXTRA' => 'VIRTUAL GENERATED, INVISIBLE'
				],
				'Unsupported generated column mode'
			],
			'row start' => [
				[
					'IS_GENERATED' => 'ALWAYS',
					'GENERATION_EXPRESSION' => 'ROW START',
					'EXTRA' => 'STORED GENERATED'
				],
				'System-versioned field'
			],
			'row end' => [
				[
					'IS_GENERATED' => 'ALWAYS',
					'GENERATION_EXPRESSION' => 'ROW END',
					'EXTRA' => 'STORED GENERATED'
				],
				'System-versioned field'
			]
		];
	}

	#[DataProvider('invalidGenerationMetadataProvider')]
	public function testInvalidGenerationMetadataIsRejected(array $overrides, string $message): void {
		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage($message);

		$this->readColumns([$this->column('calculated', $overrides)]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function automaticTimestampProvider(): array {
		return [
			'created' => ['created_at'],
			'updated' => ['updated_at'],
			'deleted' => ['deleted_at']
		];
	}

	#[DataProvider('automaticTimestampProvider')]
	public function testGeneratedAutomaticTimestampIsRejected(string $name): void {
		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage(
			"Automatic timestamp field '{$name}' cannot be a generated column"
		);

		$this->readColumns([
			$this->generatedColumn(
				$name,
				overrides: [
					'DATA_TYPE' => 'datetime',
					'COLUMN_TYPE' => 'datetime(3)',
					'DATETIME_PRECISION' => 3
				]
			)
		]);
	}

	public function testUnsupportedGeneratedTypeIsRejected(): void {
		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage("Database type 'blob' for field 'calculated'");

		$this->readColumns([
			$this->generatedColumn(
				'calculated',
				overrides: [
					'DATA_TYPE' => 'blob',
					'COLUMN_TYPE' => 'blob'
				]
			)
		]);
	}

	public function testGeneratedPrimaryKeyIsRejected(): void {
		$fields = $this->readColumns([$this->generatedColumn('calculated')]);

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage(
			"Database-managed field 'calculated' cannot be used as a primary key"
		);

		$this->queryMetadata(
			'getPK',
			[
				[
					'COLUMN_NAME' => 'calculated',
					'EXTRA' => 'VIRTUAL GENERATED'
				]
			],
			[
				'name' => 'generated_db_managed_records',
				'fields' => $fields
			]
		);
	}

	/**
	 * @return array<string, array{bool, string}>
	 */
	public static function generatedReferenceProvider(): array {
		return [
			'generated source' => [true, 'cannot use generated column'],
			'generated target' => [false, 'cannot be referenced by a foreign key']
		];
	}

	#[DataProvider('generatedReferenceProvider')]
	public function testGeneratedForeignKeyIsRejected(bool $generated_source, string $message): void {
		$generated_fields = $this->readColumns([
			$this->generatedColumn('generated_value', 'STORED GENERATED')
		]);

		$ordinary_fields = $this->readColumns([$this->column('ordinary_value')]);

		$models = [
			[
				'name' => 'generated_records',
				'fields' => $generated_fields
			],
			[
				'name' => 'ordinary_records',
				'fields' => $ordinary_fields
			]
		];

		$ref = $generated_source
			? [
				'TABLE_NAME' => 'generated_records',
				'COLUMN_NAME' => 'generated_value',
				'REFERENCED_TABLE_NAME' => 'ordinary_records',
				'REFERENCED_COLUMN_NAME' => 'ordinary_value'
			]
			: [
				'TABLE_NAME' => 'ordinary_records',
				'COLUMN_NAME' => 'ordinary_value',
				'REFERENCED_TABLE_NAME' => 'generated_records',
				'REFERENCED_COLUMN_NAME' => 'generated_value'
			];

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage($message);

		$ref = array_merge($ref, [
			'CONSTRAINT_SCHEMA' => 'test_db',
			'REFERENCED_TABLE_SCHEMA' => 'test_db',
			'CONSTRAINT_NAME' => 'fk_generated',
			'CONSTRAINT_REFERENCED_TABLE_NAME' => $ref['REFERENCED_TABLE_NAME'],
			'ORDINAL_POSITION' => 1,
			'MATCH_OPTION' => 'NONE',
			'DELETE_RULE' => 'RESTRICT',
			'UPDATE_RULE' => 'RESTRICT'
		]);

		$this->queryMetadata('getForeignKeys', [$ref], $models);
	}
}

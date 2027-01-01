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

final class GenerateModelFromDBTextTypeTest extends TestCase {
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
	 * @return array<string, mixed>
	 */
	private function column(
		string $name,
		string $data_type,
		string $column_type,
		int|string|null $maximum_length = null,
		?string $default = null,
		bool $nullable = true,
		?int $datetime_precision = null,
		string $collation = 'utf8mb4_unicode_ci'
	): array {
		$is_textual = in_array(
			strtolower($data_type),
			['char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext'],
			true
		);

		return [
			'COLUMN_NAME' => $name,
			'COLUMN_COMMENT' => '',
			'COLUMN_DEFAULT_HEX' => $default === null ? null : strtoupper(bin2hex($default)),
			'COLUMN_DEFAULT_CHARSET' => 'utf8mb3',
			'IS_NULLABLE' => $nullable ? 'YES' : 'NO',
			'DATA_TYPE' => $data_type,
			'COLUMN_TYPE' => $column_type,
			'CHARACTER_MAXIMUM_LENGTH' => $maximum_length,
			'CHARACTER_SET_NAME' => $is_textual ? 'utf8mb4' : null,
			'COLLATION_NAME' => $is_textual ? $collation : null,
			'NUMERIC_PRECISION' => null,
			'NUMERIC_SCALE' => null,
			'DATETIME_PRECISION' => $datetime_precision,
			'IS_GENERATED' => 'NEVER',
			'EXTRA' => '',
			'GENERATION_EXPRESSION' => ''
		];
	}

	/**
	 * Read synthetic column metadata through the actual task.
	 *
	 * @param list<array<string, mixed>> $rows
	 *
	 * @return list<array<string, mixed>>
	 */
	private function readColumns(array $rows): array {
		$this->pdo->next_rows = $rows;

		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, 'getColumns');

		$result = $method->invoke($task, 'generated_db_text_contract_for_test');

		self::assertIsArray($result);

		return $result;
	}

	/**
	 * Apply synthetic primary key metadata.
	 *
	 * @param list<array<string, mixed>> $fields
	 * @param list<array{COLUMN_NAME: string, EXTRA: string}> $keys
	 *
	 * @return array<string, mixed>
	 */
	private function applyPrimaryKeys(array $fields, array $keys): array {
		$this->pdo->next_rows = $keys;

		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, 'getPK');

		$result = $method->invoke($task, [
			'name' => 'generated_db_text_contract_for_test',
			'fields' => $fields
		]);

		self::assertIsArray($result);

		return $result;
	}

	/**
	 * Apply synthetic foreign key metadata.
	 *
	 * @param list<array<string, mixed>> $models
	 * @param list<array<string, mixed>> $refs
	 *
	 * @return list<array<string, mixed>>
	 */
	private function applyReferences(array $models, array $refs): array {
		$this->pdo->next_rows = $refs;

		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, 'getForeignKeys');

		$result = $method->invoke($task, $models);

		self::assertIsArray($result);

		return $result;
	}

	/**
	 * Verify metadata-to-PHP-to-SQL generation for textual fields.
	 */
	public function testTextualModelRoundTrip(): void {
		$tiny_default = str_repeat('🚀', 63) . 'abc';

		$medium_default = str_repeat('á', 256);

		$fields = $this->readColumns([
			$this->column(
				'id',
				'CHAR',
				'CHAR(4)',
				maximum_length: '4',
				nullable: false,
				collation: 'utf8mb4_bin'
			),
			$this->column('fixed_text', 'char', 'char(255)', maximum_length: 255, default: "'á🚀'"),
			$this->column(
				'variable_text',
				'varchar',
				'varchar(4)',
				maximum_length: '4',
				default: "'aé🚀ñ'"
			),
			$this->column(
				'tiny_text',
				'tinytext',
				'tinytext',
				maximum_length: '255',
				default: "'" . $tiny_default . "'"
			),
			$this->column(
				'medium_text',
				'mediumtext',
				'mediumtext',
				maximum_length: '16777215',
				default: "'" . $medium_default . "'"
			),
			$this->column(
				'long_text',
				'longtext',
				'longtext',
				maximum_length: '4294967295',
				default: "'O''Reilly 🚀'",
				collation: 'utf8mb4_general_ci'
			),
			$this->column(
				'escaped_text',
				'mediumtext',
				'mediumtext',
				default: "convert(unhex('433A5C746D705C66696C65') using utf8mb4)"
			),
			$this->column('empty_text', 'tinytext', 'tinytext', default: "''"),
			$this->column('null_text', 'mediumtext', 'mediumtext', default: 'NULL'),
			$this->column('literal_null_text', 'longtext', 'longtext', default: "'NULL'"),
			$this->column(
				'legacy_sql_text',
				'text',
				'text',
				maximum_length: '65535',
				default: "'Legacy'"
			),
			$this->column('created_at', 'datetime', 'datetime', datetime_precision: 0),
			$this->column('updated_at', 'datetime', 'datetime', datetime_precision: 0)
		]);

		$definition = $this->applyPrimaryKeys($fields, [
			[
				'COLUMN_NAME' => 'id',
				'EXTRA' => ''
			]
		]);

		$by_name = array_column($definition['fields'], null, 'name');

		self::assertSame('OPK', $by_name['id']['decorator']);

		self::assertSame('OField::CHAR', $by_name['id']['type']);

		self::assertSame('string', $by_name['id']['attribute_type']);

		self::assertFalse($by_name['id']['incr']);

		self::assertSame(4, $by_name['id']['max']);

		self::assertSame('utf8mb4_bin', $by_name['id']['collation']);

		self::assertSame('utf8mb4_general_ci', $by_name['long_text']['collation']);

		self::assertSame('utf8mb4_unicode_ci', $by_name['variable_text']['collation']);

		foreach (
			[
				'tiny_text',
				'medium_text',
				'long_text',
				'empty_text',
				'null_text',
				'literal_null_text',
				'legacy_sql_text'
			]
			as $field
		) {
			self::assertArrayNotHasKey('max', $by_name[$field]);
		}

		self::assertArrayNotHasKey('default', $by_name['null_text']);

		self::assertSame('OField::LONGTEXT', $by_name['legacy_sql_text']['type']);

		$short_class_name = 'GeneratedDbTextContractForTest';

		$path = $this->project->getPath($short_class_name . '.php');

		self::assertSame(
			'ok',
			OBuild::addModelClass([
				'table_name' => $short_class_name,
				'class_file' => $path,
				'fields' => $definition['fields'],
				'refs' => []
			])
		);

		self::assertFileExists($path);

		$source = file_get_contents($path);

		self::assertIsString($source);

		self::assertStringNotContainsString('type: OField::TEXT,', $source);

		require_once $path;

		$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

		$model = new $class_name();

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel()['fields'];

		self::assertSame('utf8mb4_bin', $schema['id']['collation']);

		self::assertSame('utf8mb4_general_ci', $schema['long_text']['collation']);

		self::assertSame('utf8mb4_unicode_ci', $schema['variable_text']['collation']);

		self::assertNull($schema['created_at']['collation']);

		self::assertNull($schema['updated_at']['collation']);

		$expected_types = [
			'id' => OField::CHAR,
			'fixed_text' => OField::CHAR,
			'variable_text' => OField::VARCHAR,
			'tiny_text' => OField::TINYTEXT,
			'medium_text' => OField::MEDIUMTEXT,
			'long_text' => OField::LONGTEXT,
			'legacy_sql_text' => OField::LONGTEXT,
			'escaped_text' => OField::MEDIUMTEXT
		];

		foreach ($expected_types as $field => $type) {
			self::assertSame($type, $schema[$field]['type']);
		}

		$expected_defaults = [
			'fixed_text' => 'á🚀',
			'variable_text' => 'aé🚀ñ',
			'tiny_text' => $tiny_default,
			'medium_text' => $medium_default,
			'long_text' => "O'Reilly 🚀",
			'empty_text' => '',
			'null_text' => null,
			'literal_null_text' => 'NULL',
			'legacy_sql_text' => 'Legacy',
			'escaped_text' => 'C:\\tmp\\file'
		];

		foreach ($expected_defaults as $field => $default) {
			self::assertSame($default, $schema[$field]['default']);
		}

		self::assertSame(255, $schema['tiny_text']['max']);

		self::assertSame(16777215, $schema['medium_text']['max']);

		self::assertSame(
			OTextType::getMaximumByteLength(OField::LONGTEXT),
			$schema['long_text']['max']
		);

		$sql = $model->toSQL();

		$expected_sql = [
			'`id` CHAR(4) COLLATE utf8mb4_bin NOT NULL',
			'`fixed_text` CHAR(255)',
			'`variable_text` VARCHAR(4)',
			'`tiny_text` TINYTEXT COLLATE utf8mb4_unicode_ci',
			'`medium_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci',
			"`long_text` LONGTEXT COLLATE utf8mb4_general_ci DEFAULT 'O''Reilly 🚀'",
			"`empty_text` TINYTEXT COLLATE utf8mb4_unicode_ci DEFAULT ''",
			"`literal_null_text` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT 'NULL'",
			'`legacy_sql_text` LONGTEXT',
			'PRIMARY KEY (`id`)',
			"`escaped_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('433A5C746D705C66696C65') USING utf8mb4))"
		];

		foreach ($expected_sql as $sql_definition) {
			self::assertStringContainsString($sql_definition, $sql);
		}

		self::assertStringNotContainsString('AUTO_INCREMENT', $sql);

		$record = $class_name::from([
			'id' => 'á🚀'
		]);

		self::assertSame('á🚀', $record->id);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     string,
	 *     int|string|null,
	 *     ?string,
	 *     string
	 * }>
	 */
	public static function invalidColumnProvider(): array {
		return [
			'CHAR missing length' => ['char', 'char(4)', null, null, 'valid maximum length'],
			'CHAR zero length' => ['char', 'char(0)', 0, null, 'valid maximum length'],
			'CHAR excessive length' => [
				'char',
				'char(256)',
				256,
				null,
				'maximum length greater than 255'
			],
			'CHAR malformed length' => ['char', 'char(4)', '4abc', null, 'valid maximum length'],
			'VARCHAR missing length' => ['varchar', 'varchar(4)', null, null, 'valid maximum length'],
			'VARCHAR invalid numeric length' => [
				'varchar',
				'varchar(4)',
				'99999999999999999999999',
				null,
				'valid maximum length'
			],
			'CHAR inconsistent metadata' => [
				'char',
				'char(5)',
				4,
				null,
				'unsupported textual column definition'
			],
			'compressed LONGTEXT' => [
				'longtext',
				'longtext compressed',
				null,
				null,
				'unsupported textual column definition'
			],
			'CHAR default overflow' => ['char', 'char(2)', 2, "'🚀áé'", 'longer than 2 characters'],
			'VARCHAR default overflow' => [
				'varchar',
				'varchar(2)',
				2,
				"'🚀áé'",
				'longer than 2 characters'
			],
			'TINYTEXT default overflow' => [
				'tinytext',
				'tinytext',
				null,
				"'" . str_repeat('🚀', 64) . "'",
				'longer than 255 bytes'
			],
			'MEDIUMTEXT invalid UTF-8' => ['mediumtext', 'mediumtext', null, "'\xC3\x28'", 'valid UTF-8'],
			'LONGTEXT SQL expression' => [
				'longtext',
				'longtext',
				null,
				'uuid()',
				'cannot be represented as an ORM default value'
			],
			'LONGTEXT quoted expression' => [
				'longtext',
				'longtext',
				null,
				"'one' || 'two'",
				'cannot be represented as an ORM default value'
			],
			'TINYTEXT invalid literal' => [
				'tinytext',
				'tinytext',
				null,
				"'one'two'",
				'cannot be represented as an ORM default value'
			],
			'LONGTEXT odd encoded default' => [
				'longtext',
				'longtext',
				null,
				"convert(unhex('ABC') using utf8mb4)",
				'cannot be represented as an ORM default value'
			],
			'LONGTEXT malformed encoded default' => [
				'longtext',
				'longtext',
				null,
				"convert(unhex('XYZ') using utf8mb4)",
				'cannot be represented as an ORM default value'
			],
			'LONGTEXT unsupported default charset' => [
				'longtext',
				'longtext',
				null,
				"convert(unhex('4142') using latin1)",
				'cannot be represented as an ORM default value'
			],
			'LONGTEXT nested default expression' => [
				'longtext',
				'longtext',
				null,
				"convert(unhex(concat('41', '42')) using utf8mb4)",
				'cannot be represented as an ORM default value'
			]
		];
	}

	/**
	 * Verify rejection of unsupported or inconsistent text metadata.
	 */
	#[DataProvider('invalidColumnProvider')]
	public function testInvalidColumnMetadataIsRejected(
		string $data_type,
		string $column_type,
		int|string|null $maximum_length,
		?string $default,
		string $message
	): void {
		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage($message);

		$this->readColumns([
			$this->column(
				'value',
				$data_type,
				$column_type,
				maximum_length: $maximum_length,
				default: $default
			)
		]);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     string,
	 *     ?int,
	 *     string,
	 *     string
	 * }>
	 */
	public static function invalidPrimaryKeyProvider(): array {
		return [
			'TINYTEXT' => ['tinytext', 'tinytext', null, '', 'cannot use OField::TINYTEXT'],
			'MEDIUMTEXT' => ['mediumtext', 'mediumtext', null, '', 'cannot use OField::MEDIUMTEXT'],
			'LONGTEXT' => ['longtext', 'longtext', null, '', 'cannot use OField::LONGTEXT'],
			'CHAR auto-increment' => [
				'char',
				'char(4)',
				4,
				'auto_increment',
				'must use an integer ORM field type'
			]
		];
	}

	#[DataProvider('invalidPrimaryKeyProvider')]
	public function testInvalidTextualPrimaryKeysAreRejected(
		string $data_type,
		string $column_type,
		?int $maximum_length,
		string $extra,
		string $message
	): void {
		$fields = $this->readColumns([
			$this->column(
				'id',
				$data_type,
				$column_type,
				maximum_length: $maximum_length,
				nullable: false
			)
		]);

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage($message);

		$this->applyPrimaryKeys($fields, [
			[
				'COLUMN_NAME' => 'id',
				'EXTRA' => $extra
			]
		]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function byteLimitedTypeProvider(): array {
		return [
			'TINYTEXT' => ['tinytext'],
			'MEDIUMTEXT' => ['mediumtext'],
			'LONGTEXT' => ['longtext']
		];
	}

	#[DataProvider('byteLimitedTypeProvider')]
	public function testByteLimitedForeignKeysAreRejected(string $type): void {
		$fields = $this->readColumns([$this->column('parent_id', $type, $type)]);

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage("cannot use column 'parent_id'");

		$this->applyReferences(
			[
				[
					'name' => 'child_records',
					'fields' => $fields
				],
				[
					'name' => 'parent_records',
					'fields' => [
						[
							'name' => 'id',
							'decorator' => 'OPK',
							'type' => 'OField::CHAR'
						]
					]
				]
			],
			[$this->foreignKeyRow()]
		);
	}

	/**
	 * Build physical foreign key metadata for a child-to-parent relationship.
	 *
	 * @return array<string, mixed>
	 */
	private function foreignKeyRow(): array {
		return [
			'CONSTRAINT_SCHEMA' => 'test_db',
			'TABLE_NAME' => 'child_records',
			'CONSTRAINT_NAME' => 'fk_parent',
			'COLUMN_NAME' => 'parent_id',
			'CONSTRAINT_REFERENCED_TABLE_NAME' => 'parent_records',
			'REFERENCED_TABLE_SCHEMA' => 'test_db',
			'REFERENCED_TABLE_NAME' => 'parent_records',
			'REFERENCED_COLUMN_NAME' => 'id',
			'ORDINAL_POSITION' => 1,
			'MATCH_OPTION' => 'NONE',
			'DELETE_RULE' => 'RESTRICT',
			'UPDATE_RULE' => 'CASCADE'
		];
	}

	/**
	 * Verify that canonical CHAR fields retain valid table-level references.
	 */
	public function testCharForeignKeyIsPreserved(): void {
		$fields = $this->readColumns([
			$this->column('parent_id', 'char', 'char(4)', maximum_length: 4, collation: 'utf8mb4_bin')
		]);

		$models = $this->applyReferences(
			[
				[
					'name' => 'child_records',
					'fields' => $fields,
					'indexes' => [
						[
							'name' => 'idx_parent',
							'columns' => ['parent_id'],
							'unique' => false
						]
					]
				],
				[
					'name' => 'parent_records',
					'fields' => [
						[
							'name' => 'id',
							'decorator' => 'OPK',
							'type' => 'OField::CHAR',
							'max' => 4,
							'collation' => 'utf8mb4_bin'
						]
					]
				]
			],
			[$this->foreignKeyRow()]
		);

		$field = $models[0]['fields'][0];

		self::assertSame('OField::CHAR', $field['type']);

		self::assertSame(4, $field['max']);

		self::assertEmpty($field['ref'] ?? '');

		self::assertSame('utf8mb4_bin', $field['collation']);

		self::assertSame(
			[
				[
					'name' => 'fk_parent',
					'columns' => ['parent_id'],
					'referenced_table' => 'parent_records',
					'referenced_columns' => ['id'],
					'on_delete' => 'RESTRICT',
					'on_update' => 'CASCADE'
				]
			],
			$models[0]['foreign_keys']
		);
	}

	/**
	 * Provide potentially lossy textual defaults.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function textualDefaultRecoveryProvider(): array {
		return [
			'CHAR' => [OField::CHAR, 'é雪?x', 'é雪🚀x'],
			'VARCHAR' => [OField::VARCHAR, 'A?B', 'A🚀B'],
			'TINYTEXT' => [OField::TINYTEXT, 'Hello ?', 'Hello 🚀'],
			'MEDIUMTEXT' => [OField::MEDIUMTEXT, 'Text ?', 'Text 🚀'],
			'LONGTEXT' => [OField::LONGTEXT, '? and ?', '🚀 and 🌌'],
			'literal question mark' => [OField::VARCHAR, 'What?', 'What?']
		];
	}

	/**
	 * Verify safe recovery through read-only native default queries.
	 */
	#[DataProvider('textualDefaultRecoveryProvider')]
	public function testAmbiguousTextualDefaultsAreRecovered(
		string $type,
		string $metadata,
		string $expected
	): void {
		$task = new GenerateModelFromDBTask();

		$db_name = new ReflectionProperty($task, 'db_name');

		$db_name->setValue($task, 'test_db');

		$this->pdo->next_rows = [
			[
				'default_hex' => strtoupper(bin2hex($expected))
			]
		];

		$method = new ReflectionMethod($task, 'recoverTextualColumnDefault');

		self::assertSame(
			$expected,
			$method->invoke($task, 'text_records', 'value', $type, $metadata, 'utf8mb3')
		);

		self::assertCount(1, $this->pdo->queries);

		$sql = $this->pdo->lastSql();

		self::assertStringContainsString('DEFAULT(t.`value`)', $sql);

		self::assertStringContainsString('`test_db`.`text_records` AS t', $sql);

		if (OTextType::isCharacterType($type)) {
			self::assertStringContainsString('LIMIT 1', $sql);

			self::assertStringNotContainsString('LEFT JOIN', $sql);
		} else {
			self::assertStringContainsString('LEFT JOIN', $sql);

			self::assertStringContainsString('ON 1 = 0', $sql);
		}
	}

	/**
	 * Provide missing, malformed or inconsistent recovery results.
	 *
	 * @return array<string, array{list<array<string, mixed>>}>
	 */
	public static function unrecoverableTextDefaultProvider(): array {
		return [
			'empty table' => [[]],
			'unavailable default' => [[['default_hex' => null]]],
			'missing result metadata' => [[['unexpected_column' => '41']]],
			'invalid hexadecimal result' => [[['default_hex' => 'XYZ']]],
			'inconsistent default' => [
				[
					[
						'default_hex' => strtoupper(bin2hex('different'))
					]
				]
			]
		];
	}

	/**
	 * Verify that potentially corrupted defaults are never accepted.
	 *
	 * @param list<array<string, mixed>> $rows Native result rows.
	 */
	#[DataProvider('unrecoverableTextDefaultProvider')]
	public function testUnrecoverableTextualDefaultsAreRejected(array $rows): void {
		$task = new GenerateModelFromDBTask();

		$db_name = new ReflectionProperty($task, 'db_name');

		$db_name->setValue($task, 'test_db');

		$this->pdo->next_rows = $rows;

		$method = new ReflectionMethod($task, 'recoverTextualColumnDefault');

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage("Cannot safely recover textual default for 'text_records.value'");

		$method->invoke($task, 'text_records', 'value', OField::VARCHAR, 'A?B', 'utf8mb3');
	}

	/**
	 * Verify that complete UTF-8 metadata does not require table access.
	 */
	public function testUtf8mb4DefaultDoesNotRequireRecovery(): void {
		$column = $this->column('value', 'varchar', 'varchar(4)', maximum_length: 4, default: "'🚀?'");

		$column['COLUMN_DEFAULT_CHARSET'] = 'utf8mb4';

		$fields = $this->readColumns([$column]);

		self::assertSame('🚀?', $fields[0]['default']);

		self::assertCount(1, $this->pdo->queries);
	}

	/**
	 * Verify that ordinary utf8mb3 metadata requires no additional query.
	 */
	public function testUnambiguousDefaultDoesNotRequireRecovery(): void {
		$fields = $this->readColumns([
			$this->column('value', 'varchar', 'varchar(4)', maximum_length: 4, default: "'é雪'")
		]);

		self::assertSame('é雪', $fields[0]['default']);

		self::assertCount(1, $this->pdo->queries);
	}

	/**
	 * Verify that encoded defaults remain exact without querying
	 * physical records in the database.
	 */
	public function testEncodedTextDefaultDoesNotRequireRecovery(): void {
		$fields = $this->readColumns([
			$this->column(
				'value',
				'varchar',
				'varchar(4)',
				maximum_length: 4,
				default: "convert(unhex('413F5C42') using utf8mb4)"
			)
		]);

		self::assertSame('A?\\B', $fields[0]['default']);

		self::assertCount(1, $this->pdo->queries);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidColumnCollationProvider(): array {
		return [
			'missing character set' => [
				['CHARACTER_SET_NAME' => null],
				'Missing or invalid character set or collation metadata'
			],
			'missing collation' => [
				['COLLATION_NAME' => null],
				'Missing or invalid character set or collation metadata'
			],
			'invalid collation type' => [
				['COLLATION_NAME' => 42],
				'Missing or invalid character set or collation metadata'
			],
			'unsupported latin1 charset' => [
				[
					'CHARACTER_SET_NAME' => 'latin1',
					'COLLATION_NAME' => 'latin1_swedish_ci'
				],
				"Unsupported character set 'latin1'"
			],
			'unsupported utf8mb3 charset' => [
				[
					'CHARACTER_SET_NAME' => 'utf8mb3',
					'COLLATION_NAME' => 'utf8mb3_general_ci'
				],
				"Unsupported character set 'utf8mb3'"
			],
			'inconsistent charset and collation' => [
				['COLLATION_NAME' => 'latin1_swedish_ci'],
				'Invalid utf8mb4 collation'
			],
			'empty collation' => [['COLLATION_NAME' => ''], 'Invalid utf8mb4 collation'],
			'unsafe collation' => [['COLLATION_NAME' => 'utf8mb4_bin;'], 'Invalid utf8mb4 collation'],
			'collation with trailing newline' => [
				['COLLATION_NAME' => "utf8mb4_bin\n"],
				'Invalid utf8mb4 collation'
			]
		];
	}

	/**
	 * Verify that unsupported physical collation metadata
	 * is never silently replaced with the historical default.
	 *
	 * @param array<string, mixed> $overrides Invalid column metadata.
	 * @param string $message Expected error message.
	 */
	#[DataProvider('invalidColumnCollationProvider')]
	public function testInvalidColumnCollationMetadataIsRejected(
		array $overrides,
		string $message
	): void {
		$column = array_replace(
			$this->column('value', 'varchar', 'varchar(64)', maximum_length: 64),
			$overrides
		);

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage($message);

		$this->readColumns([$column]);
	}
}

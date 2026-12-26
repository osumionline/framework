<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class GenerateModelFromDBTaskTest extends TestCase {
	/**
	 * Invoke the pure COLUMN_DEFAULT parser.
	 *
	 * @param string $field_name Field name.
	 * @param string $attribute_type PHP field type.
	 * @param mixed $column_default Raw MariaDB COLUMN_DEFAULT value.
	 * @param string|null $field_type ORM field type when relevant.
	 * @param bool $unsigned Whether the numeric field is unsigned.
	 * @param int|null $precision DECIMAL precision when applicable.
	 * @param int|null $scale DECIMAL scale when applicable.
	 *
	 * @return string|int|float|bool|null Parsed default.
	 */
	private function parseColumnDefault(
		string $field_name,
		string $attribute_type,
		mixed $column_default,
		?string $field_type = null,
		bool $unsigned = false,
		?int $precision = null,
		?int $scale = null
	): string|int|float|bool|null {
		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, 'parseColumnDefault');

		/** @var string|int|float|bool|null $result */
		$result = $method->invoke(
			$task,
			$field_name,
			$attribute_type,
			$column_default,
			$field_type,
			0,
			$unsigned,
			$precision,
			$scale
		);

		return $result;
	}

	/**
	 * Test supported MariaDB default representations.
	 *
	 * @param string $attribute_type PHP property type.
	 * @param mixed $column_default Raw MariaDB default.
	 * @param string|int|float|bool|null $expected Expected PHP value.
	 *
	 * @return void
	 */
	#[DataProvider('columnDefaultProvider')]
	public function testColumnDefaultsAreConverted(
		string $attribute_type,
		mixed $column_default,
		string|int|float|bool|null $expected
	): void {
		self::assertSame(
			$expected,
			$this->parseColumnDefault('field', $attribute_type, $column_default)
		);
	}

	/**
	 * Provide valid COLUMN_DEFAULT values.
	 *
	 * @return array<string, array{
	 *     string,
	 *     mixed,
	 *     string|int|float|bool|null
	 * }>
	 */
	public static function columnDefaultProvider(): array {
		return [
			'no default' => ['string', null, null],
			'sql null' => ['string', 'NULL', null],
			'literal null string' => ['string', "'NULL'", 'NULL'],
			'string literal' => ['string', "'Hello'", 'Hello'],
			'escaped apostrophe' => ['string', "'O''Reilly'", "O'Reilly"],
			'MariaDB escaped apostrophe' => [
				'string',
				"'O\\'Brien'",
				"O'Brien"
			],
			'MariaDB escaped backslashes' => [
				'string',
				"'C:\\\\tmp\\\\file'",
				'C:\\tmp\\file'
			],
			'escaped double quote' => [
				'string',
				"'\\\"'",
				'"'
			],
			'escaped control characters' => [
				'string',
				"'\\0\\b\\n\\r\\t\\Z'",
				"\0\x08\n\r\t\x1a"
			],
			'backslash followed by apostrophe' => [
				'string',
				"'" . "\\\\" . "\\'" . "'",
				"\\'"
			],
			'apostrophe at end of literal' => [
				'string',
				"'end\\''",
				"end'"
			],
			'backslash at end of literal' => [
				'string',
				"'end\\\\'",
				'end\\'
			],
			'Unicode with escaped apostrophe' => [
				'string',
				"'é雪🚀 O\\'Brien'",
				"é雪🚀 O'Brien"
			],
			'empty string' => [
				'string',
				"''",
				''
			],
			'integer' => ['int', '42', 42],
			'negative integer' => ['int', '-42', -42],
			'float' => ['float', '12.50', 12.5],
			'boolean true' => ['bool', '1', true],
			'boolean false' => ['bool', '0', false]
		];
	}

	/**
	 * Provide malformed literals and unsupported SQL expressions.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalidQuotedDefaultProvider(): array {
		return [
			'unknown escape' => ["'value\\q'"],
			'escaped closing quote' => ["'value\\'"],
			'unescaped internal quote' => ["'one'two'"],
			'concatenated literals' => ["'one' || 'two'"],
			'adjacent literals' => ["'one' 'two'"],
			'expression after escaped apostrophe' => [
				"'O\\'Brien' || 'other'"
			]
		];
	}

	/**
	 * Verify that malformed literals and SQL expressions remain rejected.
	 */
	#[DataProvider('invalidQuotedDefaultProvider')]
	public function testInvalidQuotedDefaultsAreRejected(
		string $column_default
	): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage(
			'cannot be represented as an ORM default value'
		);

		$this->parseColumnDefault(
			'field',
			'string',
			$column_default
		);
	}

	/**
	 * Test CURRENT_TIMESTAMP as a DATETIME default.
	 *
	 * @return void
	 */
	public function testCurrentTimestampDefaultIsSupportedForDateTime(): void {
		self::assertSame(
			OField::CURRENT_TIMESTAMP,
			$this->parseColumnDefault('joined_at', 'string', 'current_timestamp()', 'OField::DATETIME')
		);

		self::assertSame(
			OField::CURRENT_TIMESTAMP,
			$this->parseColumnDefault('joined_at', 'string', 'CURRENT_TIMESTAMP', 'OField::DATETIME')
		);
	}

	/**
	 * Test that unsupported SQL expressions remain rejected.
	 *
	 * @return void
	 */
	public function testUnsupportedSqlExpressionIsRejected(): void {
		try {
			$this->parseColumnDefault('token', 'string', 'uuid()', 'OField::TEXT');

			self::fail('Unsupported SQL expression was expected to be rejected.');
		} catch (\RuntimeException $e) {
			self::assertSame(
				"SQL default expression 'uuid()' for field 'token' cannot be represented as an ORM default value.",
				$e->getMessage()
			);
		}
	}

	/**
	 * Test that invalid metadata types are rejected.
	 *
	 * @return void
	 */
	public function testInvalidMetadataTypeIsRejected(): void {
		$this->expectException(\RuntimeException::class);

		$this->parseColumnDefault('field', 'int', 42);
	}

	/**
	 * Test that DECIMAL defaults are preserved as exact strings.
	 *
	 * @return void
	 */
	public function testDecimalDefaultIsPreservedAsString(): void {
		self::assertSame(
			'12.50',
			$this->parseColumnDefault('amount', 'string', '12.50', 'OField::DECIMAL')
		);

		self::assertSame(
			'-0.10',
			$this->parseColumnDefault('amount', 'string', '-0.10', 'OField::DECIMAL')
		);
	}

	/**
	 * Test that DECIMAL defaults cannot use scientific notation.
	 *
	 * @return void
	 */
	public function testDecimalDefaultRejectsScientificNotation(): void {
		$this->expectException(\RuntimeException::class);

		$this->parseColumnDefault('amount', 'string', '1e3', 'OField::DECIMAL');
	}

	/**
	 * Test SQL types introduced or redefined in OFW 9.12.
	 *
	 * @return void
	 */
	public function testDateDateTimeAndBigIntAreMapped(): void {
		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => 'OField::DATE',
				'attribute_type' => 'string'
			],
			$this->getColumnTypeDefinition('date', 'date')
		);

		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => 'OField::DATETIME',
				'attribute_type' => 'string',
				'timestamp_precision' => 0
			],
			$this->getColumnTypeDefinition('datetime', 'datetime', datetime_precision: 0)
		);

		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => 'OField::BIGINT',
				'attribute_type' => 'int'
			],
			$this->getColumnTypeDefinition('bigint', 'bigint(20)')
		);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     string,
	 *     string,
	 *     string
	 * }>
	 */
	public static function unsignedColumnTypeProvider(): array {
		return [
			'TINYINT' => ['tinyint', 'tinyint(3) unsigned', OField::TINYINT, '255'],
			'TINYINT with boolean display width' => [
				'tinyint',
				'tinyint(1) unsigned',
				OField::TINYINT,
				'255'
			],
			'SMALLINT' => ['smallint', 'smallint(5) unsigned', OField::SMALLINT, '65535'],
			'MEDIUMINT' => ['mediumint', 'mediumint(8) unsigned', OField::MEDIUMINT, '16777215'],
			'INT' => ['int', 'int(10) unsigned', OField::INT, '4294967295'],
			'INTEGER alias' => ['integer', 'integer unsigned', OField::INT, '4294967295'],
			'BIGINT' => ['bigint', 'bigint(20) unsigned', OField::BIGINT, '18446744073709551615'],
			'BIGINT without display width' => [
				'bigint',
				'bigint unsigned',
				OField::BIGINT,
				'18446744073709551615'
			],
			'Uppercase metadata' => [
				'BIGINT',
				'BIGINT(20) UNSIGNED',
				OField::BIGINT,
				'18446744073709551615'
			]
		];
	}

	/**
	 * Verify unsigned column mappings and exact default values.
	 */
	#[DataProvider('unsignedColumnTypeProvider')]
	public function testUnsignedColumnTypesAndDefaults(
		string $data_type,
		string $column_type,
		string $expected_type,
		string $maximum
	): void {
		if ($expected_type === OField::INT && PHP_INT_SIZE < 8) {
			$this->expectException(\RuntimeException::class);

			$this->expectExceptionMessage('requires a 64-bit PHP integer environment');

			$this->getColumnTypeDefinition($data_type, $column_type);

			return;
		}

		$attribute_type = $expected_type === OField::BIGINT ? 'string' : 'int';

		$field_type = 'OField::' . $expected_type;

		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => $field_type,
				'attribute_type' => $attribute_type,
				'unsigned' => true
			],
			$this->getColumnTypeDefinition($data_type, $column_type)
		);

		$expected_maximum = $attribute_type === 'string' ? $maximum : (int) $maximum;

		foreach ([$maximum, "'{$maximum}'"] as $default) {
			self::assertSame(
				$expected_maximum,
				$this->parseColumnDefault('field', $attribute_type, $default, $field_type, true)
			);
		}

		self::assertSame(
			$attribute_type === 'string' ? '0' : 0,
			$this->parseColumnDefault('field', $attribute_type, '0', $field_type, true)
		);

		foreach ([null, 'NULL'] as $default) {
			self::assertNull(
				$this->parseColumnDefault('field', $attribute_type, $default, $field_type, true)
			);
		}

		if ($expected_type === OField::BIGINT) {
			self::assertSame(
				'18446744073709551614',
				$this->parseColumnDefault('field', 'string', '18446744073709551614', $field_type, true)
			);

			self::assertSame(
				'123',
				$this->parseColumnDefault('field', 'string', '+000123', $field_type, true)
			);
		}
	}

	/**
	 * Test that a quoted CURRENT_TIMESTAMP remains a literal string.
	 *
	 * @return void
	 */
	public function testQuotedCurrentTimestampRemainsLiteralString(): void {
		self::assertSame(
			'CURRENT_TIMESTAMP',
			$this->parseColumnDefault('label', 'string', "'CURRENT_TIMESTAMP'", 'OField::TEXT')
		);
	}

	/**
	 * Test that CURRENT_TIMESTAMP is rejected for non-DATETIME fields.
	 *
	 * @return void
	 */
	public function testCurrentTimestampExpressionIsRejectedForDate(): void {
		try {
			$this->parseColumnDefault('event_date', 'string', 'current_timestamp()', 'OField::DATE');

			self::fail('CURRENT_TIMESTAMP was expected to be rejected for DATE.');
		} catch (\RuntimeException $e) {
			self::assertSame(
				"SQL default expression 'current_timestamp()' for field 'event_date' cannot be represented as an ORM default value.",
				$e->getMessage()
			);
		}
	}

	/**
	 * Invoke the pure SQL type mapper.
	 *
	 * @param string $data_type SQL DATA_TYPE.
	 * @param string $column_type SQL COLUMN_TYPE.
	 * @param int|null $character_maximum_length Character maximum length.
	 * @param int|null $numeric_precision Numeric precision.
	 * @param int|null $numeric_scale Numeric scale.
	 * @param mixed $datetime_precision Raw fractional-second precision.
	 *
	 * @return array<string, string|int|bool>
	 */
	private function getColumnTypeDefinition(
		string $data_type,
		string $column_type,
		?int $character_maximum_length = null,
		?int $numeric_precision = null,
		?int $numeric_scale = null,
		mixed $datetime_precision = null
	): array {
		$task = new GenerateModelFromDBTask();

		$method = new ReflectionMethod($task, 'getColumnTypeDefinition');

		$result = $method->invoke(
			$task,
			'field',
			$data_type,
			$column_type,
			$character_maximum_length,
			$numeric_precision,
			$numeric_scale,
			$datetime_precision
		);

		if (!is_array($result)) {
			self::fail('Column type mapper did not return an array.');
		}

		/** @var array<string, string|int|bool> $result */
		return $result;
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
	public static function canonicalColumnTypeProvider(): array {
		return [
			'TINYINT' => ['tinyint', 'tinyint(4)', null, 'OField::TINYINT', 'int'],
			'TINYINT without display width' => ['tinyint', 'tinyint', null, 'OField::TINYINT', 'int'],
			'SMALLINT' => ['smallint', 'smallint(6)', null, 'OField::SMALLINT', 'int'],
			'MEDIUMINT' => ['mediumint', 'mediumint(9)', null, 'OField::MEDIUMINT', 'int'],
			'INT' => ['int', 'int(11)', null, 'OField::INT', 'int'],
			'INT without display width' => ['int', 'int', null, 'OField::INT', 'int'],
			'INTEGER alias' => ['integer', 'integer', null, 'OField::INT', 'int'],
			'BIGINT' => ['bigint', 'bigint(20)', null, 'OField::BIGINT', 'int'],
			'VARCHAR' => ['varchar', 'varchar(100)', 100, 'OField::VARCHAR', 'string'],
			'uppercase VARCHAR metadata' => ['VARCHAR', 'VARCHAR(255)', 255, 'OField::VARCHAR', 'string'],
			'CHAR' => ['char', 'char(36)', 36, 'OField::CHAR', 'string'],
			'maximum CHAR length' => ['char', 'char(255)', 255, 'OField::CHAR', 'string'],
			'TINYTEXT' => ['tinytext', 'tinytext', null, 'OField::TINYTEXT', 'string'],
			'MEDIUMTEXT' => ['mediumtext', 'mediumtext', null, 'OField::MEDIUMTEXT', 'string'],
			'LONGTEXT' => ['longtext', 'longtext', null, 'OField::LONGTEXT', 'string'],
			'temporary SQL TEXT mapping' => ['text', 'text', null, 'OField::LONGTEXT', 'string'],
			'boolean convention' => ['tinyint', 'tinyint(1)', null, 'OField::BOOL', 'bool']
		];
	}

	/**
	 * Verify canonical SQL-to-ORM type mappings.
	 */
	#[DataProvider('canonicalColumnTypeProvider')]
	public function testCanonicalColumnTypes(
		string $data_type,
		string $column_type,
		?int $maximum_length,
		string $expected_type,
		string $attribute_type
	): void {
		$expected = [
			'decorator' => 'OField',
			'type' => $expected_type,
			'attribute_type' => $attribute_type
		];

		if ($maximum_length !== null) {
			$expected['max'] = $maximum_length;
		}

		self::assertSame(
			$expected,
			$this->getColumnTypeDefinition($data_type, $column_type, $maximum_length)
		);
	}

	/**
	 * @return array<string, array{string, string, int}>
	 */
	public static function canonicalIntegerDefaultProvider(): array {
		return [
			'TINYINT minimum' => ['OField::TINYINT', '-128', -128],
			'TINYINT maximum' => ['OField::TINYINT', '127', 127],
			'SMALLINT minimum' => ['OField::SMALLINT', '-32768', -32768],
			'SMALLINT maximum' => ['OField::SMALLINT', '32767', 32767],
			'MEDIUMINT minimum' => ['OField::MEDIUMINT', '-8388608', -8388608],
			'MEDIUMINT maximum' => ['OField::MEDIUMINT', '8388607', 8388607],
			'INT minimum' => ['OField::INT', '-2147483648', -2147483647 - 1],
			'INT maximum' => ['OField::INT', '2147483647', 2147483647],
			'INT zero' => ['OField::INT', '0', 0]
		];
	}

	/**
	 * Verify normalization of canonical signed integer defaults.
	 */
	#[DataProvider('canonicalIntegerDefaultProvider')]
	public function testCanonicalIntegerDefaults(string $type, string $default, int $expected): void {
		self::assertSame($expected, $this->parseColumnDefault('field', 'int', $default, $type));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function invalidCanonicalDefaultProvider(): array {
		$ranges = [
			'TINYINT' => ['-129', '128'],
			'SMALLINT' => ['-32769', '32768'],
			'MEDIUMINT' => ['-8388609', '8388608'],
			'INT' => ['-2147483649', '2147483648']
		];

		$cases = [];

		foreach ($ranges as $type => [$underflow, $overflow]) {
			foreach (
				[
					'underflow' => $underflow,
					'overflow' => $overflow,
					'fractional' => '1.5',
					'scientific notation' => '1e3',
					'SQL expression' => 'uuid()',
					'empty string' => '',
					'PHP integer overflow' => '9223372036854775808'
				]
				as $name => $default
			) {
				$cases[$type . ' ' . $name] = ['OField::' . $type, $default];
			}
		}

		return $cases;
	}

	/**
	 * Verify rejection of invalid canonical integer defaults.
	 */
	#[DataProvider('invalidCanonicalDefaultProvider')]
	public function testRejectsInvalidCanonicalIntegerDefaults(string $type, string $default): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage('signed ' . substr($type, strlen('OField::')) . ' range');

		$this->parseColumnDefault('field', 'int', $default, $type);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function unsupportedNumericModifierProvider(): array {
		return [
			'ZEROFILL INT' => ['int', 'int(11) unsigned zerofill'],
			'ZEROFILL BIGINT' => ['bigint', 'bigint(20) unsigned zerofill'],
			'ZEROFILL without explicit UNSIGNED' => ['int', 'int(10) zerofill'],
			'ZEROFILL FLOAT' => ['float', 'float unsigned zerofill'],
			'ZEROFILL DOUBLE' => ['double', 'double unsigned zerofill'],
			'ZEROFILL DECIMAL' => ['decimal', 'decimal(10,2) unsigned zerofill'],
			'UNSIGNED VARCHAR' => ['varchar', 'varchar(100) unsigned'],
			'UNSIGNED DATETIME' => ['datetime', 'datetime unsigned']
		];
	}

	/**
	 * Verify that unsupported numeric modifiers remain rejected.
	 */
	#[DataProvider('unsupportedNumericModifierProvider')]
	public function testRejectsUnsupportedNumericModifiers(
		string $data_type,
		string $column_type
	): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage('unsupported numeric modifiers');

		$this->getColumnTypeDefinition($data_type, $column_type);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function invalidUnsignedDefaultProvider(): array {
		$ranges = [
			'TINYINT' => '256',
			'SMALLINT' => '65536',
			'MEDIUMINT' => '16777216',
			'INT' => '4294967296',
			'BIGINT' => '18446744073709551616'
		];

		$cases = [];

		foreach ($ranges as $type => $overflow) {
			foreach (
				[
					'negative' => '-1',
					'overflow' => $overflow,
					'fractional' => '1.5',
					'scientific notation' => '1e3',
					'SQL expression' => 'uuid()',
					'empty string' => '',
					'quoted NULL' => "'NULL'"
				]
				as $name => $default
			) {
				$cases["{$type} {$name}"] = [$type, $default];
			}
		}

		return $cases;
	}

	/**
	 * Verify invalid unsigned defaults are rejected.
	 */
	#[DataProvider('invalidUnsignedDefaultProvider')]
	public function testRejectsInvalidUnsignedDefaults(string $type, string $default): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage(
			$type === OField::INT && PHP_INT_SIZE < 8
				? 'requires a 64-bit PHP integer environment'
				: "unsigned {$type} range"
		);

		$this->parseColumnDefault(
			'field',
			$type === OField::BIGINT ? 'string' : 'int',
			$default,
			'OField::' . $type,
			true
		);
	}

	/**
	 * @return array<string, array{string, string, string, bool}>
	 */
	public static function floatingPointColumnTypeProvider(): array {
		return [
			'FLOAT' => ['float', 'float', OField::FLOAT, false],
			'FLOAT UNSIGNED' => ['float', 'float unsigned', OField::FLOAT, true],
			'DOUBLE' => ['double', 'double', OField::DOUBLE, false],
			'DOUBLE UNSIGNED' => ['double', 'double unsigned', OField::DOUBLE, true],
			'uppercase metadata' => ['DOUBLE', 'DOUBLE UNSIGNED', OField::DOUBLE, true]
		];
	}

	#[DataProvider('floatingPointColumnTypeProvider')]
	public function testFloatingPointColumnTypes(
		string $data_type,
		string $column_type,
		string $expected_type,
		bool $unsigned
	): void {
		$expected = [
			'decorator' => 'OField',
			'type' => 'OField::' . $expected_type,
			'attribute_type' => 'float'
		];

		if ($unsigned) {
			$expected['unsigned'] = true;
		}

		self::assertSame($expected, $this->getColumnTypeDefinition($data_type, $column_type));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function unsupportedFloatingPointDefinitionProvider(): array {
		return [
			'FLOAT precision and scale' => ['float', 'float(10,2)'],
			'FLOAT UNSIGNED precision and scale' => ['float', 'float(10,2) unsigned'],
			'DOUBLE precision and scale' => ['double', 'double(20,8)'],
			'DOUBLE UNSIGNED precision and scale' => ['double', 'double(20,8) unsigned']
		];
	}

	#[DataProvider('unsupportedFloatingPointDefinitionProvider')]
	public function testRejectsUnsupportedFloatingPointDefinitions(
		string $data_type,
		string $column_type
	): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage('unsupported floating-point column definition');

		$this->getColumnTypeDefinition($data_type, $column_type);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     string|null,
	 *     bool,
	 *     float|null
	 * }>
	 */
	public static function floatingPointDefaultProvider(): array {
		return [
			'FLOAT positive' => [OField::FLOAT, '12.5', false, 12.5],
			'FLOAT negative' => [OField::FLOAT, '-12.5', false, -12.5],
			'FLOAT unsigned' => [OField::FLOAT, '12.5', true, 12.5],
			'FLOAT unsigned zero' => [OField::FLOAT, '0', true, 0.0],
			'FLOAT unsigned negative zero' => [OField::FLOAT, '-0.0', true, 0.0],
			'FLOAT exponent' => [OField::FLOAT, '1.25e2', true, 125.0],
			'FLOAT maximum' => [OField::FLOAT, '3.4028234663852886e38', true, 3.4028234663852886e38],
			'DOUBLE precision' => [OField::DOUBLE, '1.2345678901234567', false, 1.2345678901234567],
			'DOUBLE quoted precision' => [
				OField::DOUBLE,
				"'1.2345678901234567'",
				true,
				1.2345678901234567
			],
			'DOUBLE negative' => [OField::DOUBLE, '-1.2345678901234567', false, -1.2345678901234567],
			'DOUBLE unsigned negative zero' => [OField::DOUBLE, '-0.0', true, 0.0],
			'DOUBLE maximum' => [OField::DOUBLE, '1.7976931348623157e308', true, PHP_FLOAT_MAX],
			'DOUBLE small value' => [OField::DOUBLE, '1e-300', true, 1.0e-300],
			'FLOAT SQL null' => [OField::FLOAT, 'NULL', true, null],
			'DOUBLE null' => [OField::DOUBLE, null, true, null]
		];
	}

	#[DataProvider('floatingPointDefaultProvider')]
	public function testFloatingPointDefaults(
		string $type,
		?string $default,
		bool $unsigned,
		?float $expected
	): void {
		self::assertSame(
			$expected,
			$this->parseColumnDefault('value', 'float', $default, 'OField::' . $type, $unsigned)
		);
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function invalidFloatingPointDefaultProvider(): array {
		$cases = [];

		foreach ([OField::FLOAT, OField::DOUBLE] as $type) {
			foreach (
				[
					'invalid text' => 'abc',
					'invalid expression' => 'uuid()',
					'empty string' => '',
					'quoted NULL' => "'NULL'",
					'overflow' => '1e999',
					'underflow' => '1e-999'
				]
				as $name => $default
			) {
				$cases["{$type} signed {$name}"] = [$type, $default, false];

				$cases["{$type} unsigned {$name}"] = [$type, $default, true];
			}

			$cases["{$type} unsigned negative"] = [$type, '-1.25', true];
		}

		$cases['FLOAT physical overflow'] = [OField::FLOAT, '1e39', false];

		$cases['FLOAT physical underflow'] = [OField::FLOAT, '1e-50', false];

		return $cases;
	}

	#[DataProvider('invalidFloatingPointDefaultProvider')]
	public function testRejectsInvalidFloatingPointDefaults(
		string $type,
		string $default,
		bool $unsigned
	): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage('value');

		$this->parseColumnDefault('value', 'float', $default, 'OField::' . $type, $unsigned);
	}

	public function testUnsignedDecimalColumnType(): void {
		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => 'OField::DECIMAL',
				'attribute_type' => 'string',
				'precision' => 24,
				'scale' => 4,
				'unsigned' => true
			],
			$this->getColumnTypeDefinition(
				'decimal',
				'decimal(24,4) unsigned',
				numeric_precision: 24,
				numeric_scale: 4
			)
		);
	}

	public function testSignedDecimalColumnType(): void {
		self::assertSame(
			[
				'decorator' => 'OField',
				'type' => 'OField::DECIMAL',
				'attribute_type' => 'string',
				'precision' => 24,
				'scale' => 4
			],
			$this->getColumnTypeDefinition(
				'decimal',
				'decimal(24,4)',
				numeric_precision: 24,
				numeric_scale: 4
			)
		);
	}

	/**
	 * @return array<string, array{?string, bool, ?string}>
	 */
	public static function decimalDefaultProvider(): array {
		return [
			'signed negative' => ['-12.5000', false, '-12.5000'],
			'unsigned positive' => ['12.5000', true, '12.5000'],
			'unsigned exact maximum' => ['99999999999999999999.9999', true, '99999999999999999999.9999'],
			'unsigned quoted maximum' => [
				"'99999999999999999999.9999'",
				true,
				'99999999999999999999.9999'
			],
			'unsigned zero' => ['0.0000', true, '0.0000'],
			'unsigned negative zero' => ['-0.0000', true, '0.0000'],
			'unsigned minimum positive' => ['0.0001', true, '0.0001'],
			'unsigned SQL null' => ['NULL', true, null],
			'unsigned null' => [null, true, null]
		];
	}

	#[DataProvider('decimalDefaultProvider')]
	public function testDecimalDefaults(?string $default, bool $unsigned, ?string $expected): void {
		self::assertSame(
			$expected,
			$this->parseColumnDefault('amount', 'string', $default, 'OField::DECIMAL', $unsigned, 24, 4)
		);
	}

	/**
	 * @return array<string, array{string, bool, string}>
	 */
	public static function invalidDecimalDefaultProvider(): array {
		return [
			'unsigned negative' => ['-12.5000', true, 'must be non-negative'],
			'unsigned negative fraction' => ['-0.0001', true, 'must be non-negative'],
			'unsigned precision overflow' => ['100000000000000000000.0000', true, 'exceeds precision'],
			'signed precision overflow' => ['-100000000000000000000.0000', false, 'exceeds precision'],
			'unsigned scale overflow' => ['0.00001', true, 'exceeds scale'],
			'signed scale overflow' => ['-0.00001', false, 'exceeds scale'],
			'scientific notation' => ['1e3', true, 'is invalid'],
			'decimal comma' => ['12,50', true, 'is invalid'],
			'SQL expression' => ['abs(-12)', true, 'is invalid']
		];
	}

	#[DataProvider('invalidDecimalDefaultProvider')]
	public function testRejectsInvalidDecimalDefaults(
		string $default,
		bool $unsigned,
		string $message
	): void {
		$this->expectException(\RuntimeException::class);

		$this->expectExceptionMessage($message);

		$this->parseColumnDefault('amount', 'string', $default, 'OField::DECIMAL', $unsigned, 24, 4);
	}
}

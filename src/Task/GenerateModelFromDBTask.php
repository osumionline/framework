<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Task;

use Osumi\OsumiFramework\Core\OTask;
use Osumi\OsumiFramework\Tools\OTools;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OIntegerType;
use Osumi\OsumiFramework\ORM\OTimestampPrecision;
use Osumi\OsumiFramework\ORM\OFloatType;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\ORM\OSqlCollation;
use Osumi\OsumiFramework\ORM\OSqlIdentifier;
use Osumi\OsumiFramework\ORM\OSqlIndex;
use Osumi\OsumiFramework\ORM\OSqlForeignKey;

/**
 * Generates all model files from a database connection
 */
class GenerateModelFromDBTask extends OTask {
	public function __toString(): string {
		return $this->getColors()->getColoredString('generateModelFromDB', 'light_green') .
			': ' .
			OTools::getMessage('TASK_GENERATE_MODEL_FROM_DB');
	}

	private string $db_name = '';

	/**
	 * Get the list of tables from the configured database.
	 *
	 * Validate physical table metadata and detect collisions between the
	 * generated PHP class names before generating any model files.
	 *
	 * @return list<array{
	 *     table_name: string,
	 *     table_comment: string,
	 *     table_collation: string
	 * }> Database tables.
	 *
	 * @throws \RuntimeException If table metadata cannot be represented
	 *                           or generated class names collide.
	 */
	private function getTables(): array {
		$sql = "SELECT
		t.`TABLE_NAME` AS `table_name`,
		CAST(CONVERT(t.`TABLE_COMMENT` USING utf8mb4) AS BINARY) AS `table_comment`,
		t.`TABLE_COLLATION` AS `table_collation`
		FROM INFORMATION_SCHEMA.`TABLES` t
		WHERE t.`TABLE_SCHEMA` = :db_name
			AND (
				@@lower_case_table_names <> 0
				OR CAST(t.`TABLE_SCHEMA` AS BINARY) = CAST(:db_name_exact AS BINARY)
			)
		ORDER BY t.`TABLE_NAME`";

		$db = new ODB();

		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name
		]);

		$ret = [];
		$class_names = [];

		while ($res = $db->next()) {
			if (!is_string($res['table_name'] ?? null) || !is_string($res['table_comment'] ?? null)) {
				throw new \RuntimeException('Invalid database table metadata.');
			}

			$table_name = $res['table_name'];
			$table_comment = $res['table_comment'];
			$table_collation = $res['table_collation'] ?? null;

			if (!is_string($table_collation)) {
				throw new \RuntimeException(
					"Missing or invalid collation metadata for table '{$table_name}'."
				);
			}

			try {
				OBuild::validateTableMetadata([
					'name' => $table_name,
					'comment' => $table_comment,
					'collation' => $table_collation
				]);
			} catch (\InvalidArgumentException $exception) {
				throw new \RuntimeException(
					"Table '{$table_name}' cannot be represented by the ORM: " . $exception->getMessage(),
					0,
					$exception
				);
			}

			$class_name = OTools::underscoresToCamelCase($table_name, true);

			if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $class_name) !== 1) {
				throw new \RuntimeException(
					"Table '{$table_name}' cannot produce a valid PHP class identifier."
				);
			}

			$class_key = strtolower($class_name);

			if (isset($class_names[$class_key])) {
				throw new \RuntimeException(
					"Tables '{$class_names[$class_key]}' and '{$table_name}' " .
						'produce conflicting PHP model class names.'
				);
			}

			$class_names[$class_key] = $table_name;

			$ret[] = [
				'table_name' => $table_name,
				'table_comment' => $table_comment,
				'table_collation' => $table_collation
			];
		}

		return $ret;
	}

	/**
	 * Decode a single quoted MariaDB column default literal.
	 *
	 * MariaDB metadata uses backslash escape sequences independently
	 * of the session's NO_BACKSLASH_ESCAPES mode.
	 * Doubled apostrophes are also supported.
	 *
	 * @param string $value Raw MariaDB COLUMN_DEFAULT metadata.
	 *
	 * @return string|null Decoded literal, or null if the value is not
	 *                     a supported single quoted literal.
	 */
	private function decodeQuotedColumnDefault(string $value): ?string {
		$last = strlen($value) - 1;

		if ($last < 1 || $value[0] !== "'" || $value[$last] !== "'") {
			return null;
		}

		$decoded = '';
		$offset = 1;

		while ($offset < $last) {
			$length = strcspn($value, "'\\", $offset, $last - $offset);

			if ($length > 0) {
				$decoded .= substr($value, $offset, $length);
				$offset += $length;
			}

			if ($offset === $last) {
				break;
			}

			$character = $value[$offset++];

			if ($offset >= $last) {
				return null;
			}

			$escaped = $value[$offset++];

			if ($character === "'") {
				if ($escaped !== "'") {
					return null;
				}

				$decoded .= "'";

				continue;
			}

			$replacement = match ($escaped) {
				'\\' => '\\',
				"'" => "'",
				'"' => '"',
				'0' => "\0",
				'b' => "\x08",
				'n' => "\n",
				'r' => "\r",
				't' => "\t",
				'Z' => "\x1a",
				'%' => '\\%',
				'_' => '\\_',
				default => null
			};

			if ($replacement === null) {
				return null;
			}

			$decoded .= $replacement;
		}

		return $decoded;
	}

	/**
	 * Decode the constant textual default expression generated by OFW.
	 *
	 * Only a UTF-8 conversion of a literal hexadecimal string is accepted.
	 * Arbitrary SQL expressions are never evaluated.
	 *
	 * @param string $value Raw MariaDB COLUMN_DEFAULT metadata.
	 *
	 * @return string|null Decoded value, or null if unsupported.
	 */
	private function decodeCanonicalTextDefaultExpression(string $value): ?string {
		$expression = trim($value);

		if (str_starts_with($expression, '(') && str_ends_with($expression, ')')) {
			$expression = trim(substr($expression, 1, -1));
		}

		$pattern =
			'/\ACONVERT\s*\(\s*UNHEX\s*\(\s*' .
			"(?:_utf8mb[34]\s*)?'([0-9a-f]*)'\s*\)" .
			'\s+USING\s+utf8mb4\s*\)\z/i';

		if (preg_match($pattern, $expression, $matches) !== 1) {
			return null;
		}

		$hex = $matches[1];

		if (strlen($hex) % 2 !== 0) {
			return null;
		}

		$decoded = hex2bin($hex);

		return $decoded === false ? null : $decoded;
	}

	/**
	 * Parse a MariaDB column default into an ORM-compatible PHP value.
	 *
	 * String and date literals must be quoted by MariaDB metadata. Numeric and
	 * boolean literals may be represented without quotes. SQL expressions cannot
	 * be represented by the ORM because model defaults must be actual PHP values.
	 *
	 * @param string $field_name Field name.
	 * @param string $attribute_type PHP property type.
	 * @param mixed $column_default Raw COLUMN_DEFAULT metadata value.
	 * @param string|null $field_type ORM field type when relevant.
	 * @param int $timestamp_precision Fractional-second precision for DATETIME fields.
	 * @param bool $unsigned Whether the numeric field is unsigned.
	 * @param int|null $precision DECIMAL precision when applicable.
	 * @param int|null $scale DECIMAL scale when applicable.
	 *
	 * @return string|int|float|bool|null Parsed default value.
	 *
	 * @throws \RuntimeException If the metadata is invalid or contains an SQL
	 *                           expression that cannot be represented by the ORM.
	 */
	private function parseColumnDefault(
		string $field_name,
		string $attribute_type,
		mixed $column_default,
		?string $field_type = null,
		int $timestamp_precision = 0,
		bool $unsigned = false,
		?int $precision = null,
		?int $scale = null
	): string|int|float|bool|null {
		if ($column_default === null) {
			return null;
		}

		if (!is_string($column_default)) {
			throw new \RuntimeException(
				"Unexpected COLUMN_DEFAULT metadata type for field '{$field_name}'."
			);
		}

		/*
		 * MariaDB may return the text NULL for an implicit or explicit SQL
		 * DEFAULT NULL. A literal string containing "NULL" is returned quoted and
		 * therefore does not match this condition.
		 */
		if (strcasecmp($column_default, 'NULL') === 0) {
			return null;
		}

		$decoded = $this->decodeQuotedColumnDefault($column_default);

		$is_quoted = $decoded !== null;

		$value = $decoded ?? $column_default;

		$orm_type =
			$field_type !== null && str_starts_with($field_type, 'OField::')
				? substr($field_type, strlen('OField::'))
				: null;

		if ($unsigned) {
			if ($orm_type === null || !OField::supportsUnsigned($orm_type)) {
				throw new \RuntimeException(
					"Could not determine unsigned ORM type for field '{$field_name}'."
				);
			}

			if (OIntegerType::supportsUnsigned($orm_type)) {
				try {
					return OIntegerType::normalizeUnsignedValue($field_name, $orm_type, $value);
				} catch (\InvalidArgumentException | \UnexpectedValueException $exception) {
					throw new \RuntimeException($exception->getMessage(), 0, $exception);
				}
			}
		}

		$normalized_expression = strtolower(trim($column_default));

		if (
			$field_type === 'OField::DATETIME' &&
			!$is_quoted &&
			preg_match('/^current_timestamp(?:\(([0-6]?)\))?$/D', $normalized_expression, $matches) === 1
		) {
			$expression_precision = (int) ($matches[1] ?? '0');

			if ($expression_precision !== $timestamp_precision) {
				throw new \RuntimeException(
					"CURRENT_TIMESTAMP default for field '{$field_name}' " .
						"uses precision {$expression_precision}, but the column " .
						"uses precision {$timestamp_precision}."
				);
			}

			return OField::CURRENT_TIMESTAMP;
		}

		if ($orm_type === OField::DECIMAL) {
			$matches = [];

			if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/D', $value, $matches) !== 1) {
				throw new \RuntimeException(
					"SQL default '{$column_default}' " . "for DECIMAL field '{$field_name}' is invalid."
				);
			}

			$sign = $matches[1];

			$integer_part = ltrim($matches[2], '0');

			$fractional_part = $matches[3] ?? '';

			if ($precision !== null && $scale !== null) {
				if (strlen($fractional_part) > $scale) {
					throw new \RuntimeException(
						"DECIMAL default for field '{$field_name}' " . "exceeds scale {$scale}."
					);
				}

				if (strlen($integer_part) > $precision - $scale) {
					throw new \RuntimeException(
						"DECIMAL default for field '{$field_name}' " .
							"exceeds precision {$precision} with scale {$scale}."
					);
				}
			}

			$is_zero = $integer_part === '' && trim($fractional_part, '0') === '';

			if ($unsigned && $sign === '-') {
				if (!$is_zero) {
					throw new \RuntimeException(
						"Value for field '{$field_name}' " . 'must be non-negative for unsigned DECIMAL.'
					);
				}

				return substr($value, 1);
			}

			return $value;
		}

		switch ($attribute_type) {
			case 'string':
				if (!$is_quoted) {
					if (
						$orm_type !== null &&
						(OTextType::isCharacterType($orm_type) ||
							OTextType::isByteLimitedType($orm_type) ||
							$orm_type === OField::JSON)
					) {
						$literal = $this->decodeCanonicalTextDefaultExpression($column_default);

						if ($literal !== null) {
							return $literal;
						}
					}

					throw new \RuntimeException(
						"SQL default expression '{$column_default}' for field '{$field_name}' cannot be represented as an ORM default value."
					);
				}

				return $value;

			case 'int':
				if ($orm_type !== null && OIntegerType::hasExplicitSignedRange($orm_type)) {
					try {
						return OIntegerType::normalizeSignedValue($field_name, $orm_type, $value);
					} catch (\UnexpectedValueException $exception) {
						throw new \RuntimeException($exception->getMessage(), 0, $exception);
					}
				}

				if (preg_match('/^[+-]?\d+$/D', $value) !== 1) {
					throw new \RuntimeException(
						"SQL default expression '{$column_default}' for field '{$field_name}' cannot be represented as an integer ORM default."
					);
				}

				$normalized = filter_var($value, FILTER_VALIDATE_INT);

				if ($normalized === false) {
					throw new \RuntimeException(
						"Integer default for field '{$field_name}' is outside the supported PHP integer range."
					);
				}

				return $normalized;

			case 'float':
				try {
					return OFloatType::normalizeValue(
						$field_name,
						$orm_type ?? OField::FLOAT,
						$value,
						$unsigned
					);
				} catch (\InvalidArgumentException | \UnexpectedValueException $exception) {
					throw new \RuntimeException($exception->getMessage(), 0, $exception);
				}

			case 'bool':
				if ($value !== '0' && $value !== '1') {
					throw new \RuntimeException(
						"SQL default expression '{$column_default}' for field '{$field_name}' cannot be represented as a boolean ORM default."
					);
				}

				return $value === '1';
		}

		throw new \RuntimeException(
			"Unsupported PHP attribute type '{$attribute_type}' for field '{$field_name}'."
		);
	}

	/**
	 * Determine whether a column uses the physical MariaDB JSON representation.
	 *
	 * MariaDB exposes JSON columns as LONGTEXT with the utf8mb4_bin
	 * collation and a JSON_VALID check constraint.
	 *
	 * Equivalent column-level and table-level checks are accepted.
	 * Arbitrary compound check expressions are not interpreted.
	 *
	 * @param array<string, mixed> $column Column metadata.
	 *
	 * @return bool Whether the column represents a JSON field.
	 */
	private function isJsonColumn(array $column): bool {
		return strtolower((string) ($column['DATA_TYPE'] ?? '')) === 'longtext' &&
			strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === 'longtext' &&
			($column['CHARACTER_SET_NAME'] ?? null) === 'utf8mb4' &&
			($column['COLLATION_NAME'] ?? null) === 'utf8mb4_bin' &&
			in_array($column['HAS_JSON_VALID_CHECK'] ?? null, [1, '1'], true);
	}

	/**
	 * Convert MariaDB column type metadata into an ORM field definition.
	 *
	 * @param string $field_name Field name.
	 * @param string $data_type MariaDB DATA_TYPE value.
	 * @param string $column_type MariaDB COLUMN_TYPE value.
	 * @param int|null $character_maximum_length Character maximum length.
	 * @param int|null $numeric_precision Numeric precision.
	 * @param int|null $numeric_scale Numeric scale.
	 * @param mixed $datetime_precision Raw MariaDB DATETIME_PRECISION metadata.
	 * @param bool $is_json Whether the column uses the physical MariaDB JSON representation.
	 *
	 * @return array{
	 *     decorator: string,
	 *     type: string,
	 *     unsigned?: bool,
	 *     attribute_type: string,
	 *     max?: int,
	 *     precision?: int,
	 *     scale?: int,
	 *     timestamp_precision?: int,
	 * }
	 *
	 * @throws \RuntimeException If the SQL type cannot be represented by the ORM.
	 */
	private function getColumnTypeDefinition(
		string $field_name,
		string $data_type,
		string $column_type,
		?int $character_maximum_length,
		?int $numeric_precision,
		?int $numeric_scale,
		mixed $datetime_precision = null,
		bool $is_json = false
	): array {
		$data_type = strtolower($data_type);

		$column_type = strtolower($column_type);

		$unsigned = preg_match('/\bunsigned\b/', $column_type) === 1;

		$orm_type = $data_type === 'integer' ? OField::INT : strtoupper($data_type);

		if (
			preg_match('/\bzerofill\b/', $column_type) === 1 ||
			($unsigned && !OField::supportsUnsigned($orm_type))
		) {
			throw new \RuntimeException(
				"Database column '{$field_name}' uses unsupported numeric modifiers '{$column_type}'."
			);
		}

		if ($unsigned && OIntegerType::supportsUnsigned($orm_type)) {
			if ($orm_type === OField::INT && PHP_INT_SIZE < 8) {
				throw new \RuntimeException(
					"INT UNSIGNED field '{$field_name}' requires " . 'a 64-bit PHP integer environment.'
				);
			}

			return [
				'decorator' => 'OField',
				'type' => 'OField::' . $orm_type,
				'attribute_type' => $orm_type === OField::BIGINT ? 'string' : 'int',
				'unsigned' => true
			];
		}

		switch ($data_type) {
			case 'text':
			case 'tinytext':
			case 'mediumtext':
			case 'longtext':
				if ($column_type !== $data_type) {
					throw new \RuntimeException(
						"Database column '{$field_name}' uses an unsupported " .
							"textual column definition '{$column_type}'."
					);
				}

				if ($data_type === 'longtext' && $is_json) {
					return [
						'decorator' => 'OField',
						'type' => 'OField::JSON',
						'attribute_type' => 'string'
					];
				}

				/*
				 * SQL TEXT retains its historical LONGTEXT mapping until
				 * the legacy OField::TEXT naming migration is completed.
				 *
				 * This compatibility mapping is not a faithful SQL round-trip.
				 */
				return [
					'decorator' => 'OField',
					'type' => 'OField::' . ($data_type === 'text' ? OField::LONGTEXT : $orm_type),
					'attribute_type' => 'string'
				];

			case 'varchar':
			case 'char':
				if ($character_maximum_length === null || $character_maximum_length <= 0) {
					throw new \RuntimeException(
						"Text field '{$field_name}' does not define a valid maximum length."
					);
				}

				if ($data_type === 'char' && $character_maximum_length > OTextType::CHAR_MAX_LENGTH) {
					throw new \RuntimeException(
						"CHAR field '{$field_name}' cannot define a maximum length greater than " .
							OTextType::CHAR_MAX_LENGTH .
							'.'
					);
				}

				if ($column_type !== "{$data_type}({$character_maximum_length})") {
					throw new \RuntimeException(
						"Database column '{$field_name}' uses an unsupported " .
							"textual column definition '{$column_type}'."
					);
				}

				return [
					'decorator' => 'OField',
					'type' => 'OField::' . $orm_type,
					'attribute_type' => 'string',
					'max' => $character_maximum_length
				];

			case 'float':
			case 'double':
				if (preg_match('/^' . $data_type . '(?:\s+(?:signed|unsigned))?$/D', $column_type) !== 1) {
					throw new \RuntimeException(
						"Database column '{$field_name}' uses an unsupported " .
							"floating-point column definition '{$column_type}'."
					);
				}

				return [
					'decorator' => 'OField',
					'type' => 'OField::' . $orm_type,
					'attribute_type' => 'float',
					...$unsigned ? ['unsigned' => true] : []
				];

			case 'decimal':
				if (
					$numeric_precision === null ||
					$numeric_precision < 1 ||
					$numeric_precision > OField::DECIMAL_MAX_PRECISION
				) {
					throw new \RuntimeException(
						"DECIMAL field '{$field_name}' precision is outside the ORM supported range."
					);
				}

				if (
					$numeric_scale === null ||
					$numeric_scale < 0 ||
					$numeric_scale > OField::DECIMAL_MAX_SCALE
				) {
					throw new \RuntimeException(
						"DECIMAL field '{$field_name}' scale is outside the ORM supported range."
					);
				}

				if ($numeric_scale > $numeric_precision) {
					throw new \RuntimeException(
						"DECIMAL field '{$field_name}' scale cannot be greater than its precision."
					);
				}

				return [
					'decorator' => 'OField',
					'type' => 'OField::DECIMAL',
					'attribute_type' => 'string',
					'precision' => $numeric_precision,
					'scale' => $numeric_scale,
					...$unsigned ? ['unsigned' => true] : []
				];

			case 'date':
				return [
					'decorator' => 'OField',
					'type' => 'OField::DATE',
					'attribute_type' => 'string'
				];

			case 'datetime':
				if (is_string($datetime_precision) && preg_match('/^[0-6]$/D', $datetime_precision) === 1) {
					$datetime_precision = (int) $datetime_precision;
				}

				if (
					!is_int($datetime_precision) ||
					$datetime_precision < OTimestampPrecision::MIN_PRECISION ||
					$datetime_precision > OTimestampPrecision::MAX_PRECISION
				) {
					throw new \RuntimeException(
						"DATETIME field '{$field_name}' does not define " . 'a valid timestamp precision.'
					);
				}

				return [
					'decorator' => 'OField',
					'type' => 'OField::DATETIME',
					'attribute_type' => 'string',
					'timestamp_precision' => $datetime_precision
				];

			case 'timestamp':
				throw new \RuntimeException(
					"TIMESTAMP field '{$field_name}' cannot be represented faithfully by the ORM DATETIME type."
				);

			case 'tinyint':
				if (preg_match('/^tinyint\(1\)$/D', $column_type) === 1) {
					return [
						'decorator' => 'OField',
						'type' => 'OField::BOOL',
						'attribute_type' => 'bool'
					];
				}

				return [
					'decorator' => 'OField',
					'type' => 'OField::TINYINT',
					'attribute_type' => 'int'
				];

			case 'smallint':
				return [
					'decorator' => 'OField',
					'type' => 'OField::SMALLINT',
					'attribute_type' => 'int'
				];

			case 'mediumint':
				return [
					'decorator' => 'OField',
					'type' => 'OField::MEDIUMINT',
					'attribute_type' => 'int'
				];

			case 'int':
			case 'integer':
				return [
					'decorator' => 'OField',
					'type' => 'OField::INT',
					'attribute_type' => 'int'
				];

			case 'bigint':
				return [
					'decorator' => 'OField',
					'type' => 'OField::BIGINT',
					'attribute_type' => 'int'
				];

			default:
				throw new \RuntimeException(
					"Database type '{$data_type}' for field '{$field_name}' cannot be represented by the ORM."
				);
		}
	}

	/**
	 * Validate an introspected field against the ORM generation contract.
	 *
	 * @param array<string, mixed> $field Introspected field definition.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the field cannot be represented by the ORM.
	 */
	private function validateFieldDefinition(array $field): void {
		try {
			OBuild::validateDatabaseManagedFieldDefinition($field);
			OBuild::validateCollationFieldDefinition($field);
			OBuild::validateTextFieldDefinition($field);
			OBuild::validateJsonFieldDefinition($field);
		} catch (\InvalidArgumentException $exception) {
			throw new \RuntimeException($exception->getMessage(), 0, $exception);
		}
	}

	/**
	 * Decode default metadata transported as hexadecimal UTF-8 bytes.
	 *
	 * Hexadecimal transport prevents an additional character-set
	 * conversion from altering the value on the PDO connection.
	 *
	 * @param mixed $hex Hexadecimal metadata value or SQL NULL.
	 * @param string $field_name Field name.
	 *
	 * @return string|null Decoded value.
	 */
	private function decodeColumnDefaultHex(mixed $hex, string $field_name): ?string {
		if ($hex === null) {
			return null;
		}

		if (
			!is_string($hex) ||
			strlen($hex) % 2 !== 0 ||
			strspn($hex, '0123456789ABCDEFabcdef') !== strlen($hex)
		) {
			throw new \RuntimeException(
				"Invalid hexadecimal default metadata for field '{$field_name}'."
			);
		}

		$value = hex2bin($hex);

		if ($value === false) {
			throw new \RuntimeException("Could not decode default metadata for field '{$field_name}'.");
		}

		return $value;
	}

	/**
	 * Quote a database identifier obtained from metadata.
	 *
	 * @param string $identifier Database, table or column name.
	 *
	 * @return string Quoted SQL identifier.
	 */
	private function quoteMetadataIdentifier(string $identifier): string {
		if ($identifier === '' || str_contains($identifier, "\0")) {
			throw new \RuntimeException('Invalid database metadata identifier.');
		}

		return '`' . str_replace('`', '``', $identifier) . '`';
	}

	/**
	 * Read a literal textual default directly from MariaDB.
	 *
	 * Character-based fields require an existing physical row.
	 * Byte-limited textual defaults can also be evaluated using
	 * a null-extended join when the table is empty.
	 *
	 * This method never inserts, updates or deletes records.
	 *
	 * @param string $table_name Physical table name.
	 * @param string $field_name Field name.
	 * @param string $field_type Canonical ORM textual type.
	 *
	 * @return string|null Native default value, or null if unavailable.
	 */
	private function readNativeTextDefault(
		string $table_name,
		string $field_name,
		string $field_type
	): ?string {
		$table =
			$this->quoteMetadataIdentifier($this->db_name) .
			'.' .
			$this->quoteMetadataIdentifier($table_name);

		$column = 't.' . $this->quoteMetadataIdentifier($field_name);

		$sql = "SELECT HEX(CONVERT(DEFAULT({$column}) USING utf8mb4)) " . 'AS `default_hex` ';

		if (OTextType::isCharacterType($field_type)) {
			$sql .= "FROM {$table} AS t LIMIT 1";
		} elseif (OTextType::isByteLimitedType($field_type) || $field_type === OField::JSON) {
			$sql .= 'FROM (SELECT 1 AS anchor) AS seed ' . "LEFT JOIN {$table} AS t ON 1 = 0";
		} else {
			throw new \RuntimeException("Unsupported textual default recovery type '{$field_type}'.");
		}

		$db = new ODB();

		$db->query($sql);

		$row = $db->next();

		if ($row === null) {
			return null;
		}

		if (!array_key_exists('default_hex', $row)) {
			throw new \RuntimeException("Missing native default metadata for field '{$field_name}'.");
		}

		return $this->decodeColumnDefaultHex($row['default_hex'], $field_name);
	}

	/**
	 * Recover a potentially lossy textual default.
	 *
	 * MariaDB metadata encoded as utf8mb3 may replace supplementary
	 * Unicode characters with question marks.
	 *
	 * A recovered value is accepted only when it matches the original
	 * literal or its potentially lossy metadata representation.
	 *
	 * @param string $table_name Physical table name.
	 * @param string $field_name Field name.
	 * @param string $field_type Canonical ORM textual type.
	 * @param string $default Decoded metadata literal.
	 * @param string $metadata_charset Character set of the metadata.
	 *
	 * @return string Verified default value.
	 */
	private function recoverTextualColumnDefault(
		string $table_name,
		string $field_name,
		string $field_type,
		string $default,
		string $metadata_charset
	): string {
		if (strtolower($metadata_charset) === 'utf8mb4' || !str_contains($default, '?')) {
			return $default;
		}

		$error_message =
			"Cannot safely recover textual default for '{$table_name}.{$field_name}'. " .
			'MariaDB metadata may have lost supplementary Unicode characters. ' .
			'Provide the exact default in an explicit model definition if necessary.';

		try {
			$recovered = $this->readNativeTextDefault($table_name, $field_name, $field_type);
		} catch (\Exception $exception) {
			throw new \RuntimeException($error_message, 0, $exception);
		}

		if ($recovered === null) {
			throw new \RuntimeException($error_message);
		}

		if ($recovered === $default) {
			return $recovered;
		}

		$metadata_representation = preg_replace('/[\x{10000}-\x{10ffff}]/u', '?', $recovered);

		if ($metadata_representation === $default) {
			return $recovered;
		}

		/*
		 * MariaDB JSON default metadata may replace each byte of a
		 * supplementary UTF-8 character with a question mark.
		 *
		 * Supplementary Unicode characters occupy four UTF-8 bytes.
		 * Only accept this representation when the complete native
		 * default matches the potentially lossy metadata.
		 */
		if ($field_type === OField::JSON) {
			$byte_representation = preg_replace('/[\x{10000}-\x{10ffff}]/u', '????', $recovered);

			if ($byte_representation === $default) {
				return $recovered;
			}
		}

		throw new \RuntimeException($error_message);
	}

	/**
	 * Resolve the ORM generation mode from MariaDB column metadata.
	 *
	 * The generation expression is used only to verify that the
	 * metadata describes a generated column. SQL expressions are
	 * never interpreted or included in model definitions.
	 *
	 * @param string $field_name Column name.
	 * @param array<string, mixed> $column Column metadata.
	 *
	 * @return string|null ORM generation mode, or null for an ordinary column.
	 *
	 * @throws \RuntimeException If the generation metadata is inconsistent
	 *                           or cannot be represented by the ORM.
	 */
	private function resolveGeneratedColumnMode(string $field_name, array $column): ?string {
		$is_generated = $column['IS_GENERATED'] ?? null;
		$extra = $column['EXTRA'] ?? null;

		if (
			!is_string($is_generated) ||
			!is_string($extra) ||
			!array_key_exists('GENERATION_EXPRESSION', $column)
		) {
			throw new \RuntimeException(
				"Missing or invalid generation metadata for field '{$field_name}'."
			);
		}

		$expression = $column['GENERATION_EXPRESSION'];

		if ($expression !== null && !is_string($expression)) {
			throw new \RuntimeException(
				"Invalid generation expression metadata for field '{$field_name}'."
			);
		}

		$is_generated = strtoupper(trim($is_generated));
		$extra = strtoupper(trim($extra));
		$expression = trim($expression ?? '');

		if ($is_generated === 'NEVER') {
			if (
				$expression !== '' ||
				preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT|GENERATED)\b/', $extra) === 1
			) {
				throw new \RuntimeException("Inconsistent generation metadata for field '{$field_name}'.");
			}

			return null;
		}

		if ($is_generated !== 'ALWAYS' || $expression === '') {
			throw new \RuntimeException("Inconsistent generation metadata for field '{$field_name}'.");
		}

		if (in_array(strtoupper($expression), ['ROW START', 'ROW END'], true)) {
			throw new \RuntimeException(
				"System-versioned field '{$field_name}' cannot be represented by the ORM."
			);
		}

		return match ($extra) {
			'VIRTUAL GENERATED' => 'OField::VIRTUAL',
			'STORED GENERATED' => 'OField::STORED',
			default => throw new \RuntimeException(
				"Unsupported generated column mode for field '{$field_name}'."
			)
		};
	}

	/**
	 * Recover the physical collation of a textual database column.
	 *
	 * The ORM currently supports utf8mb4 textual columns only.
	 * Missing or unsupported metadata must not be replaced with
	 * the framework's default collation.
	 *
	 * @param string $table_name Physical table name.
	 * @param string $field_name Physical column name.
	 * @param array<string, mixed> $column Column metadata.
	 *
	 * @return string Physical column collation.
	 *
	 * @throws \RuntimeException If the metadata cannot be represented.
	 */
	private function readColumnCollation(
		string $table_name,
		string $field_name,
		array $column
	): string {
		$charset = $column['CHARACTER_SET_NAME'] ?? null;
		$collation = $column['COLLATION_NAME'] ?? null;

		$context = "{$table_name}.{$field_name}";

		if (!is_string($charset) || !is_string($collation)) {
			throw new \RuntimeException(
				"Missing or invalid character set or collation metadata for column '{$context}'."
			);
		}

		if ($charset !== 'utf8mb4') {
			throw new \RuntimeException(
				"Unsupported character set '{$charset}' for column '{$context}': expected utf8mb4."
			);
		}

		try {
			OSqlCollation::assertValid($collation);
		} catch (\InvalidArgumentException $exception) {
			throw new \RuntimeException(
				"Column '{$context}' cannot be represented by the ORM: " . $exception->getMessage(),
				0,
				$exception
			);
		}

		return $collation;
	}

	/**
	 * Get the column definitions for a database table.
	 *
	 * @param string $table_name Table name.
	 *
	 * @return list<array{
	 *     name: string,
	 *     decorator: string,
	 *     comment: string,
	 *         collation?: string,
	 *     attribute_type?: string,
	 *     type?: string,
	 *     unsigned?: bool,
	 *     database_managed?: bool,
	 *     generated?: string|null,
	 *     nullable?: bool,
	 *     default?: string|int|float|bool,
	 *     max?: int,
	 *     precision?: int,
	 *     scale?: int,
	 *     timestamp_precision?: int,
	 *     ref?: string
	 * }> Column definitions.
	 *
	 * @throws \RuntimeException If a database field type or default value cannot
	 *                           be represented by the ORM.
	 */
	private function getColumns(string $table_name): array {
		$sql = "SELECT
		c.`COLUMN_NAME`,
		c.`ORDINAL_POSITION`,
		HEX(CONVERT(c.`COLUMN_DEFAULT` USING utf8mb4)) AS `COLUMN_DEFAULT_HEX`,
		CHARSET(c.`COLUMN_DEFAULT`) AS `COLUMN_DEFAULT_CHARSET`,
		c.`IS_NULLABLE`,
		c.`DATA_TYPE`,
		c.`CHARACTER_MAXIMUM_LENGTH`,
		c.`NUMERIC_PRECISION`,
		c.`NUMERIC_SCALE`,
		c.`DATETIME_PRECISION`,
		c.`COLUMN_TYPE`,
		c.`COLUMN_KEY`,
		c.`EXTRA`,
		c.`IS_GENERATED`,
		c.`GENERATION_EXPRESSION`,
		c.`CHARACTER_SET_NAME`,
		c.`COLLATION_NAME`,
		CASE
			WHEN c.`DATA_TYPE` = 'longtext'
			AND EXISTS (
				SELECT 1
				FROM INFORMATION_SCHEMA.`CHECK_CONSTRAINTS` cc
				WHERE cc.`CONSTRAINT_SCHEMA` = c.`TABLE_SCHEMA`
				AND cc.`TABLE_NAME` = c.`TABLE_NAME`
				AND CAST(cc.`CONSTRAINT_SCHEMA` AS BINARY) =
					CAST(c.`TABLE_SCHEMA` AS BINARY)
				AND CAST(cc.`TABLE_NAME` AS BINARY) =
					CAST(c.`TABLE_NAME` AS BINARY)
				AND CAST(cc.`CHECK_CLAUSE` AS BINARY) =
					CAST(
						CONCAT(
							'json_valid(`',
							REPLACE(c.`COLUMN_NAME`, '`', '``'),
							'`)'
						) AS BINARY
					)
			)
			THEN 1
			ELSE 0
		END AS `HAS_JSON_VALID_CHECK`,
		CAST(CONVERT(c.`COLUMN_COMMENT` USING utf8mb4) AS BINARY) AS `COLUMN_COMMENT`
		FROM INFORMATION_SCHEMA.`COLUMNS` c
		WHERE c.`TABLE_SCHEMA` = :db_name
			AND c.`TABLE_NAME` = :table_name
			AND (
				@@lower_case_table_names <> 0
				OR CAST(c.`TABLE_SCHEMA` AS BINARY) = CAST(:db_name_exact AS BINARY)
			)
			AND CAST(c.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)
		ORDER BY c.`ORDINAL_POSITION`
";

		$db = new ODB();

		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name,
			'table_name' => $table_name,
			'table_name_exact' => $table_name
		]);

		$ret = [];

		while ($res = $db->next()) {
			$field_name = (string) $res['COLUMN_NAME'];

			$generated = $this->resolveGeneratedColumnMode($field_name, $res);

			if (!is_string($res['COLUMN_COMMENT'] ?? null)) {
				throw new \RuntimeException(
					"Invalid comment metadata for column '{$table_name}.{$field_name}'."
				);
			}

			$field = [
				'name' => $field_name,
				'comment' => $res['COLUMN_COMMENT']
			];

			$data_type = strtolower((string) $res['DATA_TYPE']);

			$character_maximum_length = null;

			if (in_array($data_type, ['char', 'varchar'], true)) {
				$raw_length = $res['CHARACTER_MAXIMUM_LENGTH'] ?? null;

				if (is_int($raw_length)) {
					$character_maximum_length = $raw_length;
				} elseif (is_string($raw_length) && preg_match('/^[0-9]+$/D', $raw_length) === 1) {
					$parsed_length = filter_var($raw_length, FILTER_VALIDATE_INT);

					if (is_int($parsed_length)) {
						$character_maximum_length = $parsed_length;
					}
				}
			}

			$type_definition = $this->getColumnTypeDefinition(
				$field_name,
				$data_type,
				(string) $res['COLUMN_TYPE'],
				$character_maximum_length,
				$res['NUMERIC_PRECISION'] === null ? null : (int) $res['NUMERIC_PRECISION'],
				$res['NUMERIC_SCALE'] === null ? null : (int) $res['NUMERIC_SCALE'],
				$res['DATETIME_PRECISION'] ?? null,
				$this->isJsonColumn($res)
			);

			$timestamp_decorator = match ($field_name) {
				'created_at' => 'OCreatedAt',
				'updated_at' => 'OUpdatedAt',
				'deleted_at' => 'ODeletedAt',
				default => null
			};

			if ($timestamp_decorator !== null) {
				if ($generated !== null) {
					throw new \RuntimeException(
						"Automatic timestamp field '{$field_name}' cannot be a generated column."
					);
				}

				if ($type_definition['type'] !== 'OField::DATETIME') {
					throw new \RuntimeException(
						"Automatic timestamp field '{$field_name}' " . 'must use the DATETIME database type.'
					);
				}

				$field['decorator'] = $timestamp_decorator;

				$field['timestamp_precision'] = $type_definition['timestamp_precision'];

				$ret[] = $field;

				continue;
			}

			$field['nullable'] = $res['IS_NULLABLE'] === 'YES';

			$field = [...$field, ...$type_definition];

			$orm_type = substr($field['type'], strlen('OField::'));

			if (OSqlCollation::supportsFieldType($orm_type)) {
				$field['collation'] = $this->readColumnCollation($table_name, $field_name, $res);
			}

			if ($generated !== null) {
				$field['database_managed'] = true;
				$field['generated'] = $generated;

				$this->validateFieldDefinition($field);

				$ret[] = $field;

				continue;
			}

			$column_default = $this->decodeColumnDefaultHex($res['COLUMN_DEFAULT_HEX'], $field_name);

			$default = $this->parseColumnDefault(
				$field_name,
				$field['attribute_type'],
				$column_default,
				$field['type'] ?? null,
				$field['timestamp_precision'] ?? 0,
				$field['unsigned'] ?? false,
				$field['precision'] ?? null,
				$field['scale'] ?? null
			);

			if (
				is_string($default) &&
				is_string($column_default) &&
				str_contains($column_default, '?') &&
				(OTextType::isCharacterType($orm_type) ||
					OTextType::isByteLimitedType($orm_type) ||
					$orm_type === OField::JSON)
			) {
				$default = $this->recoverTextualColumnDefault(
					$table_name,
					$field_name,
					$orm_type,
					$default,
					(string) $res['COLUMN_DEFAULT_CHARSET']
				);
			}

			if ($default !== null) {
				$field['default'] = $default;
			}

			$this->validateFieldDefinition($field);

			$ret[] = $field;
		}

		return $ret;
	}

	/**
	 * Apply primary key information to a model definition.
	 *
	 * @param array{
	 *     name: string,
	 *     comment?: string,
	 *     collation?: string,
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         comment: string,
	 *         collation?: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *         precision?: int,
	 *         scale?: int,
	 *         timestamp_precision?: int,
	 *         ref?: string
	 *     }>,
	 *     refs?: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * } $model Model definition.
	 *
	 * @return array Updated model definition.
	 *
	 * @throws \RuntimeException If a primary key field type cannot be determined.
	 */
	private function getPK(array $model): array {
		$sql = "SELECT
			kcu.`TABLE_SCHEMA`,
			kcu.`TABLE_NAME`,
			kcu.`COLUMN_NAME`,
			kcu.`ORDINAL_POSITION`,
			c.`EXTRA`
			FROM INFORMATION_SCHEMA.`KEY_COLUMN_USAGE` kcu
			JOIN INFORMATION_SCHEMA.`TABLE_CONSTRAINTS` tc
				ON tc.`CONSTRAINT_SCHEMA` = kcu.`CONSTRAINT_SCHEMA`
				AND tc.`TABLE_NAME` = kcu.`TABLE_NAME`
				AND tc.`CONSTRAINT_NAME` = kcu.`CONSTRAINT_NAME`
				AND CAST(tc.`CONSTRAINT_SCHEMA` AS BINARY) =
					CAST(kcu.`CONSTRAINT_SCHEMA` AS BINARY)
				AND CAST(tc.`TABLE_NAME` AS BINARY) =
					CAST(kcu.`TABLE_NAME` AS BINARY)
				AND CAST(tc.`CONSTRAINT_NAME` AS BINARY) =
					CAST(kcu.`CONSTRAINT_NAME` AS BINARY)
			JOIN INFORMATION_SCHEMA.`COLUMNS` c
				ON c.`TABLE_SCHEMA` = kcu.`TABLE_SCHEMA`
				AND c.`TABLE_NAME` = kcu.`TABLE_NAME`
				AND c.`COLUMN_NAME` = kcu.`COLUMN_NAME`
				AND CAST(c.`TABLE_SCHEMA` AS BINARY) =
					CAST(kcu.`TABLE_SCHEMA` AS BINARY)
				AND CAST(c.`TABLE_NAME` AS BINARY) =
					CAST(kcu.`TABLE_NAME` AS BINARY)
				AND CAST(c.`COLUMN_NAME` AS BINARY) =
					CAST(kcu.`COLUMN_NAME` AS BINARY)
			WHERE tc.`CONSTRAINT_TYPE` = 'PRIMARY KEY'
				AND tc.`TABLE_SCHEMA` = :db_name
				AND kcu.`TABLE_NAME` = :table_name
				AND (
					@@lower_case_table_names <> 0
					OR CAST(tc.`TABLE_SCHEMA` AS BINARY) = CAST(:db_name_exact AS BINARY)
				)
				AND CAST(kcu.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)
			ORDER BY kcu.`ORDINAL_POSITION`";

		$db = new ODB();

		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name,
			'table_name' => $model['name'],
			'table_name_exact' => $model['name']
		]);

		while ($res = $db->next()) {
			foreach ($model['fields'] as &$field) {
				if ($field['name'] !== $res['COLUMN_NAME']) {
					continue;
				}

				if (($field['database_managed'] ?? false) || ($field['generated'] ?? null) !== null) {
					throw new \RuntimeException(
						"Database-managed field '{$field['name']}' cannot be used as a primary key."
					);
				}

				if (($field['type'] ?? null) === 'OField::DECIMAL') {
					throw new \RuntimeException(
						"DECIMAL field '{$field['name']}' cannot be used as a primary key by the ORM."
					);
				}

				if (isset($field['timestamp_precision'])) {
					if ($field['timestamp_precision'] !== 0) {
						throw new \RuntimeException(
							"DATETIME field '{$field['name']}' with fractional " .
								'precision cannot be used as a primary key by the ORM.'
						);
					}

					unset($field['timestamp_precision']);
				}

				$attribute_type = $field['attribute_type'] ?? null;
				$field_type = $field['type'] ?? null;

				if (
					!is_string($attribute_type) ||
					!is_string($field_type) ||
					!str_starts_with($field_type, 'OField::')
				) {
					throw new \RuntimeException(
						"Could not determine ORM type for primary key '{$field['name']}'."
					);
				}

				$field['decorator'] = 'OPK';

				$field['incr'] = str_contains(strtolower((string) $res['EXTRA']), 'auto_increment');

				/*
				 * MariaDB represents BOOLEAN using TINYINT(1).
				 * An auto-increment primary key must preserve its
				 * numeric identity instead of being treated as boolean.
				 */
				if ($field['incr'] && $field_type === 'OField::BOOL') {
					$field_type = 'OField::TINYINT';

					$field['type'] = $field_type;
					$field['attribute_type'] = 'int';
				}

				if ($field['incr'] && !OIntegerType::isInteger(substr($field_type, strlen('OField::')))) {
					throw new \RuntimeException(
						"Auto-increment primary key '{$field['name']}' " . 'must use an integer ORM field type.'
					);
				}

				$field['nullable'] = false;

				if ($field['incr']) {
					unset($field['default']);
				}

				unset($field['visible']);

				$this->validateFieldDefinition($field);

				break;
			}

			unset($field);
		}

		return $model;
	}

	/**
	 * Recover physical index metadata for a model.
	 *
	 * Secondary indexes are represented explicitly through OTable.
	 * The primary index is validated but remains represented
	 * by the existing OPK field decorators.
	 *
	 * @param array{
	 *     name: string,
	 *     fields: list<array<string, mixed>>
	 * } $model Model definition with primary key metadata.
	 *
	 * @return array Updated model definition.
	 *
	 * @throws \RuntimeException If index metadata cannot be represented.
	 */
	private function getIndexes(array $model): array {
		$table_name = $model['name'];

		$sql = "SELECT
		CAST(CONVERT(s.`INDEX_NAME` USING utf8mb4) AS BINARY) AS `INDEX_NAME`,
		CAST(CONVERT(s.`COLUMN_NAME` USING utf8mb4) AS BINARY) AS `COLUMN_NAME`,
		s.`NON_UNIQUE`,
		s.`SEQ_IN_INDEX`,
		s.`INDEX_TYPE`,
		s.`COLLATION`,
		s.`SUB_PART`,
		s.`PACKED`,
		s.`IGNORED`,
		CAST(CONVERT(s.`COMMENT` USING utf8mb4) AS BINARY) AS `COMMENT`,
		CAST(CONVERT(s.`INDEX_COMMENT` USING utf8mb4) AS BINARY) AS `INDEX_COMMENT`
		FROM INFORMATION_SCHEMA.`STATISTICS` s
		WHERE s.`TABLE_SCHEMA` = :db_name
			AND s.`TABLE_NAME` = :table_name
			AND (
				@@lower_case_table_names <> 0
				OR CAST(s.`TABLE_SCHEMA` AS BINARY) = CAST(:db_name_exact AS BINARY)
			)
			AND CAST(s.`TABLE_NAME` AS BINARY) = CAST(:table_name_exact AS BINARY)
		ORDER BY CAST(s.`INDEX_NAME` AS BINARY), s.`SEQ_IN_INDEX`";

		$db = new ODB();

		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name,
			'table_name' => $table_name,
			'table_name_exact' => $table_name
		]);

		$indexes = [];

		while ($row = $db->next()) {
			$name = $row['INDEX_NAME'] ?? null;

			if (!OSqlIdentifier::isValid($name)) {
				throw new \RuntimeException("Invalid index name metadata in table '{$table_name}'.");
			}

			$column = $row['COLUMN_NAME'] ?? null;

			if (!OSqlIdentifier::isValid($column)) {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains an invalid column name."
				);
			}

			$index_type = $row['INDEX_TYPE'] ?? null;

			if ($index_type !== 'BTREE') {
				throw new \RuntimeException("Index '{$table_name}.{$name}' requires BTREE metadata.");
			}

			if (($row['COLLATION'] ?? null) !== 'A') {
				throw new \RuntimeException("Index '{$table_name}.{$name}' requires ascending columns.");
			}

			if (!array_key_exists('SUB_PART', $row) || $row['SUB_PART'] !== null) {
				throw new \RuntimeException("Index '{$table_name}.{$name}' requires full-column indexing.");
			}

			if (!array_key_exists('PACKED', $row) || $row['PACKED'] !== null) {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains unsupported packing metadata."
				);
			}

			if (($row['IGNORED'] ?? null) !== 'NO') {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains unsupported ignored-index metadata."
				);
			}

			if (($row['COMMENT'] ?? null) !== '' || ($row['INDEX_COMMENT'] ?? null) !== '') {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains unsupported comment metadata."
				);
			}

			$unique = match ($row['NON_UNIQUE'] ?? null) {
				0, '0' => true,
				1, '1' => false,

				default => throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains invalid uniqueness metadata."
				)
			};

			$key = strtolower($name);

			if (!isset($indexes[$key])) {
				$indexes[$key] = [
					'name' => $name,
					'columns' => [],
					'unique' => $unique
				];
			} elseif ($indexes[$key]['name'] !== $name || $indexes[$key]['unique'] !== $unique) {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains inconsistent metadata."
				);
			}

			$expected_position = count($indexes[$key]['columns']) + 1;

			$position = $row['SEQ_IN_INDEX'] ?? null;

			if ($position !== $expected_position && $position !== (string) $expected_position) {
				throw new \RuntimeException(
					"Index '{$table_name}.{$name}' contains invalid column sequence metadata."
				);
			}

			$indexes[$key]['columns'][] = $column;
		}

		/*
		 * OPK fields determine the primary key order in OModel.
		 * Reject physical primary keys that cannot be replayed
		 * faithfully using the current model representation.
		 */
		$primary_columns = [];

		foreach ($model['fields'] as $field) {
			if ($field['decorator'] === 'OPK') {
				$primary_columns[] = $field['name'];
			}
		}

		$primary_index = $indexes['primary'] ?? null;

		if (
			$primary_index !== null &&
			($primary_index['name'] !== 'PRIMARY' || !$primary_index['unique'])
		) {
			throw new \RuntimeException("Invalid primary index metadata in table '{$table_name}'.");
		}

		if (($primary_index['columns'] ?? []) !== $primary_columns) {
			throw new \RuntimeException(
				"Primary index columns or their order in table '{$table_name}' " .
					'cannot be represented by the model.'
			);
		}

		unset($indexes['primary']);

		try {
			$model['indexes'] = OSqlIndex::normalize(array_values($indexes));

			OBuild::validateTableMetadata(['indexes' => $model['indexes']], $model['fields']);
		} catch (\InvalidArgumentException $exception) {
			throw new \RuntimeException(
				"Indexes in table '{$table_name}' cannot be represented " .
					'by the ORM: ' .
					$exception->getMessage(),
				0,
				$exception
			);
		}

		return $model;
	}

	/**
	 * Recover physical foreign key definitions for database models.
	 *
	 * Foreign key columns are grouped by their physical table
	 * and constraint name, preserving their declared order.
	 *
	 * This method does not generate legacy field references
	 * or inverse relationship methods.
	 *
	 * @param list<array<string, mixed>> $models Model definitions,
	 *     including primary key and explicit index metadata.
	 *
	 * @return list<array<string, mixed>> Updated model definitions.
	 *
	 * @throws \RuntimeException If foreign key metadata cannot
	 *                           be represented by the ORM.
	 */
	private function getForeignKeys(array $models): array {
		$sql = "SELECT
		CAST(CONVERT(rc.`CONSTRAINT_SCHEMA` USING utf8mb4) AS BINARY) AS `CONSTRAINT_SCHEMA`,
		CAST(CONVERT(rc.`TABLE_NAME` USING utf8mb4) AS BINARY) AS `TABLE_NAME`,
		CAST(CONVERT(rc.`CONSTRAINT_NAME` USING utf8mb4) AS BINARY) AS `CONSTRAINT_NAME`,
		CAST(CONVERT(rc.`REFERENCED_TABLE_NAME` USING utf8mb4) AS BINARY) AS `CONSTRAINT_REFERENCED_TABLE_NAME`,
		CAST(CONVERT(kcu.`COLUMN_NAME` USING utf8mb4) AS BINARY) AS `COLUMN_NAME`,
		CAST(CONVERT(kcu.`REFERENCED_TABLE_SCHEMA` USING utf8mb4) AS BINARY) AS `REFERENCED_TABLE_SCHEMA`,
		CAST(CONVERT(kcu.`REFERENCED_TABLE_NAME` USING utf8mb4) AS BINARY) AS `REFERENCED_TABLE_NAME`,
		CAST(CONVERT(kcu.`REFERENCED_COLUMN_NAME` USING utf8mb4) AS BINARY) AS `REFERENCED_COLUMN_NAME`,
		kcu.`ORDINAL_POSITION`,
		rc.`MATCH_OPTION`,
		rc.`DELETE_RULE`,
		rc.`UPDATE_RULE`
		FROM INFORMATION_SCHEMA.`REFERENTIAL_CONSTRAINTS` rc
		LEFT JOIN INFORMATION_SCHEMA.`KEY_COLUMN_USAGE` kcu
			ON kcu.`CONSTRAINT_SCHEMA` = rc.`CONSTRAINT_SCHEMA`
			AND kcu.`TABLE_SCHEMA` = rc.`CONSTRAINT_SCHEMA`
			AND kcu.`TABLE_NAME` = rc.`TABLE_NAME`
			AND kcu.`CONSTRAINT_NAME` = rc.`CONSTRAINT_NAME`
			AND CAST(kcu.`CONSTRAINT_SCHEMA` AS BINARY) =
				CAST(rc.`CONSTRAINT_SCHEMA` AS BINARY)
			AND CAST(kcu.`TABLE_SCHEMA` AS BINARY) =
				CAST(rc.`CONSTRAINT_SCHEMA` AS BINARY)
			AND CAST(kcu.`TABLE_NAME` AS BINARY) =
				CAST(rc.`TABLE_NAME` AS BINARY)
			AND CAST(kcu.`CONSTRAINT_NAME` AS BINARY) =
				CAST(rc.`CONSTRAINT_NAME` AS BINARY)
			AND kcu.`REFERENCED_TABLE_NAME` IS NOT NULL
		WHERE rc.`CONSTRAINT_SCHEMA` = :db_name
			AND (
				@@lower_case_table_names <> 0
				OR CAST(rc.`CONSTRAINT_SCHEMA` AS BINARY) =
					CAST(:db_name_exact AS BINARY)
			)
		ORDER BY
			CAST(rc.`TABLE_NAME` AS BINARY),
			CAST(rc.`CONSTRAINT_NAME` AS BINARY),
			kcu.`ORDINAL_POSITION`";

		$db = new ODB();

		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name
		]);

		$fields_by_table = [];

		foreach ($models as $model) {
			$fields_by_table[$model['name']] = array_column($model['fields'], null, 'name');
		}

		$foreign_keys = [];

		while ($row = $db->next()) {
			$table_name = $row['TABLE_NAME'] ?? null;
			$name = $row['CONSTRAINT_NAME'] ?? null;

			if (!OSqlIdentifier::isValid($table_name) || !OSqlIdentifier::isValid($name)) {
				throw new \RuntimeException('Invalid foreign key identity metadata.');
			}

			$source_schema = $row['CONSTRAINT_SCHEMA'] ?? null;
			$referenced_schema = $row['REFERENCED_TABLE_SCHEMA'] ?? null;

			if (
				!is_string($source_schema) ||
				$source_schema === '' ||
				!is_string($referenced_schema) ||
				$referenced_schema === ''
			) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains invalid schema metadata."
				);
			}

			if ($source_schema !== $referenced_schema) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' references " . 'a different database.'
				);
			}

			$referenced_table = $row['REFERENCED_TABLE_NAME'] ?? null;

			if (
				!OSqlIdentifier::isValid($referenced_table) ||
				$referenced_table !== ($row['CONSTRAINT_REFERENCED_TABLE_NAME'] ?? null)
			) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains invalid " .
						'or inconsistent referenced table metadata.'
				);
			}

			$column = $row['COLUMN_NAME'] ?? null;
			$referenced_column = $row['REFERENCED_COLUMN_NAME'] ?? null;

			if (!OSqlIdentifier::isValid($column) || !OSqlIdentifier::isValid($referenced_column)) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains invalid column metadata."
				);
			}

			if (($row['MATCH_OPTION'] ?? null) !== 'NONE') {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains " . 'unsupported MATCH metadata.'
				);
			}

			if (!isset($fields_by_table[$table_name])) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' belongs to an unknown model table."
				);
			}

			if (!isset($fields_by_table[$referenced_table])) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' references unknown " .
						"model table '{$referenced_table}'."
				);
			}

			if (!isset($fields_by_table[$referenced_table][$referenced_column])) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' references unknown " .
						"column '{$referenced_table}.{$referenced_column}'."
				);
			}

			$referenced_field = $fields_by_table[$referenced_table][$referenced_column];

			if (($referenced_field['generated'] ?? null) !== null) {
				throw new \RuntimeException(
					"Generated database column '{$referenced_table}.{$referenced_column}' " .
						'cannot be referenced by a foreign key.'
				);
			}

			$on_delete = $row['DELETE_RULE'] ?? null;
			$on_update = $row['UPDATE_RULE'] ?? null;

			$key = strtolower($name);

			if (!isset($foreign_keys[$table_name][$key])) {
				$foreign_keys[$table_name][$key] = [
					'name' => $name,
					'columns' => [],
					'referenced_table' => $referenced_table,
					'referenced_columns' => [],
					'on_delete' => $on_delete,
					'on_update' => $on_update
				];
			}

			$definition = &$foreign_keys[$table_name][$key];

			if (
				$definition['name'] !== $name ||
				$definition['referenced_table'] !== $referenced_table ||
				$definition['on_delete'] !== $on_delete ||
				$definition['on_update'] !== $on_update
			) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains inconsistent metadata."
				);
			}

			$expected_position = count($definition['columns']) + 1;

			$position = $row['ORDINAL_POSITION'] ?? null;

			if ($position !== $expected_position && $position !== (string) $expected_position) {
				throw new \RuntimeException(
					"Foreign key '{$table_name}.{$name}' contains invalid " . 'column sequence metadata.'
				);
			}

			$definition['columns'][] = $column;
			$definition['referenced_columns'][] = $referenced_column;

			unset($definition);
		}

		foreach ($models as &$model) {
			$table_name = $model['name'];

			try {
				$model['foreign_keys'] = OSqlForeignKey::normalize(
					array_values($foreign_keys[$table_name] ?? [])
				);

				OBuild::validateTableMetadata(
					[
						'indexes' => $model['indexes'] ?? [],
						'foreign_keys' => $model['foreign_keys']
					],
					$model['fields']
				);
			} catch (\InvalidArgumentException $exception) {
				throw new \RuntimeException(
					"Foreign keys in table '{$table_name}' cannot be represented " .
						'by the ORM: ' .
						$exception->getMessage(),
					0,
					$exception
				);
			}
		}

		unset($model);

		return $models;
	}

	/**
	 * Apply foreign key relationship information to model definitions.
	 *
	 * @param list<array{
	 *     name: string,
	 *     comment?: string,
	 *     collation?: string,
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         comment: string,
	 *         collation?: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *         ref?: string
	 *     }>,
	 *     refs?: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * }> $models Model definitions.
	 *
	 * @return list<array{
	 *     name: string,
	 *     comment?: string,
	 *     collation?: string,
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         comment: string,
	 *         collation?: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *     	   precision?: int,
	 *         scale?: int,
	 *         timestamp_precision?: int,
	 *         ref?: string
	 *     }>,
	 *     refs?: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * }> Updated model definitions.
	 */
	private function getRefs(array $models): array {
		$sql = "SELECT
			kcu.TABLE_NAME,
			kcu.COLUMN_NAME,
			kcu.REFERENCED_TABLE_NAME,
			kcu.REFERENCED_COLUMN_NAME
		FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
		JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
			ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
			AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
			AND rc.TABLE_NAME = kcu.TABLE_NAME
			AND CAST(rc.CONSTRAINT_SCHEMA AS BINARY) =
				CAST(kcu.CONSTRAINT_SCHEMA AS BINARY)
			AND CAST(rc.CONSTRAINT_NAME AS BINARY) =
				CAST(kcu.CONSTRAINT_NAME AS BINARY)
			AND CAST(rc.TABLE_NAME AS BINARY) =
				CAST(kcu.TABLE_NAME AS BINARY)
		WHERE kcu.TABLE_SCHEMA = :db_name
			AND (
				@@lower_case_table_names <> 0
				OR CAST(kcu.TABLE_SCHEMA AS BINARY) = CAST(:db_name_exact AS BINARY)
			)
			AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
		ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION";

		$db = new ODB();
		$db->query($sql, [
			'db_name' => $this->db_name,
			'db_name_exact' => $this->db_name
		]);

		$refs = [];

		while ($res = $db->next()) {
			$refs[] = $res;
		}

		foreach ($refs as $ref) {
			for ($i = 0; $i < count($models); $i++) {
				if ($models[$i]['name'] === $ref['TABLE_NAME']) {
					for ($j = 0; $j < count($models[$i]['fields']); $j++) {
						if ($models[$i]['fields'][$j]['name'] === $ref['COLUMN_NAME']) {
							$models[$i]['fields'][$j]['ref'] =
								$ref['REFERENCED_TABLE_NAME'] . '.' . $ref['REFERENCED_COLUMN_NAME'];

							$this->validateFieldDefinition($models[$i]['fields'][$j]);
						}
					}
				}

				if ($models[$i]['name'] === $ref['REFERENCED_TABLE_NAME']) {
					foreach ($models[$i]['fields'] as $field) {
						if (
							$field['name'] === $ref['REFERENCED_COLUMN_NAME'] &&
							($field['generated'] ?? null) !== null
						) {
							throw new \RuntimeException(
								"Generated database column '{$field['name']}' " .
									'cannot be referenced by a foreign key.'
							);
						}
					}

					if (!isset($models[$i]['refs'])) {
						$models[$i]['refs'] = [];
					}

					$models[$i]['refs'][] = [
						'to' => $ref['TABLE_NAME'],
						'field_from' => $ref['REFERENCED_COLUMN_NAME'],
						'field_to' => $ref['COLUMN_NAME']
					];
				}
			}
		}

		return $models;
	}

	/**
	 * Generate a model class from a table definition.
	 *
	 * @param array{
	 *     name: string,
	 *     comment: string,
	 *     collation: string,
	 *     indexes?: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         unique: bool
	 *     }>,
	 *     foreign_keys?: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         referenced_table: string,
	 *         referenced_columns: list<string>,
	 *         on_delete: string,
	 *         on_update: string
	 *     }>,
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         comment: string,
	 *         collation?: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *         precision?: int,
	 *         scale?: int,
	 *         timestamp_precision?: int,
	 *         ref?: string
	 *     }>,
	 *     refs?: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * } $table Table definition.
	 *
	 * @return void
	 */
	private function generateTable(array $table): void {
		$table_name = OTools::underscoresToCamelCase($table['name'], true);

		$values = [
			'table_name' => $table_name,
			'table' => [
				'name' => $table['name'],
				'comment' => $table['comment'],
				'collation' => $table['collation'],
				'indexes' => $table['indexes'] ?? [],
				'foreign_keys' => $table['foreign_keys'] ?? []
			],
			'class_file' => $this->getConfig()->getDir('app_model') . $table_name . '.php',
			'fields' => $table['fields'],
			'refs' => $table['refs'] ?? []
		];

		$status = OBuild::addModelClass($values);

		switch ($status) {
			case 'ok':
				echo OTools::getMessage('TASK_GENERATE_MODEL_FROM_OK', [
					$values['table_name'],
					$values['class_file']
				]) . "\n";
				break;
			case 'error-exists':
				echo OTools::getMessage('TASK_GENERATE_MODEL_FROM_ERROR_EXISTS', [$values['class_file']]) .
					"\n";
				break;
			case 'error-pk':
				echo OTools::getMessage('TASK_GENERATE_MODEL_FROM_ERROR_PK', [$table['name']]) . "\n";
				break;
			case 'error-created-at':
				echo OTools::getMessage('TASK_GENERATE_MODEL_FROM_ERROR_CREATED_AT', [$table['name']]) .
					"\n";
				break;
			case 'error-updated-at':
				echo OTools::getMessage('TASK_GENERATE_MODEL_FROM_ERROR_UPDATED_AT', [$table['name']]) .
					"\n";
				break;
		}
	}

	/**
	 * Run the task.
	 *
	 * @param array<string, string|false> $options Task options.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the model directory cannot be created.
	 */
	public function run(array $options = []): void {
		$db_name = $this->getConfig()->getDB('name');
		if (empty($db_name)) {
			echo "\n  " .
				$this->getColors()->getColoredString(
					OTools::getMessage('TASK_GENERATE_MODEL_FROM_WARNING'),
					'red'
				) .
				"\n\n";
			echo '  ' . OTools::getMessage('TASK_GENERATE_MODEL_FROM_CONTINUE') . "\n\n";
			exit();
		}
		$this->db_name = $db_name;

		$models = [];
		$tables = $this->getTables();
		foreach ($tables as $table) {
			$model = [
				'name' => $table['table_name'],
				'comment' => $table['table_comment'],
				'collation' => $table['table_collation'],
				'fields' => $this->getColumns($table['table_name'])
			];

			$model = $this->getPK($model);

			$models[] = $model;
		}
		$models = $this->getRefs($models);

		$model_path = $this->getConfig()->getDir('app_model');
		if (!is_dir($model_path) && !mkdir($model_path, 0755, true)) {
			throw new \RuntimeException("Could not create model directory '{$model_path}'.");
		}
		foreach ($models as $model) {
			$this->generateTable($model);
		}
	}
}

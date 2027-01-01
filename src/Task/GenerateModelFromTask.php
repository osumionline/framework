<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Task;

use Osumi\OsumiFramework\Core\OTask;
use Osumi\OsumiFramework\Tools\OTools;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OTimestampPrecision;
use Osumi\OsumiFramework\ORM\OIntegerType;
use Osumi\OsumiFramework\ORM\OFloatType;

/**
 * Generates all model files from a JSON file.
 */
class GenerateModelFromTask extends OTask {
	public function __toString(): string {
		return $this->getColors()->getColoredString('generateModelFrom', 'light_green') .
			': ' .
			OTools::getMessage('TASK_GENERATE_MODEL_FROM');
	}

	/**
	 * Check whether a value can safely be used as a PHP identifier.
	 *
	 * @param string $value Value to validate.
	 *
	 * @return bool Whether the value is a valid PHP identifier.
	 */
	private function isValidIdentifier(string $value): bool {
		return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $value) === 1;
	}

	/**
	 * Validate a DECIMAL value without using floating-point arithmetic.
	 *
	 * Both "." and "," are accepted as decimal separators. The value must fit
	 * within the configured precision and scale without requiring rounding.
	 *
	 * @param string $field_name Field name.
	 * @param string $value Decimal value.
	 * @param int $precision Maximum total number of digits.
	 * @param int $scale Maximum number of fractional digits.
	 * @param bool $unsigned Whether negative values are forbidden.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the value has an invalid format or
	 *                                   exceeds the configured range.
	 */
	private function validateDecimalValue(
		string $field_name,
		string $value,
		int $precision,
		int $scale,
		bool $unsigned = false
	): void {
		$matches = [];

		if (preg_match('/^([+-]?)(\d+)(?:[.,](\d+))?$/D', $value, $matches) !== 1) {
			throw new \InvalidArgumentException(
				"DECIMAL default for field '{$field_name}' has an invalid format."
			);
		}

		$sign = $matches[1];

		$integer_part = ltrim($matches[2], '0');

		if ($integer_part === '') {
			$integer_part = '0';
		}

		$fractional_part = $matches[3] ?? '';

		if (strlen($fractional_part) > $scale) {
			throw new \InvalidArgumentException(
				"DECIMAL default for field '{$field_name}' exceeds scale {$scale}."
			);
		}

		$maximum_integer_digits = $precision - $scale;

		$integer_digits = $integer_part === '0' ? 0 : strlen($integer_part);

		if ($integer_digits > $maximum_integer_digits) {
			throw new \InvalidArgumentException(
				"DECIMAL default for field '{$field_name}' " .
					"exceeds precision {$precision} with scale {$scale}."
			);
		}

		$is_zero = $integer_part === '0' && trim($fractional_part, '0') === '';

		if ($unsigned && $sign === '-' && !$is_zero) {
			throw new \InvalidArgumentException(
				"DECIMAL default for field '{$field_name}' " . 'must be non-negative for unsigned DECIMAL.'
			);
		}
	}

	/**
	 * Validate timestamp precision and literal DATETIME defaults.
	 *
	 * Automatic timestamp decorators inherit the global ORM precision when
	 * timestamp_precision is omitted or null. Regular DATETIME fields use
	 * second precision in both cases.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the precision or default is invalid.
	 */
	private function validateTimestampField(array $field): void {
		$field_type = $field['type'] ?? null;

		$timestamp_precision = $field['timestamp_precision'] ?? null;

		if (array_key_exists('timestamp_precision', $field)) {
			if ($field['decorator'] === 'OField' && $field_type !== 'OField::DATETIME') {
				throw new \InvalidArgumentException(
					'Timestamp precision can only be defined for DATETIME ' .
						"or automatic timestamp field '{$field['name']}'."
				);
			}

			if (
				$timestamp_precision !== null &&
				(!is_int($timestamp_precision) ||
					$timestamp_precision < OTimestampPrecision::MIN_PRECISION ||
					$timestamp_precision > OTimestampPrecision::MAX_PRECISION)
			) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' timestamp_precision " .
						'must be null or an integer between 0 and 6.'
				);
			}
		}

		if (
			$field_type !== 'OField::DATETIME' ||
			!isset($field['default']) ||
			$field['default'] === OField::CURRENT_TIMESTAMP
		) {
			return;
		}

		$effective_precision = $timestamp_precision ?? OTimestampPrecision::DEFAULT_PRECISION;

		if (
			!is_string($field['default']) ||
			OTimestampPrecision::parseDateTimeValue($field['default'], $effective_precision) === null
		) {
			throw new \InvalidArgumentException(
				"DATETIME default for field '{$field['name']}' " .
					'must be a valid date and time representable ' .
					"at precision {$effective_precision}."
			);
		}
	}

	/**
	 * Validate a model field definition.
	 *
	 * @param array<array-key, mixed> $field Field definition to validate.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the field definition is invalid.
	 */
	private function validateField(array $field): void {
		if (
			!array_key_exists('name', $field) ||
			!is_string($field['name']) ||
			!$this->isValidIdentifier($field['name'])
		) {
			throw new \InvalidArgumentException('Every model field must contain a valid "name".');
		}

		if (
			!array_key_exists('decorator', $field) ||
			!is_string($field['decorator']) ||
			!in_array(
				$field['decorator'],
				['OPK', 'OField', 'OCreatedAt', 'OUpdatedAt', 'ODeletedAt'],
				true
			)
		) {
			throw new \InvalidArgumentException(
				"Field '{$field['name']}' contains an invalid decorator."
			);
		}

		OBuild::validateDatabaseManagedFieldDefinition($field);
		OBuild::validateCollationFieldDefinition($field);

		$allowed_keys = match ($field['decorator']) {
			'OPK' => [
				'name',
				'decorator',
				'attribute_type',
				'type',
				'incr',
				'comment',
				'ref',
				'nullable',
				'default',
				'max',
				'unsigned',
				'collation'
			],
			'OField' => [
				'name',
				'decorator',
				'attribute_type',
				'type',
				'nullable',
				'default',
				'max',
				'comment',
				'visible',
				'ref',
				'precision',
				'scale',
				'timestamp_precision',
				'unsigned',
				'database_managed',
				'generated',
				'collation'
			],
			'OCreatedAt', 'OUpdatedAt', 'ODeletedAt' => [
				'name',
				'decorator',
				'comment',
				'timestamp_precision'
			]
		};

		foreach (array_keys($field) as $key) {
			if (!is_string($key) || !in_array($key, $allowed_keys, true)) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' contains unsupported property '{$key}'."
				);
			}
		}

		if ($field['decorator'] === 'OField') {
			if (!array_key_exists('attribute_type', $field) || !is_string($field['attribute_type'])) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' must define an attribute type."
				);
			}
		}

		if (array_key_exists('attribute_type', $field)) {
			if (
				!is_string($field['attribute_type']) ||
				!in_array($field['attribute_type'], ['string', 'int', 'float', 'bool'], true)
			) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' contains an invalid attribute type."
				);
			}
		}

		if (array_key_exists('type', $field)) {
			if (
				!is_string($field['type']) ||
				!in_array(
					$field['type'],
					[
						'OField::TINYINT',
						'OField::SMALLINT',
						'OField::MEDIUMINT',
						'OField::INT',
						'OField::BIGINT',
						'OField::CHAR',
						'OField::VARCHAR',
						'OField::TINYTEXT',
						'OField::MEDIUMTEXT',
						'OField::LONGTEXT',
						'OField::JSON',
						'OField::FLOAT',
						'OField::DOUBLE',
						'OField::BOOL',
						'OField::DATE',
						'OField::DATETIME',
						'OField::DECIMAL',
						'OField::NUMBER',
						'OField::TEXT'
					],
					true
				)
			) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' contains an invalid field type."
				);
			}
		}

		$field_type =
			$field['type'] ??
			match ($field['decorator']) {
				'OPK' => 'OField::INT',

				'OField' => match ($field['attribute_type']) {
					'int' => 'OField::INT',
					'string' => 'OField::VARCHAR',
					'float' => 'OField::FLOAT',
					'bool' => 'OField::BOOL'
				},

				default => null
			};

		if (array_key_exists('unsigned', $field) && !is_bool($field['unsigned'])) {
			throw new \InvalidArgumentException(
				"Field '{$field['name']}' property 'unsigned' must be boolean."
			);
		}

		$unsigned = $field['unsigned'] ?? false;

		$orm_type = $field_type === null ? null : substr($field_type, strlen('OField::'));

		if ($unsigned && ($orm_type === null || !OField::supportsUnsigned($orm_type))) {
			throw new \InvalidArgumentException(
				"ORM field '{$field['name']}' of type '{$orm_type}' " . 'does not support UNSIGNED.'
			);
		}

		if ($unsigned && $orm_type === OField::INT && PHP_INT_SIZE < 8) {
			throw new \InvalidArgumentException(
				"INT UNSIGNED field '{$field['name']}' requires " . 'a 64-bit PHP integer environment.'
			);
		}

		if ($field_type !== null && array_key_exists('attribute_type', $field)) {
			$expected_attribute_type = match ($field_type) {
				'OField::TINYINT',
				'OField::SMALLINT',
				'OField::MEDIUMINT',
				'OField::INT',
				'OField::NUMBER'
					=> 'int',

				'OField::BIGINT' => $unsigned ? 'string' : 'int',

				'OField::FLOAT', 'OField::DOUBLE' => 'float',

				'OField::BOOL' => 'bool',

				'OField::CHAR',
				'OField::VARCHAR',
				'OField::TEXT',
				'OField::TINYTEXT',
				'OField::MEDIUMTEXT',
				'OField::LONGTEXT',
				'OField::JSON',
				'OField::DATE',
				'OField::DATETIME',
				'OField::DECIMAL'
					=> 'string'
			};

			if ($field['attribute_type'] !== $expected_attribute_type) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' type '{$field_type}' is incompatible with PHP attribute type '{$field['attribute_type']}'."
				);
			}
		}

		$this->validateTimestampField($field);

		if (
			array_key_exists('default', $field) &&
			$field['default'] === OField::CURRENT_TIMESTAMP &&
			$field_type !== 'OField::DATETIME'
		) {
			throw new \InvalidArgumentException(
				"CURRENT_TIMESTAMP default can only be used with DATETIME field '{$field['name']}'."
			);
		}

		$has_precision = array_key_exists('precision', $field);

		$has_scale = array_key_exists('scale', $field);

		if ($field_type === 'OField::DECIMAL') {
			if ($field['decorator'] === 'OPK') {
				throw new \InvalidArgumentException(
					"Primary key field '{$field['name']}' cannot use OField::DECIMAL."
				);
			}

			if ($field['decorator'] !== 'OField') {
				throw new \InvalidArgumentException(
					"DECIMAL field '{$field['name']}' must use the OField decorator."
				);
			}

			$precision = $field['precision'] ?? OField::DECIMAL_DEFAULT_PRECISION;

			$scale = $field['scale'] ?? OField::DECIMAL_DEFAULT_SCALE;

			if (!is_int($precision) || $precision < 1 || $precision > OField::DECIMAL_MAX_PRECISION) {
				throw new \InvalidArgumentException(
					"DECIMAL field '{$field['name']}' precision must be between 1 and " .
						OField::DECIMAL_MAX_PRECISION .
						'.'
				);
			}

			if (!is_int($scale) || $scale < 0 || $scale > OField::DECIMAL_MAX_SCALE) {
				throw new \InvalidArgumentException(
					"DECIMAL field '{$field['name']}' scale must be between 0 and " .
						OField::DECIMAL_MAX_SCALE .
						'.'
				);
			}

			if ($scale > $precision) {
				throw new \InvalidArgumentException(
					"DECIMAL field '{$field['name']}' scale cannot be greater than its precision."
				);
			}

			if (array_key_exists('default', $field) && $field['default'] !== null) {
				if (!is_string($field['default'])) {
					throw new \InvalidArgumentException(
						"DECIMAL field '{$field['name']}' default value must be a string."
					);
				}

				$this->validateDecimalValue(
					$field['name'],
					$field['default'],
					$precision,
					$scale,
					$unsigned
				);
			}
		} elseif ($has_precision || $has_scale) {
			throw new \InvalidArgumentException(
				"Precision and scale can only be defined for OField::DECIMAL field '{$field['name']}'."
			);
		}

		if ($field['decorator'] === 'OPK') {
			$is_incremental = $field['incr'] ?? true;

			if ($is_incremental && !OIntegerType::isInteger(substr($field_type, strlen('OField::')))) {
				throw new \InvalidArgumentException(
					"Auto-increment primary key '{$field['name']}' " . 'must use an integer ORM field type.'
				);
			}

			if ($is_incremental && array_key_exists('default', $field) && $field['default'] !== null) {
				throw new \InvalidArgumentException(
					"Auto-increment primary key '{$field['name']}' cannot define a default value."
				);
			}
		}

		foreach (['nullable', 'incr', 'visible'] as $key) {
			if (array_key_exists($key, $field) && !is_bool($field[$key])) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' property '{$key}' must be boolean."
				);
			}
		}

		if (array_key_exists('max', $field) && (!is_int($field['max']) || $field['max'] <= 0)) {
			throw new \InvalidArgumentException(
				"Field '{$field['name']}' property 'max' must be a positive integer."
			);
		}

		if (array_key_exists('comment', $field) && !is_string($field['comment'])) {
			throw new \InvalidArgumentException(
				"Field '{$field['name']}' property 'comment' must be a string."
			);
		}

		if (array_key_exists('ref', $field)) {
			if (!is_string($field['ref'])) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' property 'ref' must be a string."
				);
			}

			if (
				$field['ref'] !== '' &&
				preg_match('/^[A-Za-z_][A-Za-z0-9_]*\.[A-Za-z_][A-Za-z0-9_]*$/D', $field['ref']) !== 1
			) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' contains an invalid reference."
				);
			}
		}

		if (
			array_key_exists('default', $field) &&
			$field['default'] !== null &&
			!is_string($field['default']) &&
			!is_int($field['default']) &&
			!is_float($field['default']) &&
			!is_bool($field['default'])
		) {
			throw new \InvalidArgumentException(
				"Field '{$field['name']}' contains an unsupported default value."
			);
		}

		if ($orm_type !== null && isset($field['default'])) {
			try {
				if ($unsigned && OIntegerType::supportsUnsigned($orm_type)) {
					OIntegerType::normalizeUnsignedValue($field['name'], $orm_type, $field['default']);
				} elseif (OIntegerType::hasExplicitSignedRange($orm_type)) {
					OIntegerType::normalizeSignedValue($field['name'], $orm_type, $field['default']);
				} elseif (OFloatType::isFloatingPoint($orm_type)) {
					OFloatType::normalizeValue($field['name'], $orm_type, $field['default'], $unsigned);
				}
			} catch (\UnexpectedValueException $exception) {
				throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
			}
		}

		OBuild::validateTextFieldDefinition($field);

		OBuild::validateJsonFieldDefinition($field);
	}

	/**
	 * Validate a model reference definition.
	 *
	 * @param array<array-key, mixed> $ref Reference definition to validate.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the reference definition is invalid.
	 */
	private function validateRef(array $ref): void {
		$required_keys = ['to', 'field_from', 'field_to'];

		if (
			count($ref) !== count($required_keys) ||
			array_diff(array_keys($ref), $required_keys) !== []
		) {
			throw new \InvalidArgumentException(
				'Every model reference must contain only "to", "field_from" and "field_to".'
			);
		}

		foreach ($required_keys as $key) {
			if (
				!array_key_exists($key, $ref) ||
				!is_string($ref[$key]) ||
				!$this->isValidIdentifier($ref[$key])
			) {
				throw new \InvalidArgumentException(
					"Model reference property '{$key}' must be a valid identifier."
				);
			}
		}
	}

	/**
	 * Validate a model table definition.
	 *
	 * @param array<array-key, mixed> $table Table definition to validate.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the table definition is invalid.
	 */
	private function validateTable(array $table): void {
		foreach (array_keys($table) as $key) {
			if (!is_string($key) || !in_array($key, ['name', 'table', 'fields', 'refs'], true)) {
				throw new \InvalidArgumentException("Unsupported model property '{$key}'.");
			}
		}

		if (
			!array_key_exists('name', $table) ||
			!is_string($table['name']) ||
			!$this->isValidIdentifier($table['name'])
		) {
			throw new \InvalidArgumentException('Every model must contain a valid "name".');
		}

		if (
			!array_key_exists('fields', $table) ||
			!is_array($table['fields']) ||
			!array_is_list($table['fields']) ||
			$table['fields'] === []
		) {
			throw new \InvalidArgumentException(
				"Model '{$table['name']}' must contain a non-empty field list."
			);
		}

		foreach ($table['fields'] as $field) {
			if (!is_array($field)) {
				throw new \InvalidArgumentException(
					"Every field in model '{$table['name']}' must be an array."
				);
			}

			$this->validateField($field);
		}

		if (array_key_exists('table', $table)) {
			OBuild::validateTableMetadata($table['table'], $table['fields']);
		}

		if (array_key_exists('refs', $table)) {
			if (!is_array($table['refs']) || !array_is_list($table['refs'])) {
				throw new \InvalidArgumentException(
					"Model '{$table['name']}' property 'refs' must be a list."
				);
			}

			foreach ($table['refs'] as $ref) {
				if (!is_array($ref)) {
					throw new \InvalidArgumentException(
						"Every reference in model '{$table['name']}' must be an array."
					);
				}

				$this->validateRef($ref);
			}
		}
	}

	/**
	 * Ensure that new constraint list properties are represented
	 * as actual JSON arrays, including empty lists.
	 *
	 * Associative JSON decoding alone cannot distinguish every
	 * JSON object from an array.
	 *
	 * @param string $content Original JSON document.
	 *
	 * @return void
	 */
	private function validateConstraintJsonLists(string $content): void {
		$document = json_decode($content, false, 512, JSON_THROW_ON_ERROR);

		foreach ((array) $document->model as $model) {
			if (!is_object($model) || !isset($model->table) || !is_object($model->table)) {
				continue;
			}

			foreach (['indexes', 'foreign_keys'] as $key) {
				if (!property_exists($model->table, $key)) {
					continue;
				}

				$definitions = $model->table->{$key};

				if (!is_array($definitions)) {
					throw new \InvalidArgumentException(
						"Model table property '{$key}' must be a JSON array."
					);
				}

				$column_keys = $key === 'foreign_keys' ? ['columns', 'referenced_columns'] : ['columns'];

				foreach ($definitions as $definition) {
					if (!is_object($definition)) {
						throw new \InvalidArgumentException(
							"Every definition in '{$key}' must be a JSON object."
						);
					}

					foreach ($column_keys as $column_key) {
						if (
							property_exists($definition, $column_key) &&
							!is_array($definition->{$column_key})
						) {
							throw new \InvalidArgumentException(
								"Constraint property '{$column_key}' " . 'must be a JSON array.'
							);
						}
					}
				}
			}
		}
	}

	/**
	 * Load models from a JSON definition.
	 *
	 * @param string $content JSON content containing the model definitions.
	 *
	 * @return void
	 *
	 * @throws \JsonException If the content contains invalid JSON.
	 * @throws \InvalidArgumentException If the model definition has an invalid structure.
	 */
	private function loadFile(string $content): void {
		$data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

		if (
			!is_array($data) ||
			!array_key_exists('model', $data) ||
			!is_array($data['model']) ||
			!array_is_list($data['model'])
		) {
			throw new \InvalidArgumentException('The model definition must contain a "model" list.');
		}

		$this->validateConstraintJsonLists($content);

		foreach ($data['model'] as $table) {
			if (!is_array($table)) {
				throw new \InvalidArgumentException('Each model definition must be an array.');
			}

			$this->validateTable($table);
		}

		/*
		 * Validate the complete document before generating any file.
		 *
		 * This avoids leaving a partially generated model set if one of the
		 * later definitions is invalid.
		 */
		foreach ($data['model'] as $table) {
			$this->generateTable($table);
		}
	}

	/**
	 * Generate a model class from a validated table definition.
	 *
	 * @param array{
	 *     name: string,
	 *     table?: array{
	 *         name?: string|null,
	 *         comment?: string,
	 *         collation?: string|null,
	 *         indexes?: list<array{
	 *             name: string,
	 *             columns: list<string>,
	 *             unique: bool
	 *         }>,
	 *         foreign_keys?: list<array{
	 *             name: string,
	 *             columns: list<string>,
	 *             referenced_table: string,
	 *             referenced_columns: list<string>,
	 *             on_delete?: string,
	 *             on_update?: string
	 *         }>
	 *     },
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *         comment?: string,
	 *         collation?: string|null,
	 *         precision?: int,
	 *         scale?: int,
	 *         timestamp_precision?: int|null,
	 *         visible?: bool,
	 *         ref?: string,
	 *         incr?: bool
	 *     }>,
	 *     refs?: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * } $table Validated table definition.
	 *
	 * @return void
	 */
	private function generateTable(array $table): void {
		$table_name = OTools::underscoresToCamelCase($table['name'], true);

		$values = [
			'table_name' => $table_name,
			'table' => $table['table'] ?? [],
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
	 * @param array<string, string|false> $options Task options. The "file" option
	 *                                             contains the model definition
	 *                                             file path.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the model file or its definitions are
	 *                                   unsafe or invalid.
	 * @throws \JsonException If the model file contains invalid JSON.
	 * @throws \RuntimeException If the model definition file cannot be read.
	 */
	public function run(array $options = []): void {
		if (
			!array_key_exists('file', $options) ||
			!is_string($options['file']) ||
			$options['file'] === ''
		) {
			echo "\n" .
				'  ' .
				$this->getColors()->getColoredString(
					OTools::getMessage('TASK_GENERATE_MODEL_FROM_WARNING'),
					'red'
				) .
				"\n\n";

			echo '  ' . OTools::getMessage('TASK_GENERATE_MODEL_FROM_CONTINUE') . "\n\n";

			exit();
		}

		$base_path = realpath($this->getConfig()->getDir('base'));

		$file_path = realpath($this->getConfig()->getDir('base') . $options['file']);

		if ($base_path === false) {
			throw new \RuntimeException('Could not resolve the project base directory.');
		}

		if ($file_path === false || !is_file($file_path)) {
			echo "\n" .
				'  ' .
				$this->getColors()->getColoredString(
					OTools::getMessage('TASK_GENERATE_MODEL_FROM_WARNING'),
					'red'
				) .
				"\n\n";

			echo '  ' . OTools::getMessage('TASK_GENERATE_MODEL_FROM_FILE_NOT_FOUND') . "\n\n";

			exit();
		}

		$normalized_base_path = rtrim(str_replace('\\', '/', $base_path), '/');

		$normalized_file_path = str_replace('\\', '/', $file_path);

		if (PHP_OS_FAMILY === 'Windows') {
			$normalized_base_path = strtolower($normalized_base_path);

			$normalized_file_path = strtolower($normalized_file_path);
		}

		if (!str_starts_with($normalized_file_path, $normalized_base_path . '/')) {
			throw new \InvalidArgumentException(
				'The model definition file must be located inside the project directory.'
			);
		}

		$content = file_get_contents($file_path);

		if ($content === false) {
			throw new \RuntimeException("Unable to read model definition file '{$file_path}'.");
		}

		$this->loadFile($content);
	}
}

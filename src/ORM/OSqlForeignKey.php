<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use InvalidArgumentException;

/**
 * Validation rules for explicit SQL foreign key metadata.
 *
 * @internal
 */
final class OSqlForeignKey {
	private const array ACTIONS = ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL'];

	private const array DEFINITION_KEYS = [
		'name',
		'columns',
		'referenced_table',
		'referenced_columns',
		'on_delete',
		'on_update'
	];

	private function __construct() {}

	/**
	 * Validate and normalize explicit foreign key definitions.
	 *
	 * @param array<array-key, mixed> $foreign_keys Raw definitions.
	 *
	 * @return list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     referenced_table: string,
	 *     referenced_columns: list<string>,
	 *     on_delete: string,
	 *     on_update: string
	 * }> Validated definitions.
	 */
	public static function normalize(array $foreign_keys): array {
		if (!array_is_list($foreign_keys)) {
			throw new InvalidArgumentException('Foreign key definitions must be a list.');
		}

		$result = [];
		$names = [];

		foreach ($foreign_keys as $position => $definition) {
			if (
				!is_array($definition) ||
				!isset(
					$definition['name'],
					$definition['columns'],
					$definition['referenced_table'],
					$definition['referenced_columns']
				) ||
				array_diff(array_keys($definition), self::DEFINITION_KEYS) !== []
			) {
				throw new InvalidArgumentException(
					"Invalid foreign key definition at position {$position}."
				);
			}

			$name = $definition['name'];

			if (!OSqlIdentifier::isValid($name)) {
				throw new InvalidArgumentException("Invalid foreign key name at position {$position}.");
			}

			$normalized_name = strtolower($name);

			if (isset($names[$normalized_name])) {
				throw new InvalidArgumentException("Duplicate foreign key name '{$name}'.");
			}

			$names[$normalized_name] = true;

			$referenced_table = $definition['referenced_table'];

			if (!OSqlIdentifier::isValid($referenced_table)) {
				throw new InvalidArgumentException(
					"Foreign key '{$name}' has an invalid referenced table."
				);
			}

			$columns = self::normalizeColumns($definition['columns'], $name, 'columns');

			$referenced_columns = self::normalizeColumns(
				$definition['referenced_columns'],
				$name,
				'referenced_columns'
			);

			if (count($columns) !== count($referenced_columns)) {
				throw new InvalidArgumentException(
					"Foreign key '{$name}' must define the same number " . 'of local and referenced columns.'
				);
			}

			$result[] = [
				'name' => $name,
				'columns' => $columns,
				'referenced_table' => $referenced_table,
				'referenced_columns' => $referenced_columns,
				'on_delete' => self::normalizeAction($definition, $name, 'on_delete'),
				'on_update' => self::normalizeAction($definition, $name, 'on_update')
			];
		}

		return $result;
	}

	/**
	 * Validate an ordered, non-empty list of column identifiers.
	 *
	 * @param mixed $value Raw column list.
	 * @param string $name Foreign key name.
	 * @param string $property Definition property name.
	 *
	 * @return list<string> Validated column names.
	 */
	private static function normalizeColumns(mixed $value, string $name, string $property): array {
		if (!is_array($value) || !array_is_list($value) || $value === []) {
			throw new InvalidArgumentException(
				"Foreign key '{$name}' must define {$property} " . 'as a non-empty list.'
			);
		}

		$columns = [];
		$names = [];

		foreach ($value as $column) {
			if (!OSqlIdentifier::isValid($column)) {
				throw new InvalidArgumentException(
					"Foreign key '{$name}' contains an invalid " . "column name in {$property}."
				);
			}

			$normalized_name = strtolower($column);

			if (isset($names[$normalized_name])) {
				throw new InvalidArgumentException(
					"Foreign key '{$name}' contains duplicate " . "column '{$column}' in {$property}."
				);
			}

			$names[$normalized_name] = true;
			$columns[] = $column;
		}

		return $columns;
	}

	/**
	 * Validate an optional referential action.
	 *
	 * @param array<array-key, mixed> $definition Foreign key definition.
	 * @param string $name Foreign key name.
	 * @param string $property Action property name.
	 *
	 * @return string Validated referential action.
	 */
	private static function normalizeAction(
		array $definition,
		string $name,
		string $property
	): string {
		if (!array_key_exists($property, $definition)) {
			return 'NO ACTION';
		}

		$action = $definition[$property];

		if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
			throw new InvalidArgumentException(
				"Foreign key '{$name}' has an unsupported " . "referential action in {$property}."
			);
		}

		return $action;
	}

	/**
	 * Validate foreign keys against an initialized model schema.
	 *
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     referenced_table: string,
	 *     referenced_columns: list<string>,
	 *     on_delete: string,
	 *     on_update: string
	 * }> $foreign_keys Validated foreign key definitions.
	 * @param array<string, array<string, mixed>> $fields Model fields.
	 * @param list<string> $primary_key Primary key columns.
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }> $indexes Explicit index definitions.
	 *
	 * @return void
	 */
	public static function assertModelCompatibility(
		array $foreign_keys,
		array $fields,
		array $primary_key,
		array $indexes
	): void {
		foreach ($foreign_keys as $foreign_key) {
			$name = $foreign_key['name'];

			$requires_nullable =
				$foreign_key['on_delete'] === 'SET NULL' || $foreign_key['on_update'] === 'SET NULL';

			foreach ($foreign_key['columns'] as $column) {
				if (!isset($fields[$column])) {
					throw new InvalidArgumentException(
						"Foreign key '{$name}' references unknown " . "model column '{$column}'."
					);
				}

				$field = $fields[$column];
				$type = $field['type'];

				if (OTextType::isByteLimitedType($type) || $type === OField::JSON) {
					throw new InvalidArgumentException(
						"Foreign key '{$name}' cannot use column " . "'{$column}' of type '{$type}'."
					);
				}

				if ($field['generated'] !== null) {
					throw new InvalidArgumentException(
						"Foreign key '{$name}' cannot use generated " . "column '{$column}'."
					);
				}

				if (($field['ref'] ?? '') !== '') {
					throw new InvalidArgumentException(
						"Foreign key '{$name}' conflicts with legacy " . "ref on column '{$column}'."
					);
				}

				if ($requires_nullable && (!$field['nullable'] || in_array($column, $primary_key, true))) {
					throw new InvalidArgumentException(
						"Foreign key '{$name}' uses SET NULL on " . "non-nullable column '{$column}'."
					);
				}
			}

			if (!self::hasSupportingIndex($foreign_key['columns'], $primary_key, $indexes)) {
				throw new InvalidArgumentException(
					"Foreign key '{$name}' requires a supporting index " .
						'or primary key with matching leading columns.'
				);
			}
		}
	}

	/**
	 * Determine whether a primary key or explicit index covers
	 * the foreign key columns in their declared order.
	 *
	 * @param list<string> $columns Foreign key columns.
	 * @param list<string> $primary_key Primary key columns.
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }> $indexes Explicit index definitions.
	 *
	 * @return bool Whether a supporting index exists.
	 */
	private static function hasSupportingIndex(
		array $columns,
		array $primary_key,
		array $indexes
	): bool {
		$length = count($columns);

		if (array_slice($primary_key, 0, $length) === $columns) {
			return true;
		}

		foreach ($indexes as $index) {
			if (array_slice($index['columns'], 0, $length) === $columns) {
				return true;
			}
		}

		return false;
	}
}

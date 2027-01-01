<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use InvalidArgumentException;

/**
 * Validation rules for explicit SQL index metadata.
 *
 * @internal
 */
final class OSqlIndex {
	private function __construct() {}

	/**
	 * Validate and normalize explicit index definitions.
	 *
	 * @param array<array-key, mixed> $indexes Raw index definitions.
	 *
	 * @return list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }> Validated index definitions.
	 *
	 * @throws InvalidArgumentException If a definition is invalid.
	 */
	public static function normalize(array $indexes): array {
		if (!array_is_list($indexes)) {
			throw new InvalidArgumentException('Index definitions must be a list.');
		}

		$result = [];
		$names = [];

		foreach ($indexes as $position => $index) {
			if (
				!is_array($index) ||
				count($index) !== 3 ||
				!isset($index['name'], $index['columns'], $index['unique'])
			) {
				throw new InvalidArgumentException(
					"Index definition at position {$position} must contain " .
						'exactly name, columns and unique.'
				);
			}

			$name = $index['name'];

			if (!self::isValidIdentifier($name)) {
				throw new InvalidArgumentException("Invalid index name at position {$position}.");
			}

			$normalized_name = strtolower($name);

			if ($normalized_name === 'primary') {
				throw new InvalidArgumentException('PRIMARY is a reserved index name.');
			}

			if (isset($names[$normalized_name])) {
				throw new InvalidArgumentException("Duplicate index name '{$name}'.");
			}

			$names[$normalized_name] = true;

			if (
				!is_array($index['columns']) ||
				!array_is_list($index['columns']) ||
				$index['columns'] === []
			) {
				throw new InvalidArgumentException(
					"Index '{$name}' must define a non-empty list of columns."
				);
			}

			$columns = [];
			$column_names = [];

			foreach ($index['columns'] as $column) {
				if (!self::isValidIdentifier($column)) {
					throw new InvalidArgumentException("Index '{$name}' contains an invalid column name.");
				}

				$normalized_column = strtolower($column);

				if (isset($column_names[$normalized_column])) {
					throw new InvalidArgumentException(
						"Index '{$name}' contains duplicate column '{$column}'."
					);
				}

				$column_names[$normalized_column] = true;
				$columns[] = $column;
			}

			if (!is_bool($index['unique'])) {
				throw new InvalidArgumentException("Index '{$name}' must define unique as a boolean.");
			}

			$result[] = [
				'name' => $name,
				'columns' => $columns,
				'unique' => $index['unique']
			];
		}

		return $result;
	}

	/**
	 * Validate index columns against an initialized model schema.
	 *
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }> $indexes Validated index definitions.
	 * @param array<string, array<string, mixed>> $fields Model fields.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException If a column is unknown
	 *                                   or cannot be indexed.
	 */
	public static function assertModelColumns(array $indexes, array $fields): void {
		foreach ($indexes as $index) {
			foreach ($index['columns'] as $column) {
				if (!isset($fields[$column])) {
					throw new InvalidArgumentException(
						"Index '{$index['name']}' references unknown " . "model column '{$column}'."
					);
				}

				$type = $fields[$column]['type'];

				if (OTextType::isByteLimitedType($type) || $type === OField::JSON) {
					throw new InvalidArgumentException(
						"Index '{$index['name']}' cannot use column " .
							"'{$column}' of type '{$type}' as a full-column BTREE index."
					);
				}
			}
		}
	}

	/**
	 * Check whether a value is a supported SQL identifier.
	 *
	 * @param mixed $value Candidate identifier.
	 *
	 * @return bool Whether the identifier is valid.
	 */
	private static function isValidIdentifier(mixed $value): bool {
		return is_string($value) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $value) === 1;
	}
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use PDO;
use PDOStatement;
use PDOException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use DateTimeImmutable;
use Exception;
use WeakReference;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OFloatType;
use Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;

abstract class OModel {
	// Class properties
	protected bool $initialized = false;
	protected bool $is_new_record = true;

	/**
	 * Whether a successful INSERT could not provide a usable identity.
	 */
	private bool $insert_identity_unavailable = false;

	/**
	 * @var array<string, mixed>
	 */
	protected array $original_values = [];

	/**
	 * @var array<class-string, array{
	 *     table_name: string,
	 *     table_comment: string,
	 *     table_collation: string|null,
	 *     table_indexes: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         unique: bool
	 *     }>,
	 *     table_foreign_keys: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         referenced_table: string,
	 *         referenced_columns: list<string>,
	 *         on_delete: string,
	 *         on_update: string
	 *     }>,
	 *     fields: array<string, array{
	 *         name: string,
	 *         type: string,
	 *         unsigned: bool,
	 *         nullable: bool,
	 *         default: mixed,
	 *         max: int|null,
	 *         comment: string,
	 *         collation: string|null,
	 *         precision: int|null,
	 *         scale: int|null,
	 *         timestamp_precision: int|null,
	 *         visible: bool,
	 *         ref: string|null,
	 *         database_managed: bool,
	 *         generated: string|null,
	 *         primary?: bool,
	 *         auto_increment?: bool
	 *     }>,
	 *     primary_key: list<string>,
	 *     database_managed_fields: list<string>,
	 *     created_at: string|null,
	 *     updated_at: string|null,
	 *     deleted_at: string|null
	 * }>
	 */
	protected static array $schema_cache = [];

	/**
	 * Cached SQL column projections indexed by model class.
	 *
	 * @var array<class-string, string>
	 */
	private static array $select_projection_cache = [];

	/**
	 * Cache the most recently resolved effective schema for each model class.
	 *
	 * @var array<class-string, array{
	 *     precision: int,
	 *     timezone: string,
	 *     source: array<string, mixed>,
	 *     schema: array<string, mixed>
	 * }>
	 */
	private static array $effective_schema_cache = [];

	/**
	 * @var array<class-string, bool>
	 */
	protected static array $model_validated = [];

	/**
	 * Cached database result rows indexed by query cache key.
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	protected static array $results_cache = [];

	/**
	 * Weak reference to the PDO connection associated with
	 * the current result cache.
	 */
	private static ?WeakReference $results_cache_connection = null;

	/**
	 * Weak reference to the framework context associated
	 * with the current result cache.
	 */
	private static ?WeakReference $results_cache_core = null;

	/**
	 * Weak reference to the configuration associated
	 * with the current result cache.
	 */
	private static ?WeakReference $results_cache_config = null;

	/**
	 * Create a model instance.
	 *
	 * @param array<array-key, mixed> $data Initial field values.
	 *
	 * @throws \InvalidArgumentException If an input key does not match a model
	 *                                   field.
	 * @throws \UnexpectedValueException If a field value cannot be normalized.
	 */
	public function __construct(array $data = []) {
		$this->validateModel();
		$this->initializeModel();
		$this->assignValues($data);
	}

	/**
	 * Check model validation, only done on first instantiation of a model class
	 *
	 * @return void
	 */
	protected function validateModel(): void {
		$class_name = static::class;

		// Si el modelo ya ha sido validado, salimos
		if (isset(self::$model_validated[$class_name]) && self::$model_validated[$class_name]) {
			return;
		}

		$reflection = new ReflectionClass($this);
		$properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);

		$has_primary_key = false;
		$has_created_at = 0;
		$has_updated_at = 0;
		$has_deleted_at = 0;

		foreach ($properties as $property) {
			$attributes = $property->getAttributes();
			$orm_attribute_count = 0;

			foreach ($attributes as $attribute) {
				$attr_instance = $attribute->newInstance();

				if ($attr_instance instanceof OPK) {
					$orm_attribute_count++;
					$has_primary_key = true;

					$this->validateFieldType($property, $attr_instance);
				} elseif ($attr_instance instanceof OField) {
					$orm_attribute_count++;

					$this->validateFieldType($property, $attr_instance);
				} elseif ($attr_instance instanceof OCreatedAt) {
					$orm_attribute_count++;
					$has_created_at++;

					$this->validateTimestampFieldType($property);
				} elseif ($attr_instance instanceof OUpdatedAt) {
					$orm_attribute_count++;
					$has_updated_at++;

					$this->validateTimestampFieldType($property);
				} elseif ($attr_instance instanceof ODeletedAt) {
					$orm_attribute_count++;
					$has_deleted_at++;

					$this->validateTimestampFieldType($property);
				}
			}

			if ($orm_attribute_count > 1) {
				throw new Exception(
					"Model property '{$property->getName()}' cannot define more than one ORM field attribute."
				);
			}
		}

		// Validate primary key
		if (!$has_primary_key) {
			throw new Exception("Model '{$class_name}' doesn't have a primary key field (OPK) defined.");
		}

		// Validate mandatory created_at and updated_at fields
		if ($has_created_at === 0) {
			throw new Exception(
				"Model '{$class_name}' doesn't have a created at field (OCreatedAt) defined."
			);
		}
		if ($has_created_at > 1) {
			throw new Exception(
				"Model '{$class_name}' can't have more than one created at field (OCreatedAt) defined."
			);
		}
		if ($has_updated_at === 0) {
			throw new Exception(
				"Model '{$class_name}' doesn't have an updated at field (OUpdatedAt) defined."
			);
		}
		if ($has_updated_at > 1) {
			throw new Exception(
				"Model '{$class_name}' can't have more than one updated at field (OUpdatedAt) defined."
			);
		}
		if ($has_deleted_at > 1) {
			throw new Exception(
				"Model '{$class_name}' can't have more than one deleted at field (ODeletedAt) defined."
			);
		}

		// Mark model as validated
		self::$model_validated[$class_name] = true;
	}

	/**
	 * Normalize an exact DECIMAL value without using floating-point arithmetic.
	 *
	 * Both "." and "," are accepted as decimal separators. The normalized value
	 * always uses "." and always contains exactly the configured number of
	 * fractional digits.
	 *
	 * @param string $field_name Field name.
	 * @param string $value Raw decimal value.
	 * @param int $precision Maximum total number of digits.
	 * @param int $scale Number of fractional digits.
	 *
	 * @return string Canonical decimal representation.
	 *
	 * @throws \UnexpectedValueException If the value has an invalid format or
	 *                                   exceeds the configured precision or scale.
	 */
	protected static function normalizeDecimalValue(
		string $field_name,
		string $value,
		int $precision,
		int $scale
	): string {
		$matches = [];

		if (preg_match('/^([+-]?)(\d+)(?:[.,](\d+))?$/D', $value, $matches) !== 1) {
			throw new \UnexpectedValueException(
				"Value '{$value}' for DECIMAL field '{$field_name}' has an invalid decimal format."
			);
		}

		$sign = $matches[1];
		$integer_part = $matches[2];
		$fractional_part = $matches[3] ?? '';

		if (strlen($fractional_part) > $scale) {
			throw new \UnexpectedValueException(
				"Value '{$value}' for DECIMAL field '{$field_name}' exceeds scale {$scale}."
			);
		}

		$integer_part = ltrim($integer_part, '0');

		if ($integer_part === '') {
			$integer_part = '0';
		}

		$maximum_integer_digits = $precision - $scale;

		/*
		 * The leading zero of values between -1 and 1 does not consume integer
		 * precision. This is required, for example, for DECIMAL(2,2).
		 */
		$integer_digits = $integer_part === '0' ? 0 : strlen($integer_part);

		if ($integer_digits > $maximum_integer_digits) {
			throw new \UnexpectedValueException(
				"Value '{$value}' for DECIMAL field '{$field_name}' exceeds precision {$precision} with scale {$scale}."
			);
		}

		$fractional_part = str_pad($fractional_part, $scale, '0');

		$is_zero = $integer_part === '0' && ($scale === 0 || trim($fractional_part, '0') === '');

		$normalized_sign = $sign === '-' && !$is_zero ? '-' : '';

		if ($scale === 0) {
			return $normalized_sign . $integer_part;
		}

		return $normalized_sign . $integer_part . '.' . $fractional_part;
	}

	/**
	 * Normalize a value before assigning it to a model property.
	 *
	 * Database drivers may return numeric and boolean values using different
	 * scalar representations. This method converts supported representations to
	 * the PHP type defined by the ORM schema.
	 *
	 * @param string $field_name Field name.
	 * @param string $field_type ORM field type.
	 * @param mixed $value Raw field value.
	 * @param int|null $precision DECIMAL precision when applicable.
	 * @param int|null $scale DECIMAL scale when applicable.
	 *
	 * @return string|int|float|bool|null Normalized field value.
	 *
	 * @throws \UnexpectedValueException If the value cannot be converted to the
	 *                                   expected ORM field type.
	 */
	protected static function normalizeModelValue(
		string $field_name,
		string $field_type,
		mixed $value,
		?int $precision = null,
		?int $scale = null
	): string|int|float|bool|null {
		if ($value === null) {
			return null;
		}

		switch ($field_type) {
			case OField::NUMBER:
			case OField::BIGINT:
				if (is_int($value)) {
					return $value;
				}

				if (is_string($value) && preg_match('/^[+-]?\d+$/D', $value) === 1) {
					$normalized = filter_var($value, FILTER_VALIDATE_INT);

					if ($normalized !== false) {
						return $normalized;
					}
				}

				break;

			case OField::TINYINT:
			case OField::SMALLINT:
			case OField::MEDIUMINT:
			case OField::INT:
				return OIntegerType::normalizeSignedValue($field_name, $field_type, $value);

			case OField::FLOAT:
			case OField::DOUBLE:
				return OFloatType::normalizeValue($field_name, $field_type, $value);

			case OField::DECIMAL:
				if (!is_string($value)) {
					break;
				}

				if ($precision === null || $scale === null) {
					throw new \UnexpectedValueException(
						"DECIMAL field '{$field_name}' does not define precision and scale."
					);
				}

				return self::normalizeDecimalValue($field_name, $value, $precision, $scale);

			case OField::BOOL:
				if (is_bool($value)) {
					return $value;
				}

				if (is_int($value) || is_string($value)) {
					$normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

					if ($normalized !== null) {
						return $normalized;
					}
				}

				break;

			case OField::TINYTEXT:
			case OField::MEDIUMTEXT:
			case OField::LONGTEXT:
				return OTextType::normalizeByteLimitedValue($field_name, $field_type, $value);

			case OField::JSON:
				return OJsonType::normalizeValue($field_name, $value);

			case OField::CHAR:
			case OField::VARCHAR:
			case OField::TEXT:
			case OField::DATE:
			case OField::DATETIME:
				if (is_string($value)) {
					return $value;
				}

				break;

			default:
				throw new \UnexpectedValueException(
					"Unknown ORM field type '{$field_type}' for field '{$field_name}'."
				);
		}

		throw new \UnexpectedValueException(
			"Value for field '{$field_name}' cannot be converted to ORM type '{$field_type}'."
		);
	}

	/**
	 * Normalize a non-null DATETIME value at the effective field precision.
	 *
	 * @param string $field_name Field name.
	 * @param mixed $value Raw DATETIME value.
	 * @param int $precision Effective fractional-second precision.
	 *
	 * @return string Canonical DATETIME representation.
	 *
	 * @throws \UnexpectedValueException If the value is invalid or cannot be
	 *                                   represented without information loss.
	 */
	private static function normalizeDateTimeValue(
		string $field_name,
		mixed $value,
		int $precision
	): string {
		$normalized = is_string($value)
			? OTimestampPrecision::normalizeDateTimeValue($value, $precision)
			: null;

		if ($normalized === null) {
			throw new \UnexpectedValueException(
				"DATETIME field '{$field_name}' must be a valid " .
					"date and time representable at precision {$precision}."
			);
		}

		return $normalized;
	}

	/**
	 * Normalize a non-null unsigned numeric value.
	 *
	 * @param string $field_name Field name.
	 * @param string $field_type ORM field type.
	 * @param mixed $value Raw field value.
	 * @param int|null $precision DECIMAL precision when applicable.
	 * @param int|null $scale DECIMAL scale when applicable.
	 *
	 * @return string|int|float Normalized unsigned value.
	 *
	 * @throws \InvalidArgumentException If the type is unsupported.
	 * @throws \UnexpectedValueException If the value is invalid.
	 */
	private static function normalizeUnsignedModelValue(
		string $field_name,
		string $field_type,
		mixed $value,
		?int $precision = null,
		?int $scale = null
	): string|int|float {
		if (OIntegerType::supportsUnsigned($field_type)) {
			return OIntegerType::normalizeUnsignedValue($field_name, $field_type, $value);
		}

		if (OFloatType::isFloatingPoint($field_type)) {
			return OFloatType::normalizeValue($field_name, $field_type, $value, true);
		}

		if ($field_type === OField::DECIMAL) {
			$normalized = self::normalizeModelValue($field_name, $field_type, $value, $precision, $scale);

			if (!is_string($normalized)) {
				throw new \UnexpectedValueException("Field '{$field_name}' must be a decimal string.");
			}

			if (str_starts_with($normalized, '-')) {
				throw new \UnexpectedValueException(
					"Value for field '{$field_name}' " . 'must be non-negative for unsigned DECIMAL.'
				);
			}

			return $normalized;
		}

		throw new \InvalidArgumentException("Unsupported unsigned ORM type '{$field_type}'.");
	}

	/**
	 * Normalize a value using its schema and the active timestamp precision.
	 *
	 * @param array{
	 *     fields: array<string, array{
	 *         type: string,
	 *         unsigned: bool,
	 *         max: int|null,
	 *         precision: int|null,
	 *         scale: int|null,
	 *         timestamp_precision: int|null
	 *     }>,
	 *     created_at: string|null,
	 *     updated_at: string|null,
	 *     deleted_at: string|null
	 * } $schema Cached model schema.
	 * @param string $field_name Field name.
	 * @param mixed $value Raw value.
	 * @param int $default_precision Configured automatic timestamp precision.
	 *
	 * @return string|int|float|bool|null Normalized field value.
	 *
	 * @throws \UnexpectedValueException If the value cannot be normalized.
	 */
	private static function normalizeSchemaFieldValue(
		array $schema,
		string $field_name,
		mixed $value,
		int $default_precision
	): string|int|float|bool|null {
		$field = $schema['fields'][$field_name];

		if ($value !== null && OTextType::isCharacterType($field['type'])) {
			return OTextType::normalizeCharacterValue($field_name, $field['type'], $value, $field['max']);
		}

		if ($field['unsigned'] && $value !== null) {
			return self::normalizeUnsignedModelValue(
				$field_name,
				$field['type'],
				$value,
				$field['precision'],
				$field['scale']
			);
		}

		if ($field['type'] === OField::DATETIME && $value !== null) {
			return self::normalizeDateTimeValue(
				$field_name,
				$value,
				self::resolveTimestampPrecision($schema, $field_name, $default_precision)
			);
		}

		return self::normalizeModelValue(
			$field_name,
			$field['type'],
			$value,
			$field['precision'],
			$field['scale']
		);
	}

	/**
	 * Validate that an ORM field definition matches its PHP property type.
	 *
	 * Model properties must use nullable built-in scalar types because model
	 * instances may temporarily contain null before being persisted.
	 *
	 * @param ReflectionProperty $property Model property.
	 * @param OField|OPK $field Field definition.
	 *
	 * @return void
	 *
	 * @throws Exception If the property type or ORM field type is invalid.
	 */
	protected function validateFieldType(ReflectionProperty $property, OField|OPK $field): void {
		$field_name = $property->getName();
		$property_type = $property->getType();

		if ($field instanceof OField && $field->database_managed) {
			if ($property->isReadOnly()) {
				throw new Exception(
					"Database-managed field '{$field_name}' cannot use a PHP readonly property."
				);
			}

			if ($property->hasDefaultValue() && $property->getDefaultValue() !== null) {
				throw new Exception(
					"Database-managed field '{$field_name}' cannot define a PHP property default."
				);
			}
		}

		if (!($property_type instanceof ReflectionNamedType) || !$property_type->isBuiltin()) {
			throw new Exception("The property '{$field_name}' must have a supported built-in type.");
		}

		if (!$property_type->allowsNull()) {
			throw new Exception("The property '{$field_name}' must be nullable.");
		}

		$property_type_name = $property_type->getName();

		if ($field instanceof OField && $field->type === null) {
			$field->type = match ($property_type_name) {
				'string' => OField::VARCHAR,
				'int' => OField::INT,
				'float' => OField::FLOAT,
				'bool' => OField::BOOL,
				default => throw new Exception(
					"Unsupported type for property '{$field_name}': {$property_type_name}."
				)
			};
		}

		$type = $field->type;

		if ($field->collation !== null && !OSqlCollation::supportsFieldType($type)) {
			throw new \InvalidArgumentException(
				"ORM field '{$field_name}' of type '{$type}' does not support a collation."
			);
		}

		if ($field->unsigned && !OField::supportsUnsigned($type)) {
			throw new Exception(
				"ORM field '{$field_name}' of type '{$type}' " . 'does not support UNSIGNED.'
			);
		}

		if ($field->unsigned && $type === OField::INT && PHP_INT_SIZE < 8) {
			throw new Exception(
				"INT UNSIGNED field '{$field_name}' requires " . 'a 64-bit PHP integer environment.'
			);
		}

		if ($field->default === OField::CURRENT_TIMESTAMP && $type !== OField::DATETIME) {
			throw new Exception(
				"CURRENT_TIMESTAMP default can only be used with DATETIME field '{$field_name}'."
			);
		}

		if ($type === OField::BIGINT && !$field->unsigned && PHP_INT_SIZE < 8) {
			throw new Exception(
				"BIGINT field '{$field_name}' requires a 64-bit PHP integer environment."
			);
		}

		if ($field instanceof OPK) {
			if ($field->incr && !OIntegerType::isInteger($type)) {
				throw new Exception(
					"Auto-increment primary key '{$field_name}' " . 'must use an integer ORM field type.'
				);
			}

			if ($field->incr && $field->default !== null) {
				throw new Exception(
					"Auto-increment primary key '{$field_name}' cannot define a default value."
				);
			}

			if ($type === OField::DECIMAL) {
				throw new Exception("Primary key field '{$field_name}' cannot use OField::DECIMAL.");
			}

			if (OTextType::isByteLimitedType($type) || $type === OField::JSON) {
				throw new Exception("Primary key field '{$field_name}' cannot use OField::{$type}.");
			}
		}

		if ((OTextType::isByteLimitedType($type) || $type === OField::JSON) && $field->ref !== '') {
			throw new Exception("Foreign key field '{$field_name}' cannot use OField::{$type}.");
		}

		if ((OTextType::isCharacterType($type) || $type === OField::TEXT) && $field->max <= 0) {
			throw new Exception(
				"Text field '{$field_name}' must define a maximum length greater than zero."
			);
		}

		if ($type === OField::CHAR && $field->max > OTextType::CHAR_MAX_LENGTH) {
			throw new Exception(
				"CHAR field '{$field_name}' cannot define a maximum length greater than " .
					OTextType::CHAR_MAX_LENGTH .
					'.'
			);
		}

		if ($field instanceof OField) {
			if ($type !== OField::DECIMAL && ($field->precision !== null || $field->scale !== null)) {
				throw new Exception(
					"Precision and scale can only be defined for OField::DECIMAL field '{$field_name}'."
				);
			}

			if ($type === OField::DECIMAL) {
				$precision = $field->precision ?? OField::DECIMAL_DEFAULT_PRECISION;

				$scale = $field->scale ?? OField::DECIMAL_DEFAULT_SCALE;

				if ($precision < 1 || $precision > OField::DECIMAL_MAX_PRECISION) {
					throw new Exception(
						"DECIMAL field '{$field_name}' precision must be between 1 and " .
							OField::DECIMAL_MAX_PRECISION .
							'.'
					);
				}

				if ($scale < 0 || $scale > OField::DECIMAL_MAX_SCALE) {
					throw new Exception(
						"DECIMAL field '{$field_name}' scale must be between 0 and " .
							OField::DECIMAL_MAX_SCALE .
							'.'
					);
				}

				if ($scale > $precision) {
					throw new Exception(
						"DECIMAL field '{$field_name}' scale cannot be greater than its precision."
					);
				}
			}
		}

		switch ($type) {
			case OField::NUMBER:
			case OField::BIGINT:
			case OField::TINYINT:
			case OField::SMALLINT:
			case OField::MEDIUMINT:
			case OField::INT:
				$expected_property_type = $type === OField::BIGINT && $field->unsigned ? 'string' : 'int';

				if ($property_type_name !== $expected_property_type) {
					throw new Exception(
						"The type of the property '{$field_name}' " .
							'does not match the expected PHP type ' .
							"'{$expected_property_type}' for '{$type}'."
					);
				}
				break;

			case OField::FLOAT:
			case OField::DOUBLE:
				if ($property_type_name !== 'float') {
					throw new Exception(
						"The type of the property '{$field_name}' " .
							"does not match the expected type '{$type}'."
					);
				}
				break;

			case OField::DECIMAL:
				if ($property_type_name !== 'string') {
					throw new Exception(
						"The type of the property '{$field_name}' does not match the expected type 'string' for DECIMAL."
					);
				}
				break;

			case OField::CHAR:
			case OField::VARCHAR:
			case OField::TEXT:
			case OField::TINYTEXT:
			case OField::MEDIUMTEXT:
			case OField::LONGTEXT:
			case OField::JSON:
				if ($property_type_name !== 'string') {
					throw new Exception(
						"The type of the property '{$field_name}' does not match the expected type '{$type}'."
					);
				}
				break;

			case OField::BOOL:
				if ($property_type_name !== 'bool') {
					throw new Exception(
						"The type of the property '{$field_name}' does not match the expected type 'bool'."
					);
				}
				break;

			case OField::DATE:
			case OField::DATETIME:
				if ($property_type_name !== 'string') {
					throw new Exception(
						"The type of the property '{$field_name}' does not match the expected type 'string' for dates."
					);
				}
				break;

			default:
				throw new Exception("Unknown ORM field type '{$type}' for property '{$field_name}'.");
		}
	}

	/**
	 * Validate an automatic timestamp property.
	 *
	 * Timestamp fields must be nullable strings because their values are managed
	 * automatically by the ORM.
	 *
	 * @param ReflectionProperty $property Timestamp property.
	 *
	 * @return void
	 *
	 * @throws Exception If the property is not declared as a nullable string.
	 */
	protected function validateTimestampFieldType(ReflectionProperty $property): void {
		$field_name = $property->getName();
		$property_type = $property->getType();

		if (
			!($property_type instanceof ReflectionNamedType) ||
			!$property_type->isBuiltin() ||
			$property_type->getName() !== 'string' ||
			!$property_type->allowsNull()
		) {
			throw new Exception("The timestamp property '{$field_name}' must be declared as ?string.");
		}
	}

	/**
	 * Obtain the current instant for ORM-managed timestamp values.
	 *
	 * The PHP default timezone is used, as in the previous date() calls.
	 *
	 * @return DateTimeImmutable Current instant including microseconds.
	 */
	protected function getOrmTimestampNow(): DateTimeImmutable {
		return new DateTimeImmutable();
	}

	/**
	 * Apply configured default values to a new model instance.
	 *
	 * Defaults are applied only when the current field value is null. Automatic
	 * increment primary keys are excluded because their value is generated by the
	 * database.
	 *
	 * @return void
	 *
	 * @throws \UnexpectedValueException If a default value cannot be converted to
	 *                                   the field ORM type.
	 */
	protected function applyDefaults(): void {
		$schema = self::$schema_cache[static::class];
		$default_precision = self::getConfiguredTimestampPrecision();
		$instant = null;

		foreach ($schema['fields'] as $field_name => $field) {
			if ($field['database_managed']) {
				continue;
			}

			if (!empty($field['primary']) && !empty($field['auto_increment'])) {
				continue;
			}

			if ($this->$field_name !== null || $field['default'] === null) {
				continue;
			}

			if (self::isCurrentTimestampDefault($field['type'], $field['default'])) {
				$instant ??= $this->getOrmTimestampNow();

				$this->$field_name = OTimestampPrecision::format(
					$instant,
					self::resolveTimestampPrecision($schema, $field_name, $default_precision)
				);

				continue;
			}

			$this->$field_name = self::normalizeSchemaFieldValue(
				$schema,
				$field_name,
				$field['default'],
				$default_precision
			);
		}
	}

	/**
	 * Initialize model class schema and properties
	 *
	 * @return void
	 */
	protected function initializeModel(): void {
		if ($this->initialized) {
			return;
		}

		$class_name = static::class;

		// If schema is already on cache, don't process it again
		if (!isset(self::$schema_cache[$class_name])) {
			$reflection = new ReflectionClass($this);
			$properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);
			$table = self::readTableAttribute($reflection);

			$schema = [
				'table_name' => self::resolveTableName($reflection, $table),
				'table_comment' => $table->comment,
				'table_collation' => $table->collation,
				'table_indexes' => $table->indexes,
				'table_foreign_keys' => $table->foreign_keys,
				'fields' => [],
				'primary_key' => [],
				'database_managed_fields' => [],
				'created_at' => null,
				'updated_at' => null,
				'deleted_at' => null
			];

			foreach ($properties as $property) {
				$field_name = $property->getName();
				$field_schema = [
					'name' => $field_name,
					'type' => null,
					'unsigned' => false,
					'nullable' => true,
					'default' => null,
					'max' => null,
					'comment' => '',
					'collation' => null,
					'precision' => null,
					'scale' => null,
					'timestamp_precision' => null,
					'visible' => true,
					'ref' => null,
					'database_managed' => false,
					'generated' => null
				];

				// Get property attributes
				$attributes = $property->getAttributes();
				foreach ($attributes as $attribute) {
					$attr_instance = $attribute->newInstance();

					if ($attr_instance instanceof OPK) {
						$field_schema['type'] = $attr_instance->type;
						$field_schema['unsigned'] = $attr_instance->unsigned;
						$field_schema['nullable'] = $attr_instance->nullable;
						$field_schema['default'] = $attr_instance->default;
						$field_schema['max'] = $attr_instance->max;
						$field_schema['primary'] = true;
						$field_schema['auto_increment'] = $attr_instance->incr;
						$field_schema['ref'] = $attr_instance->ref;
						$field_schema['comment'] = $attr_instance->comment;
						$field_schema['collation'] = $attr_instance->collation;

						$schema['primary_key'][] = $field_name;
					} elseif ($attr_instance instanceof OField) {
						$field_schema['type'] = $attr_instance->type;
						$field_schema['unsigned'] = $attr_instance->unsigned;
						$field_schema['nullable'] = $attr_instance->nullable;
						$field_schema['default'] = $attr_instance->default;
						$field_schema['max'] = $attr_instance->max;
						$field_schema['visible'] = $attr_instance->visible;
						$field_schema['ref'] = $attr_instance->ref;
						$field_schema['comment'] = $attr_instance->comment;
						$field_schema['collation'] = $attr_instance->collation;
						$field_schema['timestamp_precision'] = $attr_instance->timestamp_precision;
						$field_schema['database_managed'] = $attr_instance->database_managed;
						$field_schema['generated'] = $attr_instance->generated;
						if ($attr_instance->type === OField::DECIMAL) {
							$field_schema['precision'] =
								$attr_instance->precision ?? OField::DECIMAL_DEFAULT_PRECISION;
							$field_schema['scale'] = $attr_instance->scale ?? OField::DECIMAL_DEFAULT_SCALE;
						}
					} elseif ($attr_instance instanceof OCreatedAt) {
						$field_schema['type'] = OField::DATETIME;
						$field_schema['comment'] = $attr_instance->comment;
						$field_schema['timestamp_precision'] = $attr_instance->timestamp_precision;
						$schema['created_at'] = $field_name;
					} elseif ($attr_instance instanceof OUpdatedAt) {
						$field_schema['type'] = OField::DATETIME;
						$field_schema['comment'] = $attr_instance->comment;
						$field_schema['timestamp_precision'] = $attr_instance->timestamp_precision;
						$schema['updated_at'] = $field_name;
					} elseif ($attr_instance instanceof ODeletedAt) {
						$field_schema['type'] = OField::DATETIME;
						$field_schema['comment'] = $attr_instance->comment;
						$field_schema['timestamp_precision'] = $attr_instance->timestamp_precision;
						$schema['deleted_at'] = $field_name;
					}
				}

				// Get the type of the field if it is not defined in the attribute
				if ($field_schema['type'] === null) {
					$property_type = $property->getType();
					if ($property_type instanceof ReflectionNamedType) {
						$type_name = $property_type->getName();
						switch ($type_name) {
							case 'string':
								$field_schema['type'] = OField::VARCHAR;
								break;
							case 'int':
								$field_schema['type'] = OField::INT;
								break;
							case 'float':
								$field_schema['type'] = OField::FLOAT;
								break;
							case 'bool':
								$field_schema['type'] = OField::BOOL;
								break;
							default:
								throw new Exception("Unsupported type for field '{$field_name}': {$type_name}.");
						}
					} else {
						throw new Exception(
							"The type of field '{$field_name}' could not be determined and was not specified."
						);
					}
				}

				// Byte-limited text types and JSON use their intrinsic SQL length limit.
				if (OTextType::isByteLimitedType($field_schema['type'])) {
					$field_schema['max'] = OTextType::getMaximumByteLength($field_schema['type']);
				} elseif ($field_schema['type'] === OField::JSON) {
					$field_schema['max'] = OTextType::getMaximumByteLength(OField::LONGTEXT);
				}

				// Get property default value if one is explicitly defined
				$default_value = $property->hasDefaultValue() ? $property->getDefaultValue() : null;

				if ($field_schema['default'] === null && $default_value !== null) {
					$field_schema['default'] = $default_value;
				}

				if (
					$field_schema['default'] !== null &&
					!self::isCurrentTimestampDefault($field_schema['type'], $field_schema['default'])
				) {
					if (OTextType::isCharacterType($field_schema['type'])) {
						$field_schema['default'] = OTextType::normalizeCharacterValue(
							$field_name,
							$field_schema['type'],
							$field_schema['default'],
							$field_schema['max']
						);
					} else {
						$field_schema['default'] = $field_schema['unsigned']
							? self::normalizeUnsignedModelValue(
								$field_name,
								$field_schema['type'],
								$field_schema['default'],
								$field_schema['precision'],
								$field_schema['scale']
							)
							: self::normalizeModelValue(
								$field_name,
								$field_schema['type'],
								$field_schema['default'],
								$field_schema['precision'],
								$field_schema['scale']
							);
					}
				}

				$schema['fields'][$field_name] = $field_schema;

				if ($field_schema['database_managed']) {
					$schema['database_managed_fields'][] = $field_name;
				}
			}

			// If there is more than one field of type OPK, set autoIncrement to false
			if (count($schema['primary_key']) > 1) {
				foreach ($schema['primary_key'] as $pk_field) {
					$schema['fields'][$pk_field]['auto_increment'] = false;
				}
			}

			OSqlIndex::assertModelColumns($schema['table_indexes'], $schema['fields']);

			OSqlForeignKey::assertModelCompatibility(
				$schema['table_foreign_keys'],
				$schema['fields'],
				$schema['primary_key'],
				$schema['table_indexes']
			);

			self::$schema_cache[$class_name] = $schema;
			unset(self::$select_projection_cache[$class_name]);
		}

		$this->initialized = true;
	}

	/**
	 * Synchronize the persisted value snapshot with the current model values.
	 *
	 * @return void
	 */
	protected function syncOriginalValues(): void {
		$schema = self::$schema_cache[static::class];

		foreach ($schema['fields'] as $field_name => $field) {
			$this->original_values[$field_name] = $this->$field_name;
		}
	}

	/**
	 * Reject explicit database-managed field values when creating a record.
	 *
	 * The presence of an input key is rejected even when its value is null.
	 *
	 * @param array<array-key, mixed> $data Record creation values.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If a database-managed field is provided.
	 */
	private function assertNoDatabaseManagedCreationInput(array $data): void {
		$schema = self::$schema_cache[static::class];

		foreach ($schema['database_managed_fields'] as $field_name) {
			if (array_key_exists($field_name, $data)) {
				throw new \InvalidArgumentException(
					"Database-managed field '{$field_name}' cannot be provided when creating a record."
				);
			}
		}
	}

	/**
	 * Assign field values to the model.
	 *
	 * Input values are normalized according to the ORM schema before being
	 * assigned to their typed PHP properties.
	 *
	 * @param array<array-key, mixed> $data Field values.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If an input key does not match a model
	 *                                   field.
	 * @throws \UnexpectedValueException If a field value cannot be converted to
	 *                                   its ORM type.
	 */
	protected function assignValues(array $data): void {
		$schema = self::$schema_cache[static::class];
		$default_precision = self::getConfiguredTimestampPrecision();

		foreach ($data as $field_name => $value) {
			if (!is_string($field_name) || !array_key_exists($field_name, $schema['fields'])) {
				throw new \InvalidArgumentException("Unknown model field '{$field_name}'.");
			}
		}

		if ($schema['database_managed_fields'] !== []) {
			foreach ($schema['primary_key'] as $primary_key) {
				if (!isset($data[$primary_key])) {
					$this->assertNoDatabaseManagedCreationInput($data);
					break;
				}
			}
		}

		foreach ($schema['fields'] as $field_name => $field) {
			$value = array_key_exists($field_name, $data)
				? self::normalizeSchemaFieldValue(
					$schema,
					$field_name,
					$data[$field_name],
					$default_precision
				)
				: null;

			$this->$field_name = $value;
			$this->original_values[$field_name] = $value;
		}

		$is_existing_record = true;
		foreach ($schema['primary_key'] as $primary_key) {
			if ($this->$primary_key === null) {
				$is_existing_record = false;
				break;
			}
		}

		$this->is_new_record = !$is_existing_record;
	}

	/**
	 * Read the optional table attribute declared on the model class.
	 *
	 * Table attributes are not inherited from parent model classes.
	 *
	 * @param ReflectionClass<object> $reflection Model class reflection.
	 *
	 * @return OTable Table metadata.
	 *
	 * @throws \LogicException If multiple table attributes are declared.
	 */
	private static function readTableAttribute(ReflectionClass $reflection): OTable {
		$attributes = $reflection->getAttributes(OTable::class);

		if (count($attributes) > 1) {
			throw new \LogicException(
				"Model '{$reflection->getName()}' cannot define more than one OTable attribute."
			);
		}

		return $attributes === [] ? new OTable() : $attributes[0]->newInstance();
	}

	/**
	 * Infer the historical physical table name from a model class name.
	 *
	 * @param string $short_class_name Unqualified model class name.
	 *
	 * @return string Inferred table name.
	 */
	private static function inferTableName(string $short_class_name): string {
		return strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', lcfirst($short_class_name)));
	}

	/**
	 * Resolve the effective physical table name for the model schema.
	 *
	 * Explicit table attributes and legacy method overrides may coexist
	 * provided that they describe the same physical table.
	 *
	 * @param ReflectionClass<object> $reflection Model class reflection.
	 * @param OTable $table Declared table metadata.
	 *
	 * @return string Validated physical table name.
	 *
	 * @throws \LogicException If the declared table names conflict.
	 */
	private static function resolveTableName(ReflectionClass $reflection, OTable $table): string {
		$has_override =
			$reflection->getMethod('getTableName')->getDeclaringClass()->getName() !== self::class;

		if ($has_override) {
			$table_name = static::getTableName();

			if ($table->name !== null && $table->name !== $table_name) {
				throw new \LogicException(
					"Model '{$reflection->getName()}' defines conflicting table names " .
						'in OTable and getTableName().'
				);
			}
		} else {
			$table_name = $table->name ?? self::inferTableName($reflection->getShortName());
		}

		return self::validateSqlIdentifier($table_name, 'table');
	}

	/**
	 * Get the physical table name using the default naming implementation.
	 *
	 * Preserve the historical inference when a legacy override delegates
	 * to parent::getTableName().
	 *
	 * @return string Physical table name.
	 */
	protected static function getTableName(): string {
		$reflection = new ReflectionClass(static::class);

		if ($reflection->getMethod('getTableName')->getDeclaringClass()->getName() !== self::class) {
			return self::inferTableName($reflection->getShortName());
		}

		if (isset(self::$schema_cache[static::class])) {
			return self::$schema_cache[static::class]['table_name'];
		}

		$table = self::readTableAttribute($reflection);

		return self::validateSqlIdentifier(
			$table->name ?? self::inferTableName($reflection->getShortName()),
			'table'
		);
	}

	/**
	 * Get the model primary key fields.
	 *
	 * @return list<string> Primary key field names.
	 */
	protected static function getPrimaryKey(): array {
		$schema = self::$schema_cache[static::class];
		return $schema['primary_key'];
	}

	/**
	 * Validate and normalize the current model values before persistence.
	 *
	 * @return void
	 *
	 * @throws Exception If a required field is missing or a field value does not
	 *                   satisfy its ORM schema definition.
	 * @throws \UnexpectedValueException If a numeric value cannot be represented
	 *                                   according to its ORM field contract.
	 */
	protected function validate(): void {
		$schema = self::$schema_cache[static::class];
		$fields = $schema['fields'];
		$default_precision = self::getConfiguredTimestampPrecision();

		foreach ($fields as $field_name => $field) {
			if ($field['database_managed']) {
				continue;
			}

			$value = $this->$field_name;

			// Allow null value if field is nullable
			if ($value === null) {
				/*
				 * An auto-increment primary key is legitimately null while creating a new
				 * record because its value will be assigned by the database.
				 */
				if (!empty($field['primary']) && $this->is_new_record && !empty($field['auto_increment'])) {
					continue;
				}

				if (!empty($field['primary'])) {
					throw new Exception("Primary key field '{$field_name}' cannot be null.");
				}

				if (!$field['nullable']) {
					throw new Exception("Field '{$field_name}' cannot be null.");
				}

				continue;
			}

			// Validate unsigned numeric fields.
			if ($field['unsigned']) {
				$this->$field_name = self::normalizeUnsignedModelValue(
					$field_name,
					$field['type'],
					$value,
					$field['precision'],
					$field['scale']
				);

				continue;
			}

			// Validate the data type.
			switch ($field['type']) {
				case OField::BIGINT:
				case OField::NUMBER:
					if (!is_int($value)) {
						throw new Exception("The '{$field_name}' field must be an integer.");
					}
					break;

				case OField::TINYINT:
				case OField::SMALLINT:
				case OField::MEDIUMINT:
				case OField::INT:
					OIntegerType::normalizeSignedValue($field_name, $field['type'], $value);
					break;

				case OField::FLOAT:
				case OField::DOUBLE:
					$this->$field_name = OFloatType::normalizeValue($field_name, $field['type'], $value);
					break;

				case OField::DECIMAL:
					if (!is_string($value)) {
						throw new Exception("The '{$field_name}' field must be a decimal string.");
					}

					$this->$field_name = self::normalizeDecimalValue(
						$field_name,
						$value,
						$field['precision'],
						$field['scale']
					);
					break;

				case OField::CHAR:
				case OField::VARCHAR:
					$this->$field_name = OTextType::normalizeCharacterValue(
						$field_name,
						$field['type'],
						$value,
						$field['max']
					);
					break;

				case OField::TEXT:
					if (!is_string($value)) {
						throw new Exception("The '{$field_name}' field must be a text string.");
					}
					if (isset($field['max']) && strlen($value) > $field['max']) {
						throw new Exception(
							"The '{$field_name}' field cannot be longer than {$field['max']} characters."
						);
					}
					break;

				case OField::TINYTEXT:
				case OField::MEDIUMTEXT:
				case OField::LONGTEXT:
					$this->$field_name = OTextType::normalizeByteLimitedValue(
						$field_name,
						$field['type'],
						$value
					);
					break;

				case OField::JSON:
					$this->$field_name = OJsonType::normalizeValue($field_name, $value);
					break;

				case OField::BOOL:
					if (!is_bool($value)) {
						throw new Exception("The '{$field_name}' field must be a boolean value.");
					}
					break;

				case OField::DATE:
					if (
						!is_string($value) ||
						OTimestampPrecision::parseTemporalValue($value, 'Y-m-d') === null
					) {
						throw new Exception(
							"The '{$field_name}' field must be in a valid date format (Y-m-d)."
						);
					}
					break;

				case OField::DATETIME:
					$timestamp_precision = self::resolveTimestampPrecision(
						$schema,
						$field_name,
						$default_precision
					);

					$normalized = is_string($value)
						? OTimestampPrecision::normalizeDateTimeValue($value, $timestamp_precision)
						: null;

					if ($normalized === null) {
						$format =
							$timestamp_precision === 0
								? 'Y-m-d H:i:s'
								: "Y-m-d H:i:s with fractional precision {$timestamp_precision}";

						throw new Exception(
							"The '{$field_name}' field must be in a valid " . "date and time format ({$format})."
						);
					}

					$this->$field_name = $normalized;

					break;

				default:
					throw new Exception("Unknown field type for '{$field_name}'.");
			}
		}
	}

	/**
	 * Generate a cache key for an ORM query.
	 *
	 * @param string $table Table name.
	 * @param string $method Query method.
	 * @param array<string, mixed> $conditions Query conditions.
	 * @param array{
	 *     order_by?: string,
	 *     limit?: int|string,
	 *     offset?: int|string
	 * } $options Query options.
	 *
	 * @return string Generated cache key.
	 *
	 * @throws \JsonException If conditions or options cannot be encoded as JSON.
	 */
	protected static function generateCacheKey(
		string $table,
		string $method,
		array $conditions,
		array $options = []
	): string {
		$encoded_conditions = json_encode(
			$conditions,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);

		$encoded_options = json_encode(
			$options,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);

		return static::class .
			':' .
			$table .
			':' .
			$method .
			':' .
			$encoded_conditions .
			':' .
			$encoded_options;
	}

	/**
	 * Check whether the active result cache belongs to
	 * the supplied connection and current framework context.
	 *
	 * @param PDO $db Active database connection.
	 *
	 * @return bool Whether the cache context matches.
	 */
	private static function matchesResultsCacheContext(PDO $db): bool {
		$core = $GLOBALS['core'] ?? null;
		$config = $core->config ?? null;

		return is_object($core) &&
			is_object($config) &&
			self::$results_cache_connection?->get() === $db &&
			self::$results_cache_core?->get() === $core &&
			self::$results_cache_config?->get() === $config;
	}

	/**
	 * Synchronize the result cache with the active connection,
	 * framework context, configuration and transaction state.
	 *
	 * Result caching is not permitted during an active
	 * transaction.
	 *
	 * @param PDO $db Active database connection.
	 *
	 * @return bool Whether result caching is permitted.
	 */
	private static function prepareResultsCacheContext(PDO $db): bool {
		$core = $GLOBALS['core'] ?? null;
		$config = $core->config ?? null;

		if (
			!is_object($core) ||
			!is_object($config) ||
			($config instanceof OConfig && !$config->getOrmResultsCacheEnabled()) ||
			$db->inTransaction()
		) {
			self::clearResultsCache();

			return false;
		}

		if (!self::matchesResultsCacheContext($db)) {
			self::clearResultsCache();

			self::$results_cache_connection = WeakReference::create($db);

			self::$results_cache_core = WeakReference::create($core);

			self::$results_cache_config = WeakReference::create($config);
		}

		return true;
	}

	/**
	 * Determine whether a result cache entry fits within its
	 * estimated byte budget.
	 *
	 * The estimate includes key and string lengths together with
	 * conservative fixed costs for rows and scalar fields.
	 *
	 * It is not intended to measure exact PHP heap allocation.
	 *
	 * @param string $cache_key Result cache key.
	 * @param list<array<string, mixed>> $rows Database rows.
	 * @param int $max_bytes Maximum estimated entry size.
	 *
	 * @return bool Whether the result can be cached.
	 */
	private static function fitsResultsCacheEntryBudget(
		string $cache_key,
		array $rows,
		int $max_bytes
	): bool {
		$remaining = $max_bytes - 128 - strlen($cache_key);

		if ($remaining < 0) {
			return false;
		}

		foreach ($rows as $row) {
			$remaining -= 128;

			if ($remaining < 0) {
				return false;
			}

			foreach ($row as $field_name => $value) {
				if ($value !== null && !is_scalar($value)) {
					return false;
				}

				$remaining -= 64 + strlen((string) $field_name);

				if (is_string($value)) {
					$remaining -= strlen($value);
				}

				if ($remaining < 0) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Store result rows within the configured cache limits.
	 *
	 * Oversized entries are not cached. When the entry limit
	 * is reached, the oldest entries are discarded first.
	 *
	 * @param string $cache_key Result cache key.
	 * @param list<array<string, mixed>> $rows Database rows.
	 *
	 * @return void
	 */
	private static function storeResultRows(string $cache_key, array $rows): void {
		$config = $GLOBALS['core']->config ?? null;

		$max_entries =
			$config instanceof OConfig
				? $config->getOrmResultsCacheMaxEntries()
				: OConfig::DEFAULT_ORM_RESULTS_CACHE_MAX_ENTRIES;

		$max_entry_bytes =
			$config instanceof OConfig
				? $config->getOrmResultsCacheMaxEntryBytes()
				: OConfig::DEFAULT_ORM_RESULTS_CACHE_MAX_ENTRY_BYTES;

		if (!self::fitsResultsCacheEntryBudget($cache_key, $rows, $max_entry_bytes)) {
			return;
		}

		unset(self::$results_cache[$cache_key]);

		while (count(self::$results_cache) >= $max_entries) {
			$oldest_key = array_key_first(self::$results_cache);

			if ($oldest_key === null) {
				break;
			}

			unset(self::$results_cache[$oldest_key]);
		}

		self::$results_cache[$cache_key] = $rows;
	}

	/**
	 * Report a database failure using the connection
	 * context captured before the operation.
	 *
	 * @param array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } $connection Connection context.
	 * @param PDOException $failure Original database failure.
	 *
	 * @return void
	 */
	private static function reportConnectionFailure(array $connection, PDOException $failure): void {
		$connection['container']->reportConnectionFailure(
			$connection['driver'],
			$connection['index'],
			$connection['link'],
			$failure
		);
	}

	/**
	 * Execute a write statement and report recognized
	 * database connection failures.
	 *
	 * The operation is never retried automatically.
	 *
	 * @param array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } $connection Connection context.
	 * @param string $sql Prepared SQL query.
	 * @param array<string, mixed> $params Bound parameters.
	 *
	 * @return bool Whether the statement executed successfully.
	 */
	private static function executeWriteStatement(
		array $connection,
		string $sql,
		array $params
	): bool {
		try {
			$stmt = $connection['link']->prepare($sql);

			return self::executeStatement($stmt, $params);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}
	}

	/**
	 * Execute an ORM result-producing query, optionally using
	 * the active result cache.
	 *
	 * Only successfully executed and hydrated results are
	 * eligible for caching.
	 *
	 * @param string $table Physical table name.
	 * @param string $method ORM query method.
	 * @param array<string, mixed> $conditions Query conditions.
	 * @param array{
	 *     order_by?: string,
	 *     limit?: int|string,
	 *     offset?: int|string,
	 *     cache?: bool,
	 *     for_update?: bool
	 * } $options Query options.
	 * @param string $sql Prepared SQL query.
	 * @param array<string, mixed> $params Bound query parameters.
	 *
	 * @return list<static> Hydrated model instances.
	 *
	 * @throws \RuntimeException If the query cannot be executed.
	 * @throws \JsonException If a cache key cannot be encoded.
	 * @throws \LogicException If a locking read is requested
	 *                        without an active transaction.
	 */
	private static function queryResults(
		string $table,
		string $method,
		array $conditions,
		array $options,
		string $sql,
		array $params = []
	): array {
		$for_update = $options['for_update'] ?? false;

		$allow_cache = !$for_update && ($options['cache'] ?? true);

		unset($options['cache'], $options['for_update']);

		if (!$allow_cache) {
			self::clearResultsCache();
		}

		$connection = ODB::getInstanceContext();
		$db = $connection['link'];

		try {
			if ($for_update) {
				if (!$db->inTransaction()) {
					throw new \LogicException('ORM locking reads require an active database transaction.');
				}

				$sql .= ' FOR UPDATE';
			}

			$cache_enabled = $allow_cache && self::prepareResultsCacheContext($db);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		$cache_key = $cache_enabled
			? self::generateCacheKey($table, $method, $conditions, $options)
			: null;

		if ($cache_key !== null && array_key_exists($cache_key, self::$results_cache)) {
			return static::hydrateRows(self::$results_cache[$cache_key]);
		}

		try {
			$stmt = $db->prepare($sql);

			if ($stmt === false || !self::executeStatement($stmt, $params)) {
				throw new \RuntimeException('ORM SELECT could not be executed.');
			}

			/** @var list<array<string, mixed>> $rows */
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		$models = static::hydrateRows($rows);

		if ($cache_key !== null && self::matchesResultsCacheContext($db)) {
			try {
				$transaction_active = $db->inTransaction();
			} catch (PDOException $failure) {
				self::reportConnectionFailure($connection, $failure);

				throw $failure;
			}

			if ($transaction_active) {
				self::clearResultsCache();
			} else {
				self::storeResultRows($cache_key, $rows);
			}
		}

		return $models;
	}

	/**
	 * Hydrate database rows into model instances.
	 *
	 * @param list<array<string, mixed>> $rows Database rows.
	 *
	 * @return list<static> Hydrated model instances.
	 */
	protected static function hydrateRows(array $rows): array {
		$instances = [];

		foreach ($rows as $row) {
			$instances[] = static::from($row);
		}

		return $instances;
	}

	/**
	 * Clear all cached ORM result rows and release the
	 * associated cache context.
	 *
	 * Model schema metadata and validation caches are preserved.
	 *
	 * @return void
	 */
	protected static function clearResultsCache(): void {
		self::$results_cache = [];
		self::$results_cache_connection = null;
		self::$results_cache_core = null;
		self::$results_cache_config = null;
	}

	/**
	 * Invalidate all ORM result rows cached by the current PHP process.
	 *
	 * This method can be called after external database operations
	 * or at explicit application lifecycle boundaries.
	 *
	 * It does not invalidate caches belonging to other processes.
	 *
	 * @return void
	 */
	public static function invalidateResultsCache(): void {
		self::clearResultsCache();
	}

	/**
	 * Invalidate cached ORM result rows associated with
	 * the supplied database connection.
	 *
	 * Cached results belonging to another connection and
	 * model schema metadata remain unchanged.
	 *
	 * @internal
	 *
	 * @param PDO $db Database connection.
	 *
	 * @return void
	 */
	public static function invalidateResultsCacheForConnection(PDO $db): void {
		if (self::$results_cache_connection?->get() === $db) {
			self::clearResultsCache();
		}
	}

	/**
	 * Validate a SQL identifier before interpolating it in a query.
	 *
	 * @param string $identifier Identifier to validate
	 *
	 * @param string $context Context used in the exception message
	 *
	 * @return string Validated identifier
	 */
	protected static function validateSqlIdentifier(
		string $identifier,
		string $context = 'identifier'
	): string {
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
			throw new Exception("Invalid SQL {$context} '{$identifier}'.");
		}

		return $identifier;
	}

	/**
	 * Parse a non-negative integer used on LIMIT or OFFSET clauses.
	 *
	 * @param mixed $value Value to parse
	 *
	 * @param string $context Context used in the exception message
	 *
	 * @return int Parsed value
	 */
	protected static function parseNonNegativeInteger(mixed $value, string $context): int {
		if (is_int($value)) {
			$parsed_value = $value;
		} elseif (is_string($value) && preg_match('/^\d+$/', $value)) {
			$parsed_value = (int) $value;
		} else {
			throw new Exception("Invalid {$context} value.");
		}

		if ($parsed_value < 0) {
			throw new Exception("Invalid {$context} value.");
		}

		return $parsed_value;
	}

	/**
	 * Ensure that the schema for the current model class has been initialized.
	 *
	 * Static query methods may be called before any model instance has been
	 * created. In that case, instantiate the model once so its validated schema is
	 * available in the shared schema cache.
	 *
	 * @return void
	 */
	protected static function ensureSchemaInitialized(): void {
		if (!array_key_exists(static::class, self::$schema_cache)) {
			new static();
		}
	}

	/**
	 * Return the SQL projection for the current model class.
	 *
	 * The projection includes every declared model field, regardless of
	 * its serialization visibility. Physical columns not represented by
	 * the model are excluded.
	 *
	 * The projection is built lazily from initialized schema metadata
	 * and reused by subsequent read operations.
	 *
	 * @return string Comma-separated quoted SQL column identifiers.
	 */
	private static function getSelectProjection(): string {
		$class_name = static::class;

		if (!isset(self::$select_projection_cache[$class_name])) {
			$columns = [];

			foreach (array_keys(self::$schema_cache[$class_name]['fields']) as $field_name) {
				$columns[] = '`' . str_replace('`', '``', $field_name) . '`';
			}

			self::$select_projection_cache[$class_name] = implode(', ', $columns);
		}

		return self::$select_projection_cache[$class_name];
	}

	/**
	 * Validate and normalize query conditions using the current model schema.
	 *
	 * Condition values follow the same normalization rules as values assigned to
	 * model properties. This guarantees that exact types such as DECIMAL preserve
	 * their canonical representation when used in queries.
	 *
	 * @param array<string, mixed> $conditions Query conditions indexed by field.
	 *
	 * @return array<string, string|int|float|bool|null> Normalized conditions.
	 *
	 * @throws \InvalidArgumentException If a condition references an unknown model
	 *                                   field.
	 * @throws \UnexpectedValueException If a condition value cannot be normalized
	 *                                   to the field ORM type.
	 * @throws \Exception If a field name is not a valid SQL identifier.
	 */
	protected static function normalizeConditions(array $conditions): array {
		static::ensureSchemaInitialized();

		$schema = self::$schema_cache[static::class];
		$default_precision = self::getConfiguredTimestampPrecision();
		$normalized_conditions = [];

		foreach ($conditions as $field_name => $value) {
			if (!is_string($field_name)) {
				throw new \InvalidArgumentException('ORM query condition field names must be strings.');
			}

			$field_name = self::validateSqlIdentifier($field_name, 'field');

			if (!array_key_exists($field_name, $schema['fields'])) {
				throw new \InvalidArgumentException("Unknown model field '{$field_name}'.");
			}

			$normalized_conditions[$field_name] = self::normalizeSchemaFieldValue(
				$schema,
				$field_name,
				$value,
				$default_precision
			);
		}

		return $normalized_conditions;
	}

	/**
	 * Build the SQL parameter expression for a model field.
	 *
	 * BIGINT UNSIGNED and DECIMAL values are bound as strings
	 * and explicitly converted to their numeric SQL types
	 * to avoid loss of precision during implicit conversions.
	 *
	 * @param string $field_name Model field name.
	 *
	 * @return string SQL parameter expression.
	 */
	private static function getSqlParameterExpression(string $field_name): string {
		$placeholder = ':' . $field_name;

		$field = self::$schema_cache[static::class]['fields'][$field_name] ?? null;

		if ($field === null) {
			return $placeholder;
		}

		if ($field['type'] === OField::BIGINT && $field['unsigned']) {
			return "CAST({$placeholder} AS UNSIGNED)";
		}

		if ($field['type'] === OField::DECIMAL) {
			$precision = $field['precision'];
			$scale = $field['scale'];

			return "CAST({$placeholder} AS DECIMAL({$precision},{$scale}))";
		}

		return $placeholder;
	}

	/**
	 * Build a WHERE clause and its bound parameters.
	 *
	 * @param array<string, mixed> $conditions Query conditions indexed by field.
	 *
	 * @return array{
	 *     clause: string,
	 *     params: array<string, mixed>
	 * } Built WHERE clause and parameters.
	 *
	 * @throws \Exception If a field name is invalid.
	 */
	protected static function buildWhereClause(array $conditions): array {
		$params = [];
		$where_clauses = [];

		foreach ($conditions as $field => $value) {
			if (!is_string($field)) {
				throw new Exception("Invalid SQL field '{$field}'.");
			}

			$field = self::validateSqlIdentifier($field, 'field');

			if ($value === null) {
				$where_clauses[] = "`{$field}` IS NULL";
				continue;
			}

			$field_type = self::$schema_cache[static::class]['fields'][$field]['type'] ?? null;

			if ($field_type === OField::JSON) {
				// Compare complete JSON documents byte by byte.
				$where_clauses[] = "CAST(`{$field}` AS BINARY) = CAST(:{$field} AS BINARY)";
			} else {
				$where_clauses[] = "`{$field}` = " . self::getSqlParameterExpression($field);
			}

			$params[":{$field}"] = $value;
		}

		return [
			'clause' => implode(' AND ', $where_clauses),
			'params' => $params
		];
	}

	/**
	 * Execute a prepared statement binding parameters with their PDO types.
	 *
	 * Boolean, integer and null values are explicitly bound using their matching
	 * PDO parameter types. Other supported ORM scalar values are bound as strings.
	 *
	 * @param PDOStatement $stmt Prepared statement to execute.
	 * @param array<string, mixed> $params Parameters indexed by placeholder name.
	 *
	 * @return bool Whether the statement was executed successfully.
	 */
	protected static function executeStatement(PDOStatement $stmt, array $params): bool {
		foreach ($params as $name => $value) {
			if (is_float($value)) {
				$value = OFloatType::formatSqlValue($value);
			}

			$type = match (true) {
				is_bool($value) => PDO::PARAM_BOOL,
				is_int($value) => PDO::PARAM_INT,
				$value === null => PDO::PARAM_NULL,
				default => PDO::PARAM_STR
			};

			if (!$stmt->bindValue($name, $value, $type)) {
				return false;
			}
		}

		return $stmt->execute();
	}

	/**
	 * Apply supported SQL query options.
	 *
	 * @param string $sql Base SQL query.
	 * @param array{
	 *     order_by?: string,
	 *     limit?: int|string,
	 *     offset?: int|string,
	 *     cache?: bool,
	 *     for_update?: bool
	 * } $options Query options.
	 *
	 * @return string SQL query with applied options.
	 *
	 * @throws \Exception If an option contains an invalid SQL identifier or
	 *                    numeric value.
	 * @throws \InvalidArgumentException If an unsupported option or value type is
	 *                                   supplied.
	 */
	protected static function applyQueryOptions(string $sql, array $options): string {
		self::validateQueryOptions($options);

		if (isset($options['order_by'])) {
			[$field, $direction] = array_pad(explode('#', $options['order_by']), 2, 'ASC');

			$field = self::validateSqlIdentifier(trim($field), 'order field');

			$direction = strtoupper(trim($direction));

			if ($direction !== 'ASC' && $direction !== 'DESC') {
				$direction = 'ASC';
			}

			$sql .= " ORDER BY `{$field}` {$direction}";
		}

		$has_limit = isset($options['limit']);

		if ($has_limit) {
			if (
				is_int($options['limit']) ||
				(is_string($options['limit']) && preg_match('/^\d+$/', $options['limit']))
			) {
				$count = null;

				$start = self::parseNonNegativeInteger($options['limit'], 'limit');
			} else {
				[$start, $count] = array_pad(explode('#', $options['limit']), 2, null);

				$start = self::parseNonNegativeInteger($start, 'limit start');

				$count = self::parseNonNegativeInteger($count, 'limit count');
			}

			if ($count !== null) {
				$sql .= " LIMIT {$start}, {$count}";
			} else {
				$sql .= " LIMIT {$start}";
			}
		}

		if (isset($options['offset'])) {
			$offset = self::parseNonNegativeInteger($options['offset'], 'offset');

			if (!$has_limit) {
				$sql .= ' LIMIT 18446744073709551615';
			}

			$sql .= " OFFSET {$offset}";
		}

		return $sql;
	}

	/**
	 * Quote a value for generated SQL.
	 *
	 * @param mixed $value Value to quote
	 *
	 * @return string SQL representation of the value
	 */
	protected static function quoteSqlValue(mixed $value): string {
		if ($value === null) {
			return 'NULL';
		}

		if (is_bool($value)) {
			return $value ? '1' : '0';
		}

		if (is_int($value)) {
			return (string) $value;
		}

		if (is_float($value)) {
			return OFloatType::formatSqlValue($value);
		}

		return "'" . str_replace("'", "''", (string) $value) . "'";
	}

	/**
	 * Quote a canonical textual default for generated MariaDB SQL.
	 *
	 * Backslashes and ASCII control characters are represented using
	 * constant hexadecimal conversion expressions to avoid SQL mode-dependent
	 * escaping and MariaDB textual default serialization issues.
	 *
	 * Ordinary values remain readable SQL string literals.
	 *
	 * @param string $value Validated textual default.
	 *
	 * @return string SQL literal.
	 */
	private static function quoteCanonicalTextDefault(string $value): string {
		if (str_contains($value, '\\') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
			return "(CONVERT(UNHEX('" . strtoupper(bin2hex($value)) . "') USING utf8mb4))";
		}

		return self::quoteSqlValue($value);
	}

	/**
	 * Validate ORM query options.
	 *
	 * Supported options:
	 * - order_by: Field and optional direction using "field#ASC" or "field#DESC".
	 * - limit: Maximum number of rows or "start#count".
	 * - offset: Number of rows to skip.
	 * - cache: Whether result caching is permitted for this query.
	 * - for_update: Whether to acquire an exclusive database lock.
	 *
	 * @param array<array-key, mixed> $options Query options to validate.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If an option name or value type is invalid.
	 */
	protected static function validateQueryOptions(array $options): void {
		$allowed_options = ['order_by', 'limit', 'offset', 'cache', 'for_update'];

		foreach ($options as $key => $value) {
			if (!is_string($key) || !in_array($key, $allowed_options, true)) {
				throw new \InvalidArgumentException("Unsupported ORM query option '{$key}'.");
			}

			if ($key === 'order_by' && !is_string($value)) {
				throw new \InvalidArgumentException("ORM query option 'order_by' must be a string.");
			}

			if (($key === 'limit' || $key === 'offset') && !is_int($value) && !is_string($value)) {
				throw new \InvalidArgumentException(
					"ORM query option '{$key}' must be an integer or string."
				);
			}

			if (($key === 'cache' || $key === 'for_update') && !is_bool($value)) {
				throw new \InvalidArgumentException("ORM query option '{$key}' must be a boolean.");
			}
		}
	}

	/**
	 * Create a new model instance.
	 *
	 * The model is always marked as a new record regardless of whether primary
	 * key values are provided in the initial data.
	 *
	 * @param array<array-key, mixed> $data Initial field values.
	 *
	 * @return static New model instance.
	 *
	 * @throws \InvalidArgumentException If an input key does not match a model
	 *                                   field.
	 * @throws \UnexpectedValueException If a field value cannot be normalized.
	 */
	public static function create(array $data = []): static {
		$instance = new static($data);
		$instance->assertNoDatabaseManagedCreationInput($data);
		$instance->is_new_record = true;
		$instance->assertDatabaseManagedValuesUnchanged();

		return $instance;
	}

	/**
	 * Create a model instance representing an existing persisted record.
	 *
	 * Every primary key field must have a value.
	 *
	 * @param array<array-key, mixed> $data Persisted record values.
	 *
	 * @return static Model instance.
	 *
	 * @throws \InvalidArgumentException If an input field is invalid or any
	 *                                   primary key value is missing.
	 * @throws \UnexpectedValueException If a field value cannot be normalized.
	 */
	public static function from(array $data): static {
		$instance = new static($data);
		$schema = self::$schema_cache[static::class];

		foreach ($schema['primary_key'] as $primary_key) {
			if ($instance->$primary_key === null) {
				throw new \InvalidArgumentException(
					"Cannot create an existing model instance without primary key field '{$primary_key}'."
				);
			}
		}

		$instance->is_new_record = false;

		return $instance;
	}

	/**
	 * Find one record matching the given conditions.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 *
	 * @return static|null Matching model or null.
	 */
	public static function findOne(array $conditions): ?static {
		$results = static::where($conditions, [
			'limit' => 1
		]);

		return $results[0] ?? null;
	}

	/**
	 * Find one record without using or populating the result cache.
	 *
	 * Previously cached results are invalidated before the query.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 *
	 * @return static|null Matching model or null.
	 */
	public static function findOneFresh(array $conditions): ?static {
		$results = static::where($conditions, [
			'limit' => 1,
			'cache' => false
		]);

		return $results[0] ?? null;
	}

	/**
	 * Find one record using an exclusive database lock.
	 *
	 * The database connection must have an active transaction.
	 * The query never uses or populates the ORM result cache.
	 *
	 * The lock remains subject to the database transaction
	 * lifecycle and isolation guarantees.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 *
	 * @return static|null Matching model or null.
	 *
	 * @throws \LogicException If no database transaction is active.
	 * @throws \RuntimeException If the query cannot be executed.
	 */
	public static function findOneForUpdate(array $conditions): ?static {
		$results = static::where($conditions, [
			'limit' => 1,
			'for_update' => true
		]);

		return $results[0] ?? null;
	}

	/**
	 * Find records matching the given conditions.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 * @param array{
	 *     order_by?: string,
	 *     limit?: int|string,
	 *     offset?: int|string,
	 *     cache?: bool,
	 *     for_update?: bool
	 * } $options Query options.
	 *
	 * @return list<static> Matching model instances.
	 *
	 * @throws \InvalidArgumentException If query options are invalid.
	 * @throws \RuntimeException If the query cannot be executed.
	 * @throws \LogicException If a locking read is requested
	 *                        without an active transaction.
	 */
	public static function where(array $conditions, array $options = []): array {
		self::validateQueryOptions($options);

		if ($conditions === []) {
			return static::all($options);
		}

		$conditions = static::normalizeConditions($conditions);

		static::ensureSchemaInitialized();

		$table_name = self::$schema_cache[static::class]['table_name'];

		$where = self::buildWhereClause($conditions);

		$projection = self::getSelectProjection();

		$sql = "SELECT {$projection} FROM `{$table_name}` WHERE " . $where['clause'];

		$sql = self::applyQueryOptions($sql, $options);

		return self::queryResults($table_name, 'where', $conditions, $options, $sql, $where['params']);
	}

	/**
	 * Get all model records.
	 *
	 * @param array{
	 *     order_by?: string,
	 *     limit?: int|string,
	 *     offset?: int|string,
	 *     cache?: bool,
	 *     for_update?: bool
	 * } $options Query options.
	 *
	 * @return list<static> Model instances.
	 *
	 * @throws \InvalidArgumentException If query options are invalid.
	 * @throws \RuntimeException If the query cannot be executed.
	 * @throws \LogicException If a locking read is requested
	 *                        without an active transaction.
	 */
	public static function all(array $options = []): array {
		self::validateQueryOptions($options);

		static::ensureSchemaInitialized();

		$table_name = self::$schema_cache[static::class]['table_name'];

		$projection = self::getSelectProjection();

		$sql = "SELECT {$projection} FROM `{$table_name}`";

		$sql = self::applyQueryOptions($sql, $options);

		return self::queryResults($table_name, 'all', [], $options, $sql);
	}

	/**
	 * Count records matching the given conditions.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 *
	 * @return int Number of matching records.
	 */
	public static function count(array $conditions = []): int {
		if ($conditions !== []) {
			$conditions = static::normalizeConditions($conditions);
		}

		static::ensureSchemaInitialized();

		$table_name = self::$schema_cache[static::class]['table_name'];

		$connection = ODB::getInstanceContext();
		$db = $connection['link'];

		try {
			self::prepareResultsCacheContext($db);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		// Build the base COUNT query
		$sql = "SELECT COUNT(*) as `num` FROM `{$table_name}`";

		// Add WHERE conditions if defined
		$params = [];

		if (!empty($conditions)) {
			$where = self::buildWhereClause($conditions);
			$sql .= ' WHERE ' . $where['clause'];
			$params = $where['params'];
		}

		try {
			// Prepare and execute the query
			$stmt = $db->prepare($sql);
			self::executeStatement($stmt, $params);

			// Get the result
			$result = $stmt->fetch(PDO::FETCH_ASSOC);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		return (int) ($result['num'] ?? 0);
	}

	/**
	 * Recover and normalize an auto-increment primary key after a successful
	 * INSERT.
	 *
	 * @param array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } $connection Connection used for the successful write.
	 * @param string $field_name Primary key field name.
	 * @param string $field_type ORM primary key type.
	 * @param bool $unsigned Whether the primary key is unsigned.
	 *
	 * @return int|string Positive generated primary key.
	 *
	 * @throws OInsertIdentityException If the generated primary key cannot
	 *                                  be recovered or represented safely.
	 */
	private static function recoverGeneratedPrimaryKey(
		array $connection,
		string $field_name,
		string $field_type,
		bool $unsigned
	): int|string {
		try {
			try {
				$raw_id = $connection['link']->lastInsertId();
			} catch (PDOException $failure) {
				self::reportConnectionFailure($connection, $failure);

				throw $failure;
			}

			if ($raw_id === false) {
				throw new \UnexpectedValueException('PDO did not return a generated primary key.');
			}

			$id = $unsigned
				? OIntegerType::normalizeUnsignedValue($field_name, $field_type, $raw_id)
				: self::normalizeModelValue($field_name, $field_type, $raw_id);

			$is_positive =
				$field_type === OField::BIGINT && $unsigned
					? is_string($id) && $id !== '0'
					: is_int($id) && $id > 0;

			if (!$is_positive) {
				throw new \UnexpectedValueException(
					"Generated primary key '{$field_name}' must be a positive integer."
				);
			}

			return $id;
		} catch (\Throwable $exception) {
			throw new OInsertIdentityException(
				'INSERT executed successfully, but generated primary key ' .
					"'{$field_name}' could not be recovered. " .
					'The model cannot be used for further writes.',
				0,
				$exception
			);
		}
	}

	/**
	 * Prevent writes using a model whose generated identity could not
	 * be recovered after a successful INSERT.
	 *
	 * @return void
	 *
	 * @throws \LogicException If the model has an unavailable generated
	 *                         primary key.
	 */
	private function assertInsertIdentityAvailable(): void {
		if ($this->insert_identity_unavailable) {
			throw new \LogicException(
				'The model cannot be used for writes because its generated ' .
					'primary key could not be recovered after INSERT.'
			);
		}
	}

	/**
	 * Ensure that database-managed fields have not been modified.
	 *
	 * New records must not contain database-managed values. Existing records
	 * must retain the exact values captured during hydration or synchronization.
	 *
	 * Uninitialized properties are also rejected.
	 *
	 * @return void
	 *
	 * @throws \LogicException If a database-managed field has been modified.
	 */
	private function assertDatabaseManagedValuesUnchanged(): void {
		$schema = self::$schema_cache[static::class];
		$managed_fields = $schema['database_managed_fields'];

		if ($managed_fields === []) {
			return;
		}

		$values = get_object_vars($this);

		foreach ($managed_fields as $field_name) {
			if (!array_key_exists($field_name, $values)) {
				throw new \LogicException("Database-managed field '{$field_name}' cannot be modified.");
			}

			if ($this->is_new_record) {
				$unchanged = $values[$field_name] === null;
			} else {
				$unchanged =
					array_key_exists($field_name, $this->original_values) &&
					$values[$field_name] === $this->original_values[$field_name];
			}

			if (!$unchanged) {
				throw new \LogicException("Database-managed field '{$field_name}' cannot be modified.");
			}
		}
	}

	/**
	 * Reset database-managed fields whose values are no longer available.
	 *
	 * Previously hydrated values may become invalid after a database write.
	 * A physically deleted record no longer has database-managed values.
	 *
	 * @return void
	 */
	private function resetDatabaseManagedValues(): void {
		$schema = self::$schema_cache[static::class];

		foreach ($schema['database_managed_fields'] as $field_name) {
			$this->$field_name = null;
		}
	}

	/**
	 * Synchronize a successfully written record and refresh its managed fields.
	 *
	 * The persisted state must be synchronized before attempting the refresh
	 * so that a refresh failure does not cause the write to be repeated.
	 *
	 * The caller must invalidate cached results before invoking this method.
	 *
	 * @param array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } $connection Connection used for the successful write.
	 *
	 * @return void
	 *
	 * @throws ODatabaseManagedRefreshException If the write succeeded but
	 *                                          managed values could not be refreshed.
	 */
	private function synchronizeAfterSuccessfulWrite(array $connection): void {
		$schema = self::$schema_cache[static::class];

		if ($schema['database_managed_fields'] === []) {
			$this->syncOriginalValues();

			return;
		}

		$this->resetDatabaseManagedValues();
		$this->syncOriginalValues();

		try {
			$this->refreshDatabaseManagedFieldsUsingConnection($connection);
		} catch (\Throwable $exception) {
			throw new ODatabaseManagedRefreshException(
				'Database write executed successfully, but database-managed field refresh failed.',
				true,
				$exception
			);
		}
	}

	/**
	 * Refresh database-managed fields using the supplied connection.
	 *
	 * All returned values are normalized before any model property or
	 * original value is modified.
	 *
	 * The caller must ensure that the model has a complete persisted identity.
	 *
	 * @param array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } $connection Active connection context.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the database query fails.
	 * @throws \UnexpectedValueException If the returned row or values are invalid.
	 */
	private function refreshDatabaseManagedFieldsUsingConnection(array $connection): void {
		$schema = self::$schema_cache[static::class];
		$managed_fields = $schema['database_managed_fields'];

		if ($managed_fields === []) {
			return;
		}

		$table_name = $schema['table_name'];
		$columns = [];
		$where_clause = [];
		$params = [];

		foreach ($managed_fields as $field_name) {
			$columns[] = "`{$field_name}`";
		}

		foreach ($schema['primary_key'] as $primary_key_field) {
			$where_clause[] =
				"`{$primary_key_field}` = " . self::getSqlParameterExpression($primary_key_field);

			$params[":{$primary_key_field}"] = $this->$primary_key_field;
		}

		$sql =
			'SELECT ' .
			implode(',', $columns) .
			" FROM `{$table_name}` WHERE " .
			implode(' AND ', $where_clause) .
			' LIMIT 2';

		try {
			$stmt = $connection['link']->prepare($sql);

			if ($stmt === false || !self::executeStatement($stmt, $params)) {
				throw new \RuntimeException('Database-managed field refresh query could not be executed.');
			}

			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		if (count($rows) !== 1) {
			throw new \UnexpectedValueException(
				'Database-managed field refresh must return exactly one row.'
			);
		}

		$row = $rows[0] ?? null;

		if (!is_array($row) || count($row) !== count($managed_fields)) {
			throw new \UnexpectedValueException(
				'Database-managed field refresh returned an invalid column set.'
			);
		}

		$values = [];
		$default_precision = self::getConfiguredTimestampPrecision();

		foreach ($managed_fields as $field_name) {
			if (!array_key_exists($field_name, $row)) {
				throw new \UnexpectedValueException(
					"Database-managed field '{$field_name}' is missing from the refresh result."
				);
			}

			$values[$field_name] = self::normalizeSchemaFieldValue(
				$schema,
				$field_name,
				$row[$field_name],
				$default_precision
			);
		}

		foreach ($values as $field_name => $value) {
			$this->$field_name = $value;
			$this->original_values[$field_name] = $value;
		}
	}

	/**
	 * Refresh database-managed field values from the database.
	 *
	 * Ordinary model fields and their original values remain unchanged.
	 * The current primary key must match the persisted identity.
	 *
	 * Models without database-managed fields require no refresh.
	 *
	 * @return void
	 *
	 * @throws \LogicException If the model does not have a usable persisted identity.
	 * @throws ODatabaseManagedRefreshException If the refresh fails.
	 */
	public function refreshDatabaseManagedFields(): void {
		$schema = self::$schema_cache[static::class];

		if ($schema['database_managed_fields'] === []) {
			return;
		}

		$this->assertInsertIdentityAvailable();

		if ($this->is_new_record) {
			throw new \LogicException(
				'Database-managed field refresh requires an existing persisted model.'
			);
		}

		foreach ($schema['primary_key'] as $primary_key_field) {
			if (!isset($this->$primary_key_field)) {
				throw new \LogicException(
					"Persisted model primary key field '{$primary_key_field}' cannot be null."
				);
			}

			if (
				!array_key_exists($primary_key_field, $this->original_values) ||
				$this->$primary_key_field !== $this->original_values[$primary_key_field]
			) {
				throw new \LogicException(
					"Primary key field '{$primary_key_field}' cannot be modified before refreshing database-managed fields."
				);
			}
		}

		self::clearResultsCache();

		try {
			$connection = ODB::getInstanceContext();

			$this->refreshDatabaseManagedFieldsUsingConnection($connection);
		} catch (\Throwable $exception) {
			throw new ODatabaseManagedRefreshException(
				'Database-managed field refresh failed.',
				false,
				$exception
			);
		}
	}

	/**
	 * Save the model to the database.
	 *
	 * New records are inserted and persisted records are updated only when
	 * their values have changed.
	 *
	 * @return bool Whether the database operation succeeded.
	 *
	 * @throws \LogicException If the model cannot be used for persistence.
	 * @throws \Exception If model validation fails.
	 * @throws OInsertIdentityException If an INSERT succeeds but its
	 *                                  generated identity cannot be recovered.
	 * @throws ODatabaseManagedRefreshException If a write succeeds but
	 *                                          managed values cannot be refreshed.
	 */
	public function save(): bool {
		$this->assertInsertIdentityAvailable();
		$this->assertDatabaseManagedValuesUnchanged();

		if ($this->is_new_record) {
			$this->applyDefaults();
		}

		$this->validate();

		$schema = self::$schema_cache[static::class];
		$table_name = $schema['table_name'];
		$fields = $schema['fields'];

		$connection = ODB::getInstanceContext();

		try {
			if (self::$results_cache !== []) {
				self::prepareResultsCacheContext($connection['link']);
			}
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		if ($this->is_new_record) {
			$columns = [];
			$placeholders = [];
			$params = [];
			foreach ($fields as $field_name => $field) {
				if ($field['database_managed']) {
					continue;
				}

				if (
					in_array($field_name, $schema['primary_key'], true) &&
					!empty($field['auto_increment'])
				) {
					continue;
				}

				$columns[] = "`{$field_name}`";
				$placeholders[] = self::getSqlParameterExpression($field_name);
				$params[":{$field_name}"] = $this->$field_name;
			}

			$instant = $this->getOrmTimestampNow();
			$default_precision = self::getConfiguredTimestampPrecision();
			$created_at_value = null;
			$updated_at_value = null;
			if ($schema['created_at'] !== null) {
				$created_at_field = $schema['created_at'];
				$created_at_value = OTimestampPrecision::format(
					$instant,
					self::resolveTimestampPrecision($schema, $created_at_field, $default_precision)
				);

				$params[":{$created_at_field}"] = $created_at_value;
			}

			if ($schema['updated_at'] !== null) {
				$updated_at_field = $schema['updated_at'];
				$updated_at_value = OTimestampPrecision::format(
					$instant,
					self::resolveTimestampPrecision($schema, $updated_at_field, $default_precision)
				);

				$params[":{$updated_at_field}"] = $updated_at_value;
			}

			$sql =
				"INSERT INTO `{$table_name}` (" .
				implode(',', $columns) .
				') VALUES (' .
				implode(',', $placeholders) .
				')';

			$result = self::executeWriteStatement($connection, $sql, $params);

			if (!$result) {
				return false;
			}

			/*
			 * The INSERT has been executed successfully. Invalidate cached rows
			 * immediately, even if recovering the generated identity fails.
			 *
			 * This does not imply that an active transaction has been committed.
			 */
			self::clearResultsCache();

			$this->is_new_record = false;

			foreach ($schema['primary_key'] as $primary_key_field) {
				$field = $fields[$primary_key_field];

				if (!empty($field['auto_increment'])) {
					/*
					 * Do not retain an explicitly supplied value for an
					 * auto-increment field or allow another write if identity
					 * recovery fails.
					 */
					$this->insert_identity_unavailable = true;
					$this->$primary_key_field = null;

					$this->$primary_key_field = self::recoverGeneratedPrimaryKey(
						$connection,
						$primary_key_field,
						$field['type'],
						$field['unsigned']
					);

					$this->insert_identity_unavailable = false;

					break;
				}
			}

			if ($schema['created_at'] !== null && $created_at_value !== null) {
				$this->{$schema['created_at']} = $created_at_value;
			}

			if ($schema['updated_at'] !== null && $updated_at_value !== null) {
				$this->{$schema['updated_at']} = $updated_at_value;
			}

			$this->synchronizeAfterSuccessfulWrite($connection);

			return true;
		}

		$this->assertPersisted();

		$updates = [];
		$params = [];
		$updated_at_field = $schema['updated_at'];
		foreach ($fields as $field_name => $field) {
			if ($field['database_managed']) {
				continue;
			}
			if (in_array($field_name, $schema['primary_key'], true)) {
				continue;
			}
			if ($field_name === $updated_at_field) {
				continue;
			}

			if ($this->$field_name !== $this->original_values[$field_name]) {
				$updates[] = "`{$field_name}` = " . self::getSqlParameterExpression($field_name);
				$params[":{$field_name}"] = $this->$field_name;
			}
		}

		if ($updates === []) {
			return true;
		}

		$updated_at_value = null;
		if ($updated_at_field !== null) {
			$updated_at_value = OTimestampPrecision::format(
				$this->getOrmTimestampNow(),
				self::resolveTimestampPrecision(
					$schema,
					$updated_at_field,
					self::getConfiguredTimestampPrecision()
				)
			);

			$updates[] = "`{$updated_at_field}` = :{$updated_at_field}";
			$params[":{$updated_at_field}"] = $updated_at_value;
		}

		$where_clause = [];
		foreach ($schema['primary_key'] as $primary_key_field) {
			$where_clause[] =
				"`{$primary_key_field}` = " . self::getSqlParameterExpression($primary_key_field);
			$params[":{$primary_key_field}"] = $this->$primary_key_field;
		}

		$sql =
			"UPDATE `{$table_name}` SET " .
			implode(',', $updates) .
			' WHERE ' .
			implode(' AND ', $where_clause);

		$result = self::executeWriteStatement($connection, $sql, $params);
		if (!$result) {
			return false;
		}

		if ($updated_at_field !== null && $updated_at_value !== null) {
			$this->$updated_at_field = $updated_at_value;
		}

		self::clearResultsCache();
		$this->synchronizeAfterSuccessfulWrite($connection);

		return true;
	}

	/**
	 * Delete the persisted model.
	 *
	 * Models with an ODeletedAt field are soft-deleted. Models without one are
	 * removed from the database and become new/transient instances again.
	 *
	 * @return bool Whether the database operation succeeded.
	 *
	 * @throws \LogicException If the model does not represent a persisted record.
	 * @throws ODatabaseManagedRefreshException If a soft delete succeeds but
	 *                                          managed values cannot be refreshed.
	 */
	public function delete(): bool {
		$this->assertPersisted();
		$this->assertDatabaseManagedValuesUnchanged();

		$schema = self::$schema_cache[static::class];
		$table_name = $schema['table_name'];
		$primary_keys = $schema['primary_key'];
		$connection = ODB::getInstanceContext();

		try {
			if (self::$results_cache !== []) {
				self::prepareResultsCacheContext($connection['link']);
			}
		} catch (PDOException $failure) {
			self::reportConnectionFailure($connection, $failure);

			throw $failure;
		}

		$where_clause = [];
		$params = [];
		foreach ($primary_keys as $primary_key) {
			$where_clause[] = "`{$primary_key}` = " . self::getSqlParameterExpression($primary_key);
			$params[":{$primary_key}"] = $this->$primary_key;
		}

		if ($schema['deleted_at'] !== null) {
			$deleted_at_field = $schema['deleted_at'];
			$deleted_at_value = OTimestampPrecision::format(
				$this->getOrmTimestampNow(),
				self::resolveTimestampPrecision(
					$schema,
					$deleted_at_field,
					self::getConfiguredTimestampPrecision()
				)
			);

			$sql =
				"UPDATE `{$table_name}` SET " .
				"`{$deleted_at_field}` = :{$deleted_at_field}" .
				' WHERE ' .
				implode(' AND ', $where_clause);

			$params[":{$deleted_at_field}"] = $deleted_at_value;

			$result = self::executeWriteStatement($connection, $sql, $params);
			if (!$result) {
				return false;
			}

			$this->$deleted_at_field = $deleted_at_value;

			self::clearResultsCache();
			$this->synchronizeAfterSuccessfulWrite($connection);

			return true;
		}

		$sql = "DELETE FROM `{$table_name}` WHERE " . implode(' AND ', $where_clause);

		$result = self::executeWriteStatement($connection, $sql, $params);
		if (!$result) {
			return false;
		}

		/*
		 * A hard-deleted model no longer represents a persisted row. Mark it as a
		 * new record so a subsequent save performs an INSERT rather than attempting
		 * to UPDATE a row that no longer exists.
		 */
		$this->resetDatabaseManagedValues();
		$this->is_new_record = true;
		$this->original_values = [];

		self::clearResultsCache();

		return true;
	}

	/**
	 * Get a field value, optionally applying type-specific formatting.
	 *
	 * Date and datetime fields require a date format as the first additional parameter.
	 * Float fields require the number of decimals, decimal separator and
	 * thousands separator as the first three additional parameters.
	 *
	 * Additional parameters are ignored for field types that do not require
	 * formatting.
	 *
	 * @param string $field Field name.
	 * @param mixed ...$params Type-specific formatting parameters.
	 *
	 * @return string|int|float|bool|null Field value or formatted value.
	 *
	 * @throws \Exception If the requested field does not exist.
	 * @throws \InvalidArgumentException If formatting parameters are missing or
	 *                                   have invalid types.
	 * @throws \UnexpectedValueException If a date field contains an invalid value.
	 */
	public function get(string $field, mixed ...$params): string|int|float|bool|null {
		$schema = self::$schema_cache[static::class];

		if (!array_key_exists($field, $schema['fields'])) {
			throw new Exception("The field '{$field}' does not exist in the model.");
		}

		$field_schema = $schema['fields'][$field];
		$value = $this->$field;

		if ($value === null) {
			return null;
		}

		if (in_array($field_schema['type'], [OField::DATE, OField::DATETIME], true)) {
			if (!array_key_exists(0, $params) || !is_string($params[0])) {
				throw new \InvalidArgumentException(
					"A string format must be provided for temporal field '{$field}'."
				);
			}

			if (!is_string($value)) {
				throw new \UnexpectedValueException("Field '{$field}' contains an invalid temporal value.");
			}

			$date =
				$field_schema['type'] === OField::DATE
					? OTimestampPrecision::parseTemporalValue($value, 'Y-m-d')
					: OTimestampPrecision::parseDateTimeValue(
						$value,
						self::resolveTimestampPrecision(
							$schema,
							$field,
							self::getConfiguredTimestampPrecision()
						)
					);

			if ($date === null) {
				throw new \UnexpectedValueException("Field '{$field}' contains an invalid temporal value.");
			}

			return $date->format($params[0]);
		}

		if (OFloatType::isFloatingPoint($field_schema['type'])) {
			if (count($params) < 3) {
				throw new \InvalidArgumentException(
					"Float field '{$field}' requires decimals, decimal separator and thousands separator."
				);
			}

			if (!is_int($params[0])) {
				throw new \InvalidArgumentException(
					"The decimals parameter for float field '{$field}' must be an integer."
				);
			}

			if (!is_string($params[1])) {
				throw new \InvalidArgumentException(
					"The decimal separator for float field '{$field}' must be a string."
				);
			}

			if (!is_string($params[2])) {
				throw new \InvalidArgumentException(
					"The thousands separator for float field '{$field}' must be a string."
				);
			}

			return number_format($value, $params[0], $params[1], $params[2]);
		}

		return $value;
	}

	/**
	 * Ensure that the model represents a persisted record with a complete
	 * and usable primary key.
	 *
	 * @return void
	 *
	 * @throws \LogicException If the model is new, its primary key is
	 *                         incomplete or its generated identity could
	 *                         not be recovered.
	 * @throws \UnexpectedValueException If an integer primary key
	 *                                   is outside its supported range.
	 */
	protected function assertPersisted(): void {
		$this->assertInsertIdentityAvailable();

		if ($this->is_new_record) {
			throw new \LogicException('The operation requires an existing persisted model.');
		}

		$schema = self::$schema_cache[static::class];

		foreach ($schema['primary_key'] as $primary_key) {
			if ($this->$primary_key === null) {
				throw new \LogicException(
					"Persisted model primary key field '{$primary_key}' cannot be null."
				);
			}

			$field = $schema['fields'][$primary_key];
			$field_type = $field['type'];

			if ($field['unsigned']) {
				$this->$primary_key = self::normalizeUnsignedModelValue(
					$primary_key,
					$field_type,
					$this->$primary_key,
					$field['precision'],
					$field['scale']
				);
			} elseif (OIntegerType::hasExplicitSignedRange($field_type)) {
				OIntegerType::normalizeSignedValue($primary_key, $field_type, $this->$primary_key);
			} elseif (OFloatType::isFloatingPoint($field_type)) {
				OFloatType::normalizeValue($primary_key, $field_type, $this->$primary_key);
			} elseif (OTextType::isCharacterType($field_type)) {
				OTextType::normalizeCharacterValue(
					$primary_key,
					$field_type,
					$this->$primary_key,
					$field['max']
				);
			}
		}
	}

	/**
	 * Get the active default precision for automatic ORM timestamps.
	 *
	 * @return int Configured precision, or zero when no configuration is loaded.
	 */
	private static function getConfiguredTimestampPrecision(): int {
		$config = $GLOBALS['core']->config ?? null;

		return $config instanceof OConfig
			? $config->getOrmTimestampPrecision()
			: OTimestampPrecision::DEFAULT_PRECISION;
	}

	/**
	 * Resolve the effective precision of a DATETIME field.
	 *
	 * The cached schema stores only the explicitly declared precision.
	 * Automatic timestamp fields without an override inherit the active
	 * configuration; ordinary DATETIME fields default to seconds.
	 *
	 * @param array{
	 *     fields: array<string, array{timestamp_precision: int|null}>,
	 *     created_at: string|null,
	 *     updated_at: string|null,
	 *     deleted_at: string|null
	 * } $schema Cached model schema.
	 * @param string $field_name DATETIME field name.
	 * @param int $default_precision Configured automatic timestamp precision.
	 *
	 * @return int Effective fractional-second precision.
	 */
	private static function resolveTimestampPrecision(
		array $schema,
		string $field_name,
		int $default_precision
	): int {
		$precision = $schema['fields'][$field_name]['timestamp_precision'];

		if ($precision !== null) {
			return $precision;
		}

		if (
			$field_name === $schema['created_at'] ||
			$field_name === $schema['updated_at'] ||
			$field_name === $schema['deleted_at']
		) {
			return $default_precision;
		}

		return OTimestampPrecision::DEFAULT_PRECISION;
	}

	/**
	 * Get the model schema definition with effective timestamp precisions.
	 *
	 * The cached attribute metadata is not modified.
	 *
	 * @return array{
	 *     table_name: string,
	 *     table_comment: string,
	 *     table_collation: string|null,
	 *     table_indexes: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         unique: bool
	 *     }>,
	 *     table_foreign_keys: list<array{
	 *         name: string,
	 *         columns: list<string>,
	 *         referenced_table: string,
	 *         referenced_columns: list<string>,
	 *         on_delete: string,
	 *         on_update: string
	 *     }>,
	 *     fields: array<string, array{
	 *         name: string,
	 *         type: string,
	 *         unsigned: bool,
	 *         nullable: bool,
	 *         default: mixed,
	 *         max: int|null,
	 *         comment: string,
	 *         collation: string|null,
	 *         precision: int|null,
	 *         scale: int|null,
	 *         timestamp_precision: int|null,
	 *         visible: bool,
	 *         ref: string|null,
	 *         database_managed: bool,
	 *         generated: string|null,
	 *         primary?: bool,
	 *         auto_increment?: bool
	 *     }>,
	 *     primary_key: list<string>,
	 *     database_managed_fields: list<string>,
	 *     created_at: string|null,
	 *     updated_at: string|null,
	 *     deleted_at: string|null
	 * } Model schema.
	 *
	 * @throws \Exception If the model schema has not been initialized.
	 */
	public function getModel(): array {
		$class_name = static::class;

		if (!isset(self::$schema_cache[$class_name])) {
			throw new Exception("Model schema '{$class_name}' has not been initialized.");
		}

		$source = self::$schema_cache[$class_name];

		$default_precision = self::getConfiguredTimestampPrecision();

		$timezone = date_default_timezone_get();

		$cached = self::$effective_schema_cache[$class_name] ?? null;

		if (
			$cached !== null &&
			$cached['precision'] === $default_precision &&
			$cached['timezone'] === $timezone &&
			$cached['source'] === $source
		) {
			return $cached['schema'];
		}

		$schema = $source;

		foreach ($schema['fields'] as $field_name => $field) {
			if ($field['type'] === OField::DATETIME) {
				$timestamp_precision = self::resolveTimestampPrecision(
					$source,
					$field_name,
					$default_precision
				);

				$schema['fields'][$field_name]['timestamp_precision'] = $timestamp_precision;

				if (
					$field['default'] !== null &&
					!self::isCurrentTimestampDefault($field['type'], $field['default'])
				) {
					$schema['fields'][$field_name]['default'] = self::normalizeDateTimeValue(
						$field_name,
						$field['default'],
						$timestamp_precision
					);
				}
			}
		}

		self::$effective_schema_cache[$class_name] = [
			'precision' => $default_precision,
			'timezone' => $timezone,
			'source' => $source,
			'schema' => $schema
		];

		return $schema;
	}

	/**
	 * Return the model data as an array.
	 *
	 * Only fields marked as visible are included.
	 *
	 * @return array<string, mixed> Model field values.
	 */
	public function toArray(): array {
		$schema = self::$schema_cache[static::class];
		$data = [];

		foreach ($schema['fields'] as $field_name => $field) {
			if ($field['visible']) {
				$data[$field_name] = $this->$field_name;
			}
		}

		return $data;
	}

	/**
	 * Return a JSON representation of the model data.
	 *
	 * @return string JSON representation of the model data.
	 *
	 * @throws \JsonException If the model data cannot be encoded as JSON.
	 */
	public function toJSON(): string {
		return json_encode(
			$this->toArray(),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * Return a SQL representation of the model class
	 *
	 * @return string SQL representation of the model class
	 *
	 * @throws \LogicException If a database-managed field or an unsupported
	 *                         comment prevents faithful SQL schema generation.
	 */
	public function toSQL(): string {
		$class_name = static::class;

		// Get schema model from cache
		$schema = self::$schema_cache[$class_name];
		$table_name = $schema['table_name'];
		$table_collation = $schema['table_collation'] ?? OSqlCollation::DEFAULT_COLLATION;
		$fields = $schema['fields'];
		if ($schema['database_managed_fields'] !== []) {
			$field_name = $schema['database_managed_fields'][0];

			throw new \LogicException(
				"Cannot generate SQL for database-managed field '{$field_name}' " .
					"in table '{$table_name}'. Define its schema in the application SQL."
			);
		}
		$default_precision = self::getConfiguredTimestampPrecision();

		$sql_fields = [];
		$primary_key = [];
		$foreign_keys = [];
		$keys = [];
		$explicit_index_names = array_map('strtolower', array_column($schema['table_indexes'], 'name'));
		$explicit_foreign_key_names = array_map(
			'strtolower',
			array_column($schema['table_foreign_keys'], 'name')
		);

		foreach ($fields as $field_name => $field) {
			$sql_field = "`{$field_name}`";
			$timestamp_precision = 0;

			// Field type
			switch ($field['type']) {
				case OField::NUMBER:
					$sql_field .= ' INT(11)';
					break;

				case OField::INT:
					$sql_field .= ' INT';
					break;

				case OField::BIGINT:
					$sql_field .= ' BIGINT';
					break;

				case OField::TINYINT:
					$sql_field .= ' TINYINT';
					break;

				case OField::SMALLINT:
					$sql_field .= ' SMALLINT';
					break;

				case OField::MEDIUMINT:
					$sql_field .= ' MEDIUMINT';
					break;

				case OField::FLOAT:
					$sql_field .= ' FLOAT';
					break;

				case OField::DOUBLE:
					$sql_field .= ' DOUBLE';
					break;

				case OField::DECIMAL:
					$sql_field .= " DECIMAL({$field['precision']},{$field['scale']})";
					break;

				case OField::CHAR:
					$sql_field .= " CHAR({$field['max']})";
					break;

				case OField::VARCHAR:
				case OField::TEXT:
					$sql_field .= " VARCHAR({$field['max']})";
					break;

				case OField::TINYTEXT:
				case OField::MEDIUMTEXT:
				case OField::LONGTEXT:
					$sql_field .= " {$field['type']}";
					break;

				case OField::JSON:
					$sql_field .= ' JSON';
					break;

				case OField::BOOL:
					$sql_field .= ' TINYINT(1)';
					break;

				case OField::DATE:
					$sql_field .= ' DATE';
					break;

				case OField::DATETIME:
					$timestamp_precision = self::resolveTimestampPrecision(
						$schema,
						$field_name,
						$default_precision
					);

					$sql_field .= ' DATETIME';

					if ($timestamp_precision > 0) {
						$sql_field .= "({$timestamp_precision})";
					}

					break;
			}

			if (OSqlCollation::supportsFieldType($field['type'])) {
				$collation = $field['collation'] ?? $table_collation;

				$sql_field .= " COLLATE {$collation}";
			}

			if ($field['unsigned']) {
				$sql_field .= ' UNSIGNED';
			}

			if (!$field['nullable']) {
				$sql_field .= ' NOT NULL';
			}

			// Default value
			if (isset($field['default'])) {
				$sql_field .= ' DEFAULT ';

				if (self::isCurrentTimestampDefault($field['type'], $field['default'])) {
					$sql_field .= 'CURRENT_TIMESTAMP';

					if ($timestamp_precision > 0) {
						$sql_field .= "({$timestamp_precision})";
					}
				} elseif (
					$field['type'] === OField::DECIMAL ||
					($field['type'] === OField::BIGINT && $field['unsigned'])
				) {
					$sql_field .= $field['default'];
				} elseif ($field['type'] === OField::DATETIME) {
					$sql_field .= self::quoteSqlValue(
						self::normalizeDateTimeValue($field_name, $field['default'], $timestamp_precision)
					);
				} elseif (
					OTextType::isCharacterType($field['type']) ||
					OTextType::isByteLimitedType($field['type']) ||
					$field['type'] === OField::JSON
				) {
					$sql_field .= self::quoteCanonicalTextDefault($field['default']);
				} else {
					$sql_field .= self::quoteSqlValue($field['default']);
				}
			}

			// Field comment
			if ($field['comment'] !== '') {
				$sql_field .=
					' COMMENT ' .
					OSqlComment::quote(
						$field['comment'],
						OSqlComment::COLUMN_MAX_LENGTH,
						"column '{$table_name}.{$field_name}'"
					);
			}

			// Primary key
			if (!empty($field['primary'])) {
				$primary_key[] = "`{$field_name}`";
				if (!empty($field['auto_increment'])) {
					$sql_field .= ' AUTO_INCREMENT';
				}
			}

			// Foreign keys
			if (!empty($field['ref'])) {
				$ref_parts = explode('.', $field['ref']);
				if (count($ref_parts) !== 2) {
					throw new Exception("Invalid reference '{$field['ref']}' for field '{$field_name}'.");
				}

				[$ref_table, $ref_column] = $ref_parts;
				$ref_table = self::validateSqlIdentifier($ref_table, 'reference table');
				$ref_column = self::validateSqlIdentifier($ref_column, 'reference column');
				$constraint_name = "fk_{$table_name}_{$field_name}_{$ref_table}";

				if (in_array(strtolower($constraint_name), $explicit_foreign_key_names, true)) {
					throw new \LogicException(
						"Explicit foreign key '{$constraint_name}' conflicts " .
							"with a legacy foreign key in table '{$table_name}'."
					);
				}

				$legacy_index_name = "{$constraint_name}_idx";

				if (in_array(strtolower($legacy_index_name), $explicit_index_names, true)) {
					throw new \LogicException(
						"Explicit index '{$legacy_index_name}' conflicts " .
							"with a legacy foreign key index in table '{$table_name}'."
					);
				}

				$foreign_keys[] = "ADD CONSTRAINT `{$constraint_name}` FOREIGN KEY (`{$field_name}`) REFERENCES `{$ref_table}` (`{$ref_column}`) ON DELETE NO ACTION ON UPDATE NO ACTION";
				$keys[] = "ADD KEY `{$legacy_index_name}` (`{$field_name}`)";
			}

			// Add field to SQL array
			$sql_fields[] = $sql_field;
		}

		// Build CREATE TABLE sentence
		$sql = "CREATE TABLE `{$table_name}` (\n  ";
		$sql .= implode(",\n  ", $sql_fields);

		// Add primary key
		if (!empty($primary_key)) {
			$sql .= ",\n  PRIMARY KEY (" . implode(', ', $primary_key) . ')';
		}

		// Add explicit indexes
		foreach ($schema['table_indexes'] as $index) {
			$type = $index['unique'] ? 'UNIQUE KEY' : 'KEY';
			$columns = implode('`, `', $index['columns']);

			$sql .= ",\n  {$type} `{$index['name']}` USING BTREE (`{$columns}`)";
		}

		$sql .= "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE={$table_collation}";

		if ($schema['table_comment'] !== '') {
			$sql .=
				' COMMENT=' .
				OSqlComment::quote(
					$schema['table_comment'],
					OSqlComment::TABLE_MAX_LENGTH,
					"table '{$table_name}'"
				);
		}

		$sql .= ';';

		// Add explicit foreign key definitions
		foreach ($schema['table_foreign_keys'] as $foreign_key) {
			$columns = implode('`, `', $foreign_key['columns']);

			$referenced_columns = implode('`, `', $foreign_key['referenced_columns']);

			$foreign_keys[] =
				"ADD CONSTRAINT `{$foreign_key['name']}` " .
				"FOREIGN KEY (`{$columns}`) " .
				"REFERENCES `{$foreign_key['referenced_table']}` " .
				"(`{$referenced_columns}`) " .
				"ON DELETE {$foreign_key['on_delete']} " .
				"ON UPDATE {$foreign_key['on_update']}";
		}

		// Add foreign keys
		if (!empty($foreign_keys) || !empty($keys)) {
			$sql .= "\n\nALTER TABLE `{$table_name}`\n  ";
			$sql .= implode(",\n  ", array_merge($keys, $foreign_keys)) . ';';
		}

		return $sql;
	}

	/**
	 * Check whether a field uses the dynamic CURRENT_TIMESTAMP default.
	 *
	 * @param string $field_type ORM field type.
	 * @param mixed $default Default value.
	 *
	 * @return bool Whether the default represents CURRENT_TIMESTAMP.
	 */
	private static function isCurrentTimestampDefault(string $field_type, mixed $default): bool {
		return $field_type === OField::DATETIME && $default === OField::CURRENT_TIMESTAMP;
	}
}

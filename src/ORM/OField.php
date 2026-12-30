<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use Attribute;
use Osumi\OsumiFramework\ORM\OTimestampPrecision;

#[Attribute(Attribute::TARGET_PROPERTY)]
class OField {
	// Field types
	public const TINYINT = 'TINYINT';
	public const SMALLINT = 'SMALLINT';
	public const MEDIUMINT = 'MEDIUMINT';
	public const INT = 'INT';
	public const BIGINT = 'BIGINT';
	public const CHAR = 'CHAR';
	public const VARCHAR = 'VARCHAR';
	public const TINYTEXT = 'TINYTEXT';
	public const MEDIUMTEXT = 'MEDIUMTEXT';
	public const LONGTEXT = 'LONGTEXT';
	public const JSON = 'JSON';
	public const FLOAT = 'FLOAT';
	public const DOUBLE = 'DOUBLE';
	public const BOOL = 'BOOL';
	public const DATE = 'DATE';
	public const DATETIME = 'DATETIME';
	public const DECIMAL = 'DECIMAL';

	/**
	 * @deprecated Use OField::INT instead.
	 */
	public const NUMBER = 'NUMBER';

	/**
	 * @deprecated Use OField::VARCHAR instead.
	 */
	public const TEXT = 'TEXT';

	public const CURRENT_TIMESTAMP = '__OFW_CURRENT_TIMESTAMP__';

	// Generated column storage modes
	public const VIRTUAL = 'VIRTUAL';
	public const STORED = 'STORED';

	public const DECIMAL_DEFAULT_PRECISION = 10;
	public const DECIMAL_DEFAULT_SCALE = 2;
	public const DECIMAL_MAX_PRECISION = 65;
	public const DECIMAL_MAX_SCALE = 30;

	public ?string $type;
	public bool $nullable;
	public mixed $default;
	public int $max;
	public string $comment;
	public bool $visible;
	public string $ref;
	public ?int $precision;
	public ?int $scale;
	public ?int $timestamp_precision;
	public bool $unsigned;
	public bool $database_managed = false;
	public ?string $generated = null;
	public ?string $collation;

	/**
	 * Determine whether a field type supports UNSIGNED.
	 *
	 * @param string $field_type ORM field type.
	 *
	 * @return bool Whether the type supports UNSIGNED.
	 */
	public static function supportsUnsigned(string $field_type): bool {
		return OIntegerType::supportsUnsigned($field_type) ||
			OFloatType::isFloatingPoint($field_type) ||
			$field_type === self::DECIMAL;
	}

	/**
	 * OField constructor.
	 *
	 * @param string|null $type Field type.
	 * @param bool $nullable Indicates whether the field can be null. Default is true.
	 * @param mixed $default Default value applied to new records when the field is
	 *                       null. Also used when generating the SQL column definition.
	 *                       Defaults to null.
	 * @param int $max Maximum field size. For CHAR and VARCHAR, this is the
	 *                 maximum number of Unicode code points. For legacy TEXT,
	 *                 the existing byte-based validation is preserved.
	 *                 TINYTEXT, MEDIUMTEXT, LONGTEXT and JSON use their
	 *                 intrinsic byte limits independently of this parameter.
	 *                 Default is 50.
	 * @param string $comment Field comment. Default is empty string.
	 * @param bool $visible Indicates whether the field is visible when serializing.
	 *                      Defaults to true.
	 * @param string $ref Reference to another table and field. Default is empty string.
	 * @param int|null $precision Total number of digits for DECIMAL fields. When null,
	 *                            DECIMAL fields use the framework default precision.
	 * @param int|null $scale Number of fractional digits for DECIMAL fields. When null,
	 *                        DECIMAL fields use the framework default scale.
	 * @param int|null $timestamp_precision Fractional-second precision for DATETIME
	 *                                     fields. Null uses second precision.
	 * @param bool $unsigned Whether the numeric field is unsigned.
	 * @param bool $database_managed Whether the field is managed by the database
	 *                               and excluded from ORM writes.
	 * @param string|null $generated Generated column storage mode. Supported values
	 *                               are OField::VIRTUAL and OField::STORED.
	 *                               A non-null value implies database management.
	 * @param string|null $collation Explicit column collation.
	 *                               Null uses the table collation.
	 *
	 * @throws \InvalidArgumentException If the timestamp precision, generated
	 *                                   column mode or database-managed field
	 *                                   definition is invalid.
	 */
	public function __construct(
		?string $type = null,
		bool $nullable = true,
		mixed $default = null,
		int $max = 50,
		string $comment = '',
		bool $visible = true,
		string $ref = '',
		?int $precision = null,
		?int $scale = null,
		?int $timestamp_precision = null,
		bool $unsigned = false,
		bool $database_managed = false,
		?string $generated = null,
		?string $collation = null
	) {
		OSqlCollation::assertValid($collation);
		if ($timestamp_precision !== null) {
			if ($type !== self::DATETIME) {
				throw new \InvalidArgumentException(
					'Timestamp precision can only be defined for OField::DATETIME.'
				);
			}

			OTimestampPrecision::assertValid($timestamp_precision);
		}

		if ($generated !== null && !in_array($generated, [self::VIRTUAL, self::STORED], true)) {
			throw new \InvalidArgumentException(
				'Generated column mode must be OField::VIRTUAL or OField::STORED.'
			);
		}

		$database_managed = $database_managed || $generated !== null;

		if ($database_managed && $default !== null) {
			throw new \InvalidArgumentException('A database-managed field cannot define an ORM default.');
		}

		if ($generated !== null && $ref !== '') {
			throw new \InvalidArgumentException(
				'A generated field cannot define a foreign key reference.'
			);
		}

		$this->type = $type;
		$this->nullable = $nullable;
		$this->default = $default;
		$this->max = $max;
		$this->comment = $comment;
		$this->visible = $visible;
		$this->ref = $ref;
		$this->precision = $precision;
		$this->scale = $scale;
		$this->timestamp_precision = $timestamp_precision;
		$this->unsigned = $unsigned;
		$this->database_managed = $database_managed;
		$this->generated = $generated;
		$this->collation = $collation;
	}
}

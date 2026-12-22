<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampPrecisionModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class OTimestampPrecisionAttributesTest extends TestCase {
	/**
	 * Verify compatibility with existing automatic timestamp declarations.
	 *
	 * @param class-string<OCreatedAt|OUpdatedAt|ODeletedAt> $attribute_class
	 *        Automatic timestamp attribute class.
	 *
	 * @return void
	 */
	#[DataProvider('automaticAttributeProvider')]
	public function testLegacyTimestampConstructor(
		string $attribute_class
	): void {
		$attribute = new $attribute_class();

		self::assertSame('', $attribute->comment);
		self::assertNull($attribute->timestamp_precision);

		$attribute = new $attribute_class('Column comment.');

		self::assertSame(
			'Column comment.',
			$attribute->comment
		);

		self::assertNull(
			$attribute->timestamp_precision
		);
	}

	/**
	 * Provide all automatic timestamp attribute classes.
	 *
	 * @return array<string, array{
	 *     class-string<OCreatedAt|OUpdatedAt|ODeletedAt>
	 * }> Attribute classes.
	 */
	public static function automaticAttributeProvider(): array {
		return [
			'created at' => [OCreatedAt::class],
			'updated at' => [OUpdatedAt::class],
			'deleted at' => [ODeletedAt::class]
		];
	}

	/**
	 * Verify that automatic timestamp attributes accept all valid precisions.
	 *
	 * @param class-string<OCreatedAt|OUpdatedAt|ODeletedAt> $attribute_class
	 *        Automatic timestamp attribute class.
	 *
	 * @return void
	 */
	#[DataProvider('automaticAttributeProvider')]
	public function testAutomaticTimestampAcceptsValidPrecisions(
		string $attribute_class
	): void {
		for ($precision = 0; $precision <= 6; $precision++) {
			$attribute = new $attribute_class(
				comment: 'Column comment.',
				timestamp_precision: $precision
			);

			self::assertSame(
				$precision,
				$attribute->timestamp_precision
			);

			self::assertSame(
				'Column comment.',
				$attribute->comment
			);
		}
	}

	/**
	 * Verify that automatic timestamp attributes reject invalid precisions.
	 *
	 * @param class-string<OCreatedAt|OUpdatedAt|ODeletedAt> $attribute_class
	 *        Automatic timestamp attribute class.
	 * @param int $precision Invalid precision.
	 *
	 * @return void
	 */
	#[DataProvider('invalidAutomaticPrecisionProvider')]
	public function testAutomaticTimestampRejectsInvalidPrecision(
		string $attribute_class,
		int $precision
	): void {
		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Timestamp precision must be between 0 and 6.'
		);

		new $attribute_class(
			timestamp_precision: $precision
		);
	}

	/**
	 * Provide invalid precision combinations for automatic timestamp attributes.
	 *
	 * @return array<string, array{
	 *     class-string<OCreatedAt|OUpdatedAt|ODeletedAt>,
	 *     int
	 * }> Invalid combinations.
	 */
	public static function invalidAutomaticPrecisionProvider(): array {
		return [
			'created at negative' => [
				OCreatedAt::class,
				-1
			],
			'created at above maximum' => [
				OCreatedAt::class,
				7
			],
			'updated at negative' => [
				OUpdatedAt::class,
				-1
			],
			'updated at above maximum' => [
				OUpdatedAt::class,
				7
			],
			'deleted at negative' => [
				ODeletedAt::class,
				-1
			],
			'deleted at above maximum' => [
				ODeletedAt::class,
				7
			]
		];
	}

	/**
	 * Verify that ordinary DATETIME fields have no explicit precision by default.
	 *
	 * @return void
	 */
	public function testDatetimeHasNoExplicitPrecisionByDefault(): void {
		$field = new OField(
			type: OField::DATETIME
		);

		self::assertNull(
			$field->timestamp_precision
		);

		self::assertNull($field->precision);
		self::assertNull($field->scale);
	}

	/**
	 * Verify that DATETIME fields accept all supported timestamp precisions.
	 *
	 * @return void
	 */
	public function testDatetimeAcceptsValidPrecisions(): void {
		for ($precision = 0; $precision <= 6; $precision++) {
			$field = new OField(
				type: OField::DATETIME,
				timestamp_precision: $precision
			);

			self::assertSame(
				$precision,
				$field->timestamp_precision
			);

			self::assertNull($field->precision);
			self::assertNull($field->scale);
		}
	}

	/**
	 * Verify that DATETIME fields reject unsupported timestamp precisions.
	 *
	 * @param int $precision Invalid precision.
	 *
	 * @return void
	 */
	#[DataProvider('invalidPrecisionProvider')]
	public function testDatetimeRejectsInvalidPrecision(
		int $precision
	): void {
		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Timestamp precision must be between 0 and 6.'
		);

		new OField(
			type: OField::DATETIME,
			timestamp_precision: $precision
		);
	}

	/**
	 * Provide invalid timestamp precisions.
	 *
	 * @return array<string, array{int}> Invalid precisions.
	 */
	public static function invalidPrecisionProvider(): array {
		return [
			'negative' => [-1],
			'above maximum' => [7]
		];
	}

	/**
	 * Verify that timestamp precision cannot be used with other field types.
	 *
	 * @param string|null $type Unsupported field type.
	 *
	 * @return void
	 */
	#[DataProvider('unsupportedFieldTypeProvider')]
	public function testOtherFieldTypesRejectTimestampPrecision(
		?string $type
	): void {
		$this->expectException(
			InvalidArgumentException::class
		);

		$this->expectExceptionMessage(
			'Timestamp precision can only be defined for OField::DATETIME.'
		);

		new OField(
			type: $type,
			timestamp_precision: 3
		);
	}

	/**
	 * Provide field types that do not support timestamp precision.
	 *
	 * @return array<string, array{string|null}> Unsupported types.
	 */
	public static function unsupportedFieldTypeProvider(): array {
		return [
			'inferred type' => [null],
			'number' => [OField::NUMBER],
			'bigint' => [OField::BIGINT],
			'text' => [OField::TEXT],
			'longtext' => [OField::LONGTEXT],
			'float' => [OField::FLOAT],
			'boolean' => [OField::BOOL],
			'date' => [OField::DATE],
			'decimal' => [OField::DECIMAL]
		];
	}

	/**
	 * Verify that existing DECIMAL precision and scale remain independent.
	 *
	 * @return void
	 */
	public function testDecimalPrecisionAndScaleRemainUnchanged(): void {
		$field = new OField(
			type: OField::DECIMAL,
			precision: 12,
			scale: 4
		);

		self::assertSame(12, $field->precision);
		self::assertSame(4, $field->scale);
		self::assertNull($field->timestamp_precision);
	}

	/**
	 * Verify that model timestamp precision declarations can be instantiated
	 * and inspected through reflection.
	 *
	 * @return void
	 */
	public function testModelTimestampPrecisionAttributes(): void {
		$model = new TimestampPrecisionModel();

		$expected = [
			'created_at' => [
				OCreatedAt::class,
				3
			],
			'updated_at' => [
				OUpdatedAt::class,
				null
			],
			'deleted_at' => [
				ODeletedAt::class,
				0
			],
			'processed_at' => [
				OField::class,
				6
			],
			'legacy_at' => [
				OField::class,
				null
			]
		];

		foreach (
			$expected as $property_name => [
				$attribute_class,
				$precision
			]
		) {
			$property = new ReflectionProperty(
				$model,
				$property_name
			);

			$attributes = $property->getAttributes(
				$attribute_class
			);

			self::assertCount(1, $attributes);

			$attribute = $attributes[0]->newInstance();

			self::assertSame(
				$precision,
				$attribute->timestamp_precision,
				"Unexpected precision for property '{$property_name}'."
			);
		}
	}
}
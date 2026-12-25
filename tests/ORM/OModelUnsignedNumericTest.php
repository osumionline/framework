<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use ReflectionMethod;
use UnexpectedValueException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelUnsignedNumericTest extends TestCase {
	public function testSchemaAndSql(): void {
		$model = new UnsignedNumericContractModel();

		$fields = $model->getModel()['fields'];

		self::assertTrue($fields['single_value']['unsigned']);

		self::assertTrue($fields['double_value']['unsigned']);

		self::assertTrue($fields['decimal_value']['unsigned']);

		self::assertTrue($fields['inferred']['unsigned']);

		self::assertSame(OField::FLOAT, $fields['inferred']['type']);

		self::assertSame(12.5, $fields['single_value']['default']);

		self::assertSame(1.2345678901234567, $fields['double_value']['default']);

		self::assertSame('12345678901234567890.1234', $fields['decimal_value']['default']);

		$sql = $model->toSQL();

		self::assertStringContainsString('`single_value` FLOAT UNSIGNED DEFAULT 12.5', $sql);

		self::assertStringContainsString(
			'`double_value` DOUBLE UNSIGNED DEFAULT 1.2345678901234567',
			$sql
		);

		self::assertStringContainsString(
			'`decimal_value` DECIMAL(24,4) UNSIGNED DEFAULT 12345678901234567890.1234',
			$sql
		);

		self::assertStringContainsString('`inferred` FLOAT UNSIGNED', $sql);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     int|float|string,
	 *     float|string
	 * }>
	 */
	public static function validValueProvider(): array {
		return [
			'FLOAT zero' => ['single_value', 0, 0.0],
			'FLOAT negative zero' => ['single_value', -0.0, 0.0],
			'FLOAT positive' => ['single_value', '12.5', 12.5],
			'FLOAT exponent' => ['single_value', '1.25e2', 125.0],
			'FLOAT maximum' => ['single_value', 3.4028234663852886e38, 3.4028234663852886e38],
			'DOUBLE zero' => ['double_value', '0', 0.0],
			'DOUBLE negative zero' => ['double_value', '-0.0', 0.0],
			'DOUBLE precision' => ['double_value', '1.2345678901234567', 1.2345678901234567],
			'DOUBLE maximum' => ['double_value', PHP_FLOAT_MAX, PHP_FLOAT_MAX],
			'DOUBLE small value' => ['double_value', '1e-300', 1.0e-300],
			'DECIMAL zero' => ['decimal_value', '0', '0.0000'],
			'DECIMAL negative zero' => ['decimal_value', '-0.0000', '0.0000'],
			'DECIMAL leading zeros' => ['decimal_value', '+000012.5', '12.5000'],
			'DECIMAL comma' => ['decimal_value', '12,5', '12.5000'],
			'DECIMAL minimum positive' => ['decimal_value', '0.0001', '0.0001'],
			'DECIMAL maximum' => [
				'decimal_value',
				'99999999999999999999.9999',
				'99999999999999999999.9999'
			],
			'inferred FLOAT' => ['inferred', '2.5', 2.5]
		];
	}

	#[DataProvider('validValueProvider')]
	public function testValidValues(
		string $field,
		int|float|string $value,
		float|string $expected
	): void {
		$model = UnsignedNumericContractModel::create([
			$field => $value
		]);

		self::assertSame($expected, $model->$field);

		$persisted = UnsignedNumericContractModel::from([
			'id' => 1,
			$field => $value
		]);

		self::assertSame($expected, $persisted->$field);

		self::assertSame(
			[$field => $expected],
			self::normalizeConditions([
				$field => $value
			])
		);

		$model->validateForTest();

		self::assertSame($expected, $model->$field);
	}

	/**
	 * @return array<string, array{string, mixed}>
	 */
	public static function invalidValueProvider(): array {
		return [
			'FLOAT negative integer' => ['single_value', -1],
			'FLOAT negative float' => ['single_value', -12.5],
			'FLOAT negative exponent' => ['single_value', '-1.25e2'],
			'FLOAT overflow' => ['single_value', 1.0e39],
			'FLOAT underflow' => ['single_value', 1.0e-50],
			'FLOAT infinity' => ['single_value', INF],
			'FLOAT boolean' => ['single_value', true],
			'DOUBLE negative float' => ['double_value', -12.5],
			'DOUBLE negative string' => ['double_value', '-12.5'],
			'DOUBLE negative exponent' => ['double_value', '-1e-300'],
			'DOUBLE infinity' => ['double_value', INF],
			'DOUBLE NaN' => ['double_value', NAN],
			'DOUBLE underflow' => ['double_value', '1e-999'],
			'DECIMAL negative' => ['decimal_value', '-12.5000'],
			'DECIMAL negative fraction' => ['decimal_value', '-0.0001'],
			'DECIMAL negative comma' => ['decimal_value', '-0,0001'],
			'DECIMAL excessive precision' => ['decimal_value', '100000000000000000000.0000'],
			'DECIMAL excessive scale' => ['decimal_value', '0.00001'],
			'DECIMAL floating-point value' => ['decimal_value', 12.5],
			'DECIMAL integer value' => ['decimal_value', 12],
			'DECIMAL exponent' => ['decimal_value', '1e3'],
			'inferred negative FLOAT' => ['inferred', -1.0]
		];
	}

	#[DataProvider('invalidValueProvider')]
	public function testRejectsInvalidValues(string $field, mixed $value): void {
		$operations = [
			static fn() => UnsignedNumericContractModel::create([
				$field => $value
			]),
			static fn() => UnsignedNumericContractModel::from([
				'id' => 1,
				$field => $value
			]),
			static fn() => self::normalizeConditions([
				$field => $value
			])
		];

		foreach ($operations as $operation) {
			try {
				$operation();

				self::fail('Invalid unsigned numeric value was accepted.');
			} catch (UnexpectedValueException $exception) {
				self::assertStringContainsString($field, $exception->getMessage());
			}
		}
	}

	/**
	 * @return array<string, array{string, float|string}>
	 */
	public static function invalidAssignmentProvider(): array {
		return [
			'FLOAT negative' => ['single_value', -1.0],
			'FLOAT overflow' => ['single_value', 1.0e39],
			'DOUBLE negative' => ['double_value', -1.0],
			'DOUBLE infinity' => ['double_value', INF],
			'DECIMAL negative' => ['decimal_value', '-1.0000'],
			'DECIMAL negative fraction' => ['decimal_value', '-0.0001'],
			'DECIMAL invalid scale' => ['decimal_value', '1.00001']
		];
	}

	#[DataProvider('invalidAssignmentProvider')]
	public function testRejectsInvalidDirectAssignments(string $field, float|string $value): void {
		$models = [
			UnsignedNumericContractModel::create(),
			UnsignedNumericContractModel::from([
				'id' => 1
			])
		];

		foreach ($models as $model) {
			$model->$field = $value;

			try {
				$model->validateForTest();

				self::fail('Invalid unsigned assignment was accepted.');
			} catch (UnexpectedValueException $exception) {
				self::assertStringContainsString($field, $exception->getMessage());
			}
		}
	}

	public function testDecimalDirectAssignmentNormalization(): void {
		$model = UnsignedNumericContractModel::create();

		$model->decimal_value = '000012,5';

		$model->validateForTest();

		self::assertSame('12.5000', $model->decimal_value);

		$model->decimal_value = '-0.0000';

		$model->validateForTest();

		self::assertSame('0.0000', $model->decimal_value);
	}

	public function testNegativeZeroIsCanonicalized(): void {
		$model = UnsignedNumericContractModel::create([
			'single_value' => -0.0,
			'double_value' => '-0.0'
		]);

		self::assertSame(INF, fdiv(1.0, $model->single_value));

		self::assertSame(INF, fdiv(1.0, $model->double_value));
	}

	public function testNullableFields(): void {
		$model = UnsignedNumericContractModel::from([
			'id' => 1,
			'single_value' => null,
			'double_value' => null,
			'decimal_value' => null
		]);

		$model->validateForTest();

		self::assertNull($model->single_value);
		self::assertNull($model->double_value);
		self::assertNull($model->decimal_value);

		self::assertSame(
			[
				'single_value' => null,
				'double_value' => null,
				'decimal_value' => null
			],
			self::normalizeConditions([
				'single_value' => null,
				'double_value' => null,
				'decimal_value' => null
			])
		);
	}

	public function testRejectsNegativeFloatDefault(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->expectExceptionMessage('must be non-negative');

		new InvalidUnsignedFloatDefaultContractModel();
	}

	public function testRejectsNegativeDoubleDefault(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->expectExceptionMessage('must be non-negative');

		new InvalidUnsignedDoubleDefaultContractModel();
	}

	public function testRejectsNegativeDecimalDefault(): void {
		$this->expectException(UnexpectedValueException::class);

		$this->expectExceptionMessage('must be non-negative');

		new InvalidUnsignedDecimalDefaultContractModel();
	}

	public function testUnsignedDoublePrimaryKey(): void {
		$model = UnsignedDoublePrimaryKeyContractModel::from([
			'id' => '1.25'
		]);

		self::assertSame(1.25, $model->id);

		self::assertStringContainsString('`id` DOUBLE UNSIGNED NOT NULL', $model->toSQL());

		$model->id = -1.25;

		$this->expectException(UnexpectedValueException::class);

		$model->delete();
	}

	public function testRejectsAutoIncrementDouble(): void {
		$this->expectException(\Exception::class);

		$this->expectExceptionMessage('must use an integer ORM field type');

		new InvalidUnsignedAutoIncrementContractModel();
	}

	/**
	 * @param array<string, mixed> $conditions
	 *
	 * @return array<string, string|int|float|bool|null>
	 */
	private static function normalizeConditions(array $conditions): array {
		$method = new ReflectionMethod(UnsignedNumericContractModel::class, 'normalizeConditions');

		return $method->invoke(null, $conditions);
	}
}

abstract class UnsignedNumericDefinitionContractModel extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

final class UnsignedNumericContractModel extends UnsignedNumericDefinitionContractModel {
	#[OField(unsigned: true)]
	public ?float $inferred = null;

	#[OField(type: OField::FLOAT, default: 12.5, unsigned: true)]
	public ?float $single_value = null;

	#[OField(type: OField::DOUBLE, default: 1.2345678901234567, unsigned: true)]
	public ?float $double_value = null;

	#[OField(
		type: OField::DECIMAL,
		default: '12345678901234567890.1234',
		precision: 24,
		scale: 4,
		unsigned: true
	)]
	public ?string $decimal_value = null;

	public function validateForTest(): void {
		$this->validate();
	}
}

final class InvalidUnsignedFloatDefaultContractModel extends
	UnsignedNumericDefinitionContractModel {
	#[OField(type: OField::FLOAT, default: -1.0, unsigned: true)]
	public ?float $value = null;
}

final class InvalidUnsignedDoubleDefaultContractModel extends
	UnsignedNumericDefinitionContractModel {
	#[OField(type: OField::DOUBLE, default: '-1.25', unsigned: true)]
	public ?float $value = null;
}

final class InvalidUnsignedDecimalDefaultContractModel extends
	UnsignedNumericDefinitionContractModel {
	#[OField(type: OField::DECIMAL, default: '-0.0001', precision: 24, scale: 4, unsigned: true)]
	public ?string $value = null;
}

final class UnsignedDoublePrimaryKeyContractModel extends OModel {
	#[OPK(type: OField::DOUBLE, incr: false, unsigned: true)]
	public ?float $id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

final class InvalidUnsignedAutoIncrementContractModel extends OModel {
	#[OPK(type: OField::DOUBLE, unsigned: true)]
	public ?float $id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use PDO;
use ReflectionMethod;
use UnexpectedValueException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelFloatingPointTest extends TestCase {
	public function testSchemaAndSql(): void {
		$model = new FloatingPointContractModel();

		$fields = $model->getModel()['fields'];

		self::assertSame(OField::FLOAT, $fields['inferred']['type']);

		self::assertSame(OField::FLOAT, $fields['single_value']['type']);

		self::assertSame(OField::DOUBLE, $fields['double_value']['type']);

		self::assertSame(12.5, $fields['single_value']['default']);

		self::assertSame(1.2345678901234567, $fields['double_value']['default']);

		$sql = $model->toSQL();

		self::assertStringContainsString('`inferred` FLOAT', $sql);

		self::assertStringContainsString('`single_value` FLOAT DEFAULT 12.5', $sql);

		self::assertStringContainsString('`double_value` DOUBLE DEFAULT 1.2345678901234567', $sql);
	}

	/**
	 * @return array<string, array{
	 *     string,
	 *     int|float|string,
	 *     float
	 * }>
	 */
	public static function validValueProvider(): array {
		return [
			'FLOAT zero' => ['single_value', 0, 0.0],
			'FLOAT integer' => ['single_value', 42, 42.0],
			'FLOAT numeric string' => ['single_value', '12.5', 12.5],
			'FLOAT negative' => ['single_value', -12.5, -12.5],
			'FLOAT exponent' => ['single_value', '1.25e2', 125.0],
			'FLOAT large value' => ['single_value', 1.0e20, 1.0e20],
			'FLOAT maximum' => ['single_value', 3.4028234663852886e38, 3.4028234663852886e38],
			'FLOAT minimum' => ['single_value', -3.4028234663852886e38, -3.4028234663852886e38],
			'FLOAT small value' => ['single_value', 1.0e-30, 1.0e-30],
			'DOUBLE zero' => ['double_value', '0', 0.0],
			'DOUBLE integer' => ['double_value', 42, 42.0],
			'DOUBLE precision' => ['double_value', '1.2345678901234567', 1.2345678901234567],
			'DOUBLE large value' => ['double_value', 1.0e100, 1.0e100],
			'DOUBLE small value' => ['double_value', 1.0e-300, 1.0e-300],
			'DOUBLE maximum' => ['double_value', PHP_FLOAT_MAX, PHP_FLOAT_MAX],
			'DOUBLE minimum' => ['double_value', -PHP_FLOAT_MAX, -PHP_FLOAT_MAX]
		];
	}

	#[DataProvider('validValueProvider')]
	public function testValidValues(string $field, int|float|string $value, float $expected): void {
		$model = FloatingPointContractModel::create([
			$field => $value
		]);

		self::assertSame($expected, $model->$field);

		$persisted = FloatingPointContractModel::from([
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
		$cases = [];

		foreach (['single_value', 'double_value'] as $field) {
			foreach (
				[
					'positive infinity' => INF,
					'negative infinity' => -INF,
					'NaN' => NAN,
					'boolean true' => true,
					'boolean false' => false,
					'empty string' => '',
					'invalid text' => 'invalid',
					'partial number' => '12abc',
					'array' => [],
					'overflow string' => '1e999',
					'underflow string' => '1e-999'
				]
				as $name => $value
			) {
				$cases["{$field} {$name}"] = [$field, $value];
			}
		}

		$cases['FLOAT positive overflow'] = ['single_value', 1.0e39];

		$cases['FLOAT negative overflow'] = ['single_value', -1.0e39];

		$cases['FLOAT positive underflow'] = ['single_value', 1.0e-50];

		$cases['FLOAT negative underflow'] = ['single_value', -1.0e-50];

		return $cases;
	}

	#[DataProvider('invalidValueProvider')]
	public function testRejectsInvalidValues(string $field, mixed $value): void {
		$operations = [
			static fn() => FloatingPointContractModel::create([
				$field => $value
			]),

			static fn() => FloatingPointContractModel::from([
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

				self::fail('Invalid floating-point value was accepted.');
			} catch (UnexpectedValueException $exception) {
				self::assertStringContainsString($field, $exception->getMessage());
			}
		}
	}

	/**
	 * @return array<string, array{string, float}>
	 */
	public static function invalidAssignmentProvider(): array {
		return [
			'FLOAT overflow' => ['single_value', 1.0e39],
			'FLOAT underflow' => ['single_value', 1.0e-50],
			'FLOAT infinity' => ['single_value', INF],
			'DOUBLE infinity' => ['double_value', INF],
			'DOUBLE NaN' => ['double_value', NAN]
		];
	}

	#[DataProvider('invalidAssignmentProvider')]
	public function testRejectsInvalidDirectAssignments(string $field, float $value): void {
		$models = [
			FloatingPointContractModel::create(),
			FloatingPointContractModel::from([
				'id' => 1
			])
		];

		foreach ($models as $model) {
			$model->$field = $value;

			try {
				$model->validateForTest();

				self::fail('Invalid direct assignment was accepted.');
			} catch (UnexpectedValueException $exception) {
				self::assertStringContainsString($field, $exception->getMessage());
			}
		}
	}

	public function testNullValuesArePreserved(): void {
		$model = FloatingPointContractModel::create([
			'single_value' => null,
			'double_value' => null
		]);

		self::assertNull($model->single_value);
		self::assertNull($model->double_value);

		self::assertSame(
			[
				'single_value' => null,
				'double_value' => null
			],
			self::normalizeConditions([
				'single_value' => null,
				'double_value' => null
			])
		);
	}

	public function testDoubleFormatting(): void {
		$model = FloatingPointContractModel::create([
			'single_value' => 1234.5,
			'double_value' => 1234.5
		]);

		self::assertSame('1.234,50', $model->get('single_value', 2, ',', '.'));

		self::assertSame('1.234,50', $model->get('double_value', 2, ',', '.'));
	}

	public function testSqlPrecisionIsIndependentOfPhpPrecision(): void {
		$previous_precision = ini_get('precision');

		self::assertIsString($previous_precision);

		ini_set('precision', '6');

		try {
			$model = new FloatingPointContractModel();

			self::assertStringContainsString(
				'`double_value` DOUBLE DEFAULT 1.2345678901234567',
				$model->toSQL()
			);

			$statement = new SqlContractStatement();

			$value = 1.2345678901234567;

			self::assertTrue(
				ExampleModel::executeStatementForTest($statement, [
					':value' => $value,
					':maximum' => PHP_FLOAT_MAX
				])
			);

			self::assertSame('1.2345678901234567', $statement->bound[':value']);

			self::assertSame(PDO::PARAM_STR, $statement->bound_types[':value']);

			self::assertIsString($statement->bound[':maximum']);

			self::assertSame(PHP_FLOAT_MAX, (float) $statement->bound[':maximum']);

			self::assertSame(PDO::PARAM_STR, $statement->bound_types[':maximum']);
		} finally {
			ini_set('precision', $previous_precision);
		}
	}

	public function testRejectsInvalidFloatDefault(): void {
		$this->expectException(UnexpectedValueException::class);

		new InvalidFloatDefaultContractModel();
	}

	public function testRejectsInvalidDoubleDefault(): void {
		$this->expectException(UnexpectedValueException::class);

		new InvalidDoubleDefaultContractModel();
	}

	public function testRejectsInvalidDoublePropertyType(): void {
		$this->expectException(\Exception::class);

		$this->expectExceptionMessage('does not match the expected type');

		new InvalidDoublePropertyContractModel();
	}

	public function testRejectsInvalidPrimaryKeyForDeletion(): void {
		$model = DoublePrimaryKeyContractModel::from([
			'id' => 1.25
		]);

		$model->id = INF;

		$this->expectException(UnexpectedValueException::class);

		$model->delete();
	}

	/**
	 * @param array<string, mixed> $conditions
	 *
	 * @return array<string, float|null>
	 */
	private static function normalizeConditions(array $conditions): array {
		$method = new ReflectionMethod(FloatingPointContractModel::class, 'normalizeConditions');

		return $method->invoke(null, $conditions);
	}
}

/**
 * Common model definition for floating-point tests.
 */
abstract class FloatingPointDefinitionContractModel extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

final class FloatingPointContractModel extends FloatingPointDefinitionContractModel {
	#[OField]
	public ?float $inferred = null;

	#[OField(type: OField::FLOAT, default: 12.5)]
	public ?float $single_value = null;

	#[OField(type: OField::DOUBLE, default: 1.2345678901234567)]
	public ?float $double_value = null;

	public function validateForTest(): void {
		$this->validate();
	}
}

final class InvalidFloatDefaultContractModel extends FloatingPointDefinitionContractModel {
	#[OField(type: OField::FLOAT, default: 1.0e39)]
	public ?float $value = null;
}

final class InvalidDoubleDefaultContractModel extends FloatingPointDefinitionContractModel {
	#[OField(type: OField::DOUBLE, default: INF)]
	public ?float $value = null;
}

final class InvalidDoublePropertyContractModel extends FloatingPointDefinitionContractModel {
	#[OField(type: OField::DOUBLE)]
	public ?string $value = null;
}

final class DoublePrimaryKeyContractModel extends OModel {
	#[OPK(type: OField::DOUBLE, incr: false)]
	public ?float $id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

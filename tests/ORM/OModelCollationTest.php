<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OSqlCollation;
use Osumi\OsumiFramework\ORM\OTable;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

abstract class CollationTimestampRecord extends OModel {
	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

abstract class CollationNumericKeyRecord extends CollationTimestampRecord {
	#[OPK]
	public ?int $id = null;
}

abstract class CollationTextRecord extends CollationTimestampRecord {
	#[OPK(type: OField::CHAR, incr: false, max: 8, collation: 'utf8mb4_unicode_ci')]
	public ?string $tenant_id = null;

	#[OPK(type: OField::VARCHAR, incr: false, max: 16)]
	public ?string $code = null;

	#[OField(type: OField::CHAR, max: 8)]
	public ?string $fixed_text = null;

	#[OField(type: OField::VARCHAR, max: 64, collation: 'utf8mb4_unicode_ci')]
	public ?string $label = null;

	#[OField(max: 32, collation: 'utf8mb4_general_ci')]
	public ?string $inferred_text = null;

	#[OField(type: OField::TINYTEXT)]
	public ?string $tiny_text = null;

	#[OField(type: OField::MEDIUMTEXT, collation: 'utf8mb4_unicode_ci')]
	public ?string $medium_text = null;

	#[OField(type: OField::LONGTEXT)]
	public ?string $long_text = null;

	#[OField(type: OField::TEXT, max: 32)]
	public ?string $legacy_text = null;

	#[OField(type: OField::JSON)]
	public ?string $payload = null;

	#[OField(type: OField::INT)]
	public ?int $amount = null;

	#[OField(type: OField::DATE)]
	public ?string $event_date = null;

	/**
	 * Expose normalized query construction for contract testing.
	 *
	 * @param array<string, mixed> $conditions Query conditions.
	 *
	 * @return array{
	 *     clause: string,
	 *     params: array<string, mixed>
	 * }
	 */
	public static function whereForTest(array $conditions): array {
		return static::buildWhereClause(static::normalizeConditions($conditions));
	}
}

final class DefaultCollationRecord extends CollationTextRecord {}

#[OTable(name: 'collation_contract_records', collation: 'utf8mb4_bin')]
class ExplicitCollationRecord extends CollationTextRecord {}

final class ChildCollationRecord extends ExplicitCollationRecord {}

#[OTable(collation: 'latin1_swedish_ci')]
final class InvalidTableCollationRecord extends CollationNumericKeyRecord {}

final class InvalidNumericCollationRecord extends CollationNumericKeyRecord {
	#[OField(type: OField::INT, collation: 'utf8mb4_bin')]
	public ?int $value = null;
}

final class InvalidInferredCollationRecord extends CollationNumericKeyRecord {
	#[OField(collation: 'utf8mb4_bin')]
	public ?int $value = null;
}

final class InvalidJsonCollationRecord extends CollationNumericKeyRecord {
	#[OField(type: OField::JSON, collation: 'utf8mb4_bin')]
	public ?string $value = null;
}

final class InvalidDateCollationRecord extends CollationNumericKeyRecord {
	#[OField(type: OField::DATE, collation: 'utf8mb4_bin')]
	public ?string $value = null;
}

final class InvalidPrimaryKeyCollationRecord extends CollationTimestampRecord {
	#[OPK(collation: 'utf8mb4_bin')]
	public ?int $id = null;
}

final class InvalidFieldCollationNameRecord extends CollationNumericKeyRecord {
	#[OField(type: OField::VARCHAR, collation: 'utf8mb4_bin;')]
	public ?string $value = null;
}

final class OModelCollationTest extends TestCase {
	/**
	 * @return array<string, array{string|null}>
	 */
	public static function validCollations(): array {
		return [
			'unspecified' => [null],
			'default' => ['utf8mb4_unicode_ci'],
			'binary' => ['utf8mb4_bin'],
			'general' => ['utf8mb4_general_ci'],
			'versioned' => ['utf8mb4_unicode_520_ci'],
			'syntactically valid' => ['utf8mb4_ofw_custom_ci']
		];
	}

	#[DataProvider('validCollations')]
	public function testValidCollationNames(?string $collation): void {
		OSqlCollation::assertValid($collation);

		self::assertSame($collation, new OTable(collation: $collation)->collation);

		self::assertSame(
			$collation,
			new OField(type: OField::VARCHAR, collation: $collation)->collation
		);

		self::assertSame(
			$collation,
			new OPK(type: OField::VARCHAR, incr: false, collation: $collation)->collation
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalidCollations(): array {
		return [
			'empty' => [''],
			'other charset' => ['latin1_swedish_ci'],
			'utf8mb3' => ['utf8mb3_general_ci'],
			'uppercase' => ['UTF8MB4_BIN'],
			'missing suffix' => ['utf8mb4_'],
			'leading space' => [' utf8mb4_bin'],
			'trailing space' => ['utf8mb4_bin '],
			'newline' => ["utf8mb4_bin\n"],
			'backtick' => ['`utf8mb4_bin`'],
			'quotes' => ["'utf8mb4_bin'"],
			'sql expression' => ['utf8mb4_bin NOT NULL'],
			'statement separator' => ['utf8mb4_bin;'],
			'sql comment' => ['utf8mb4_bin/*comment*/'],
			'null byte' => ["utf8mb4_bin\0"]
		];
	}

	#[DataProvider('invalidCollations')]
	public function testInvalidCollationNames(string $collation): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid utf8mb4 collation');

		OSqlCollation::assertValid($collation);
	}

	public function testDefaultCollationPreservesExistingSql(): void {
		$model = new DefaultCollationRecord();

		$schema = $model->getModel();

		self::assertNull($schema['table_collation']);

		self::assertNull($schema['fields']['code']['collation']);

		self::assertNull($schema['fields']['fixed_text']['collation']);

		$sql = $model->toSQL();

		self::assertStringContainsString(
			'`code` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL',
			$sql
		);

		self::assertStringContainsString('`fixed_text` CHAR(8) COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringContainsString('`legacy_text` VARCHAR(32) COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringEndsWith(
			'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;',
			$sql
		);
	}

	public function testDeclaredCollationsArePreservedInMetadata(): void {
		$model = new ExplicitCollationRecord();

		$schema = $model->getModel();

		self::assertSame('collation_contract_records', $schema['table_name']);

		self::assertSame('utf8mb4_bin', $schema['table_collation']);

		$fields = $schema['fields'];

		self::assertSame('utf8mb4_unicode_ci', $fields['tenant_id']['collation']);

		self::assertNull($fields['code']['collation']);
		self::assertNull($fields['fixed_text']['collation']);

		self::assertSame('utf8mb4_unicode_ci', $fields['label']['collation']);

		self::assertSame(OField::VARCHAR, $fields['inferred_text']['type']);

		self::assertSame('utf8mb4_general_ci', $fields['inferred_text']['collation']);

		self::assertSame('utf8mb4_unicode_ci', $fields['medium_text']['collation']);

		self::assertNull($fields['payload']['collation']);
		self::assertNull($fields['amount']['collation']);
		self::assertNull($fields['event_date']['collation']);
		self::assertNull($fields['created_at']['collation']);
		self::assertNull($fields['updated_at']['collation']);

		self::assertCount(2, $schema['primary_key']);

		self::assertContains('tenant_id', $schema['primary_key']);
		self::assertContains('code', $schema['primary_key']);

		self::assertFalse($fields['tenant_id']['auto_increment']);
		self::assertFalse($fields['code']['auto_increment']);

		self::assertSame($schema, new ExplicitCollationRecord()->getModel());
	}

	public function testExplicitTableAndColumnCollationsGenerateSql(): void {
		$sql = new ExplicitCollationRecord()->toSQL();

		self::assertStringContainsString(
			'`tenant_id` CHAR(8) COLLATE utf8mb4_unicode_ci NOT NULL',
			$sql
		);

		self::assertStringContainsString('`code` VARCHAR(16) COLLATE utf8mb4_bin NOT NULL', $sql);

		self::assertStringContainsString('`fixed_text` CHAR(8) COLLATE utf8mb4_bin', $sql);

		self::assertStringContainsString('`label` VARCHAR(64) COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringContainsString(
			'`inferred_text` VARCHAR(32) COLLATE utf8mb4_general_ci',
			$sql
		);

		self::assertStringContainsString('`tiny_text` TINYTEXT COLLATE utf8mb4_bin', $sql);

		self::assertStringContainsString('`medium_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringContainsString('`long_text` LONGTEXT COLLATE utf8mb4_bin', $sql);

		self::assertStringContainsString('`legacy_text` VARCHAR(32) COLLATE utf8mb4_bin', $sql);

		self::assertStringNotContainsString('`payload` JSON COLLATE', $sql);

		self::assertStringNotContainsString('`amount` INT COLLATE', $sql);

		self::assertStringNotContainsString('`event_date` DATE COLLATE', $sql);

		self::assertDoesNotMatchRegularExpression(
			'/`(?:created_at|updated_at)` DATETIME(?:\(\d+\))? COLLATE/',
			$sql
		);

		self::assertStringEndsWith('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;', $sql);

		self::assertSame($sql, new ExplicitCollationRecord()->toSQL());
	}

	public function testTableCollationIsNotInherited(): void {
		$parent = new ExplicitCollationRecord();

		$child = new ChildCollationRecord();

		self::assertSame('utf8mb4_bin', $parent->getModel()['table_collation']);

		self::assertNull($child->getModel()['table_collation']);

		self::assertSame('utf8mb4_unicode_ci', $child->getModel()['fields']['tenant_id']['collation']);

		self::assertStringContainsString(
			'`code` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL',
			$child->toSQL()
		);
	}

	public function testCollationsDoNotNormalizeValuesOrModifyQueries(): void {
		$data = [
			'tenant_id' => 'Tenant42',
			'code' => 'ÁbC42',
			'label' => 'Éuskara',
			'payload' => '{"answer":42}',
			'amount' => 42
		];

		$model = ExplicitCollationRecord::create($data);

		foreach ($data as $field => $value) {
			self::assertSame($value, $model->$field);
		}

		$where = ExplicitCollationRecord::whereForTest([
			'code' => $data['code'],
			'label' => $data['label'],
			'payload' => $data['payload']
		]);

		self::assertSame(
			'`code` = :code AND `label` = :label AND ' .
				'CAST(`payload` AS BINARY) = CAST(:payload AS BINARY)',
			$where['clause']
		);

		self::assertSame(
			[
				':code' => $data['code'],
				':label' => $data['label'],
				':payload' => $data['payload']
			],
			$where['params']
		);
	}

	/**
	 * @return array<string, array{class-string<OModel>, string}>
	 */
	public static function invalidModelCollations(): array {
		return [
			'invalid table collation' => [
				InvalidTableCollationRecord::class,
				'Invalid utf8mb4 collation'
			],
			'invalid column collation' => [
				InvalidFieldCollationNameRecord::class,
				'Invalid utf8mb4 collation'
			],
			'numeric field' => [InvalidNumericCollationRecord::class, 'does not support a collation'],
			'inferred numeric field' => [
				InvalidInferredCollationRecord::class,
				'does not support a collation'
			],
			'JSON field' => [InvalidJsonCollationRecord::class, 'does not support a collation'],
			'date field' => [InvalidDateCollationRecord::class, 'does not support a collation'],
			'numeric primary key' => [
				InvalidPrimaryKeyCollationRecord::class,
				'does not support a collation'
			]
		];
	}

	/**
	 * @param class-string<OModel> $model_class Invalid model class.
	 * @param string $message Expected validation error.
	 */
	#[DataProvider('invalidModelCollations')]
	public function testInvalidModelCollationsAreRejected(
		string $model_class,
		string $message
	): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new $model_class();
	}
}

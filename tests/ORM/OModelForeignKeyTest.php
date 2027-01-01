<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OSqlForeignKey;
use Osumi\OsumiFramework\ORM\OTable;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

abstract class ForeignKeyMetadataBaseRecord extends OModel {
	public const array COMPOSITE_FOREIGN_KEY = [
		'name' => 'fk_customer',
		'columns' => ['tenant_id', 'customer_code'],
		'referenced_table' => 'customers',
		'referenced_columns' => ['tenant_id', 'code'],
		'on_delete' => 'RESTRICT',
		'on_update' => 'CASCADE'
	];

	public const array REGION_FOREIGN_KEY = [
		'name' => 'fk_region',
		'columns' => ['region_id'],
		'referenced_table' => 'regions',
		'referenced_columns' => ['id'],
		'on_delete' => 'SET NULL'
	];

	public const array REGION_INDEX = [
		'name' => 'idx_region',
		'columns' => ['region_id'],
		'unique' => false
	];

	#[OPK]
	public ?int $id = null;

	#[OField(type: OField::INT, nullable: false)]
	public ?int $tenant_id = null;

	#[OField(type: OField::VARCHAR, max: 30)]
	public ?string $customer_code = null;

	#[OField(type: OField::INT)]
	public ?int $region_id = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

final class NoForeignKeysRecord extends ForeignKeyMetadataBaseRecord {}

#[OTable(
	name: 'explicit_fk_records',
	indexes: [
		[
			'name' => 'idx_customer_date',
			'columns' => ['tenant_id', 'customer_code', 'created_at'],
			'unique' => false
		],
		ForeignKeyMetadataBaseRecord::REGION_INDEX
	],
	foreign_keys: [
		ForeignKeyMetadataBaseRecord::COMPOSITE_FOREIGN_KEY,
		ForeignKeyMetadataBaseRecord::REGION_FOREIGN_KEY
	]
)]
class ExplicitForeignKeysRecord extends ForeignKeyMetadataBaseRecord {}

final class ChildForeignKeysRecord extends ExplicitForeignKeysRecord {}

#[OTable(
	foreign_keys: [
		[
			'name' => 'fk_shared_id',
			'columns' => ['id'],
			'referenced_table' => 'parent_records',
			'referenced_columns' => ['id']
		]
	]
)]
final class PrimaryKeyForeignKeyRecord extends ForeignKeyMetadataBaseRecord {}

#[OTable(foreign_keys: [ForeignKeyMetadataBaseRecord::COMPOSITE_FOREIGN_KEY])]
final class MissingForeignKeyIndexRecord extends ForeignKeyMetadataBaseRecord {}

#[OTable(
	foreign_keys: [
		[
			'name' => 'fk_unknown',
			'columns' => ['missing'],
			'referenced_table' => 'customers',
			'referenced_columns' => ['id']
		]
	]
)]
final class UnknownForeignKeyColumnRecord extends ForeignKeyMetadataBaseRecord {}

abstract class MixedForeignKeyBaseRecord extends ForeignKeyMetadataBaseRecord {
	#[OField(type: OField::INT, ref: 'legacy_customers.id')]
	public ?int $legacy_id = null;
}

#[OTable(
	name: 'mixed_fk_records',
	indexes: [ForeignKeyMetadataBaseRecord::REGION_INDEX],
	foreign_keys: [ForeignKeyMetadataBaseRecord::REGION_FOREIGN_KEY]
)]
final class MixedForeignKeysRecord extends MixedForeignKeyBaseRecord {}

#[OTable(
	indexes: [
		[
			'name' => 'idx_legacy',
			'columns' => ['legacy_id'],
			'unique' => false
		]
	],
	foreign_keys: [
		[
			'name' => 'fk_explicit_legacy',
			'columns' => ['legacy_id'],
			'referenced_table' => 'legacy_customers',
			'referenced_columns' => ['id']
		]
	]
)]
final class OverlappingForeignKeysRecord extends MixedForeignKeyBaseRecord {}

#[OTable(
	name: 'mixed_fk_records',
	indexes: [ForeignKeyMetadataBaseRecord::REGION_INDEX],
	foreign_keys: [
		[
			'name' => 'FK_MIXED_FK_RECORDS_LEGACY_ID_LEGACY_CUSTOMERS',
			'columns' => ['region_id'],
			'referenced_table' => 'regions',
			'referenced_columns' => ['id']
		]
	]
)]
final class ConflictingForeignKeyNameRecord extends MixedForeignKeyBaseRecord {}

final class OModelForeignKeyTest extends TestCase {
	public function testModelWithoutForeignKeys(): void {
		$model = new NoForeignKeysRecord();

		self::assertSame([], $model->getModel()['table_foreign_keys']);

		self::assertStringNotContainsString('ALTER TABLE', $model->toSQL());
	}

	public function testExplicitForeignKeyMetadata(): void {
		$model = new ExplicitForeignKeysRecord();
		$second = new ExplicitForeignKeysRecord();

		$expected = [
			ForeignKeyMetadataBaseRecord::COMPOSITE_FOREIGN_KEY,
			ForeignKeyMetadataBaseRecord::REGION_FOREIGN_KEY + [
				'on_update' => 'NO ACTION'
			]
		];

		self::assertSame($expected, $model->getModel()['table_foreign_keys']);

		self::assertSame($model->getModel(), $second->getModel());
		self::assertSame($model->toSQL(), $second->toSQL());

		self::assertArrayNotHasKey('table_foreign_keys', $model->toArray());
	}

	public function testCompositeAndSimpleForeignKeySql(): void {
		$sql = new ExplicitForeignKeysRecord()->toSQL();

		$statements = explode("\n\nALTER TABLE `explicit_fk_records`\n  ", $sql);

		self::assertCount(2, $statements);

		self::assertStringContainsString(
			'KEY `idx_customer_date` USING BTREE ' . '(`tenant_id`, `customer_code`, `created_at`)',
			$statements[0]
		);

		self::assertSame(
			'ADD CONSTRAINT `fk_customer` ' .
				'FOREIGN KEY (`tenant_id`, `customer_code`) ' .
				'REFERENCES `customers` (`tenant_id`, `code`) ' .
				"ON DELETE RESTRICT ON UPDATE CASCADE,\n  " .
				'ADD CONSTRAINT `fk_region` FOREIGN KEY (`region_id`) ' .
				'REFERENCES `regions` (`id`) ' .
				'ON DELETE SET NULL ON UPDATE NO ACTION;',
			$statements[1]
		);

		self::assertStringNotContainsString('ADD KEY', $sql);
	}

	public function testPrimaryKeyCanSupportForeignKey(): void {
		$model = new PrimaryKeyForeignKeyRecord();

		$sql = $model->toSQL();

		self::assertStringContainsString('PRIMARY KEY (`id`)', $sql);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_shared_id` FOREIGN KEY (`id`) ' .
				'REFERENCES `parent_records` (`id`) ' .
				'ON DELETE NO ACTION ON UPDATE NO ACTION',
			$sql
		);

		self::assertStringNotContainsString('ADD KEY', $sql);
	}

	public function testForeignKeysAreNotInherited(): void {
		$model = new ChildForeignKeysRecord();

		self::assertSame([], $model->getModel()['table_foreign_keys']);
	}

	public function testLegacyAndExplicitForeignKeysCanCoexist(): void {
		$model = new MixedForeignKeysRecord();
		$sql = $model->toSQL();

		self::assertStringContainsString(
			'ADD KEY `fk_mixed_fk_records_legacy_id_legacy_customers_idx` ' . '(`legacy_id`)',
			$sql
		);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_mixed_fk_records_legacy_id_legacy_customers` ' .
				'FOREIGN KEY (`legacy_id`) ' .
				'REFERENCES `legacy_customers` (`id`) ' .
				'ON DELETE NO ACTION ON UPDATE NO ACTION',
			$sql
		);

		self::assertStringContainsString(
			'ADD CONSTRAINT `fk_region` FOREIGN KEY (`region_id`) ' .
				'REFERENCES `regions` (`id`) ' .
				'ON DELETE SET NULL ON UPDATE NO ACTION',
			$sql
		);

		self::assertSame(1, substr_count($sql, 'ADD KEY'));
	}

	public function testLegacyForeignKeyNameConflictIsRejected(): void {
		$model = new ConflictingForeignKeyNameRecord();

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('conflicts with a legacy foreign key');

		$model->toSQL();
	}

	/**
	 * @return array<string, array{class-string<OModel>, string}>
	 */
	public static function invalidModels(): array {
		return [
			'missing index' => [MissingForeignKeyIndexRecord::class, 'requires a supporting index'],
			'unknown column' => [UnknownForeignKeyColumnRecord::class, "unknown model column 'missing'"],
			'overlapping legacy reference' => [
				OverlappingForeignKeysRecord::class,
				"conflicts with legacy ref on column 'legacy_id'"
			]
		];
	}

	#[DataProvider('invalidModels')]
	public function testInvalidForeignKeyModelIsRejected(string $model_class, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new $model_class();
	}

	/**
	 * @return array<string, array{array<array-key, mixed>, string}>
	 */
	public static function invalidDefinitions(): array {
		$valid = [
			'name' => 'fk_test',
			'columns' => ['tenant_id'],
			'referenced_table' => 'customers',
			'referenced_columns' => ['id']
		];

		return [
			'associative list' => [['fk' => $valid], 'must be a list'],
			'missing referenced table' => [
				[array_diff_key($valid, ['referenced_table' => true])],
				'Invalid foreign key definition'
			],
			'unknown property' => [[$valid + ['extra' => true]], 'Invalid foreign key definition'],
			'invalid name' => [
				[array_replace($valid, ['name' => 'fk`test'])],
				'Invalid foreign key name'
			],
			'duplicate names' => [
				[$valid, array_replace($valid, ['name' => 'FK_TEST'])],
				'Duplicate foreign key name'
			],
			'external database' => [
				[array_replace($valid, ['referenced_table' => 'other.customers'])],
				'invalid referenced table'
			],
			'empty local columns' => [[array_replace($valid, ['columns' => []])], 'non-empty list'],
			'empty referenced columns' => [
				[array_replace($valid, ['referenced_columns' => []])],
				'non-empty list'
			],
			'invalid column type' => [
				[array_replace($valid, ['columns' => [123]])],
				'invalid column name'
			],
			'invalid referenced column' => [
				[array_replace($valid, ['referenced_columns' => ['id`']])],
				'invalid column name'
			],
			'duplicate local columns' => [
				[array_replace($valid, ['columns' => ['id', 'ID']])],
				'duplicate column'
			],
			'duplicate referenced columns' => [
				[array_replace($valid, ['referenced_columns' => ['id', 'ID']])],
				'duplicate column'
			],
			'different column counts' => [
				[array_replace($valid, ['columns' => ['tenant_id', 'customer_code']])],
				'same number of local and referenced columns'
			],
			'unsupported action' => [
				[$valid + ['on_delete' => 'SET DEFAULT']],
				'unsupported referential action'
			],
			'null action' => [[$valid + ['on_update' => null]], 'unsupported referential action'],
			'non-string action' => [[$valid + ['on_delete' => true]], 'unsupported referential action'],
			'non-canonical action' => [
				[$valid + ['on_update' => 'cascade']],
				'unsupported referential action'
			]
		];
	}

	#[DataProvider('invalidDefinitions')]
	public function testInvalidDefinitionIsRejected(array $foreign_keys, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new OTable(foreign_keys: $foreign_keys);
	}

	public function testDefaultReferentialActions(): void {
		$table = new OTable(
			foreign_keys: [
				[
					'name' => 'fk_test',
					'columns' => ['id'],
					'referenced_table' => 'parents',
					'referenced_columns' => ['id']
				]
			]
		);

		self::assertSame('NO ACTION', $table->foreign_keys[0]['on_delete']);
		self::assertSame('NO ACTION', $table->foreign_keys[0]['on_update']);
	}

	/**
	 * @return array<string, array{array<array-key, mixed>, string}>
	 */
	public static function invalidColumnMetadata(): array {
		return [
			'byte-limited text' => [['type' => OField::LONGTEXT], "of type 'LONGTEXT'"],
			'JSON' => [['type' => OField::JSON], "of type 'JSON'"],
			'generated' => [['generated' => OField::STORED], 'cannot use generated column'],
			'non-nullable' => [['nullable' => false], 'uses SET NULL on non-nullable column']
		];
	}

	#[DataProvider('invalidColumnMetadata')]
	public function testIncompatibleColumnMetadataIsRejected(array $changes, string $message): void {
		$schema = new ExplicitForeignKeysRecord()->getModel();

		$fields = $schema['fields'];

		$fields['region_id'] = array_replace($fields['region_id'], $changes);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		OSqlForeignKey::assertModelCompatibility(
			$schema['table_foreign_keys'],
			$fields,
			$schema['primary_key'],
			$schema['table_indexes']
		);
	}

	public function testIndexWithIncorrectColumnOrderIsRejected(): void {
		$schema = new ExplicitForeignKeysRecord()->getModel();
		$indexes = $schema['table_indexes'];

		$indexes[0]['columns'] = ['customer_code', 'tenant_id'];

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('requires a supporting index');

		OSqlForeignKey::assertModelCompatibility(
			$schema['table_foreign_keys'],
			$schema['fields'],
			$schema['primary_key'],
			$indexes
		);
	}

	public function testSetNullOnPrimaryKeyIsRejected(): void {
		$schema = new PrimaryKeyForeignKeyRecord()->getModel();
		$foreign_keys = $schema['table_foreign_keys'];

		$foreign_keys[0]['on_update'] = 'SET NULL';

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("uses SET NULL on non-nullable column 'id'");

		OSqlForeignKey::assertModelCompatibility(
			$foreign_keys,
			$schema['fields'],
			$schema['primary_key'],
			$schema['table_indexes']
		);
	}
}

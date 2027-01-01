<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OTable;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

abstract class IndexMetadataBaseRecord extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OField(type: OField::INT, nullable: false)]
	public ?int $tenant_id = null;

	#[OField(type: OField::VARCHAR, max: 100)]
	public ?string $reference = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}

final class NoIndexesRecord extends IndexMetadataBaseRecord {}

#[OTable(
	name: 'index_metadata_records',
	indexes: [
		[
			'name' => 'idx_tenant',
			'columns' => ['tenant_id'],
			'unique' => false
		],
		[
			'name' => 'uq_tenant_reference',
			'columns' => ['tenant_id', 'reference'],
			'unique' => true
		],
		[
			'name' => 'idx_reference_tenant',
			'columns' => ['reference', 'tenant_id'],
			'unique' => false
		],
		[
			'name' => 'idx_created_at',
			'columns' => ['created_at'],
			'unique' => false
		]
	]
)]
class ExplicitIndexesRecord extends IndexMetadataBaseRecord {}

final class ChildIndexesRecord extends ExplicitIndexesRecord {}

#[OTable(
	indexes: [
		[
			'name' => 'idx_missing',
			'columns' => ['missing'],
			'unique' => false
		]
	]
)]
final class UnknownIndexColumnRecord extends IndexMetadataBaseRecord {}

#[OTable(
	indexes: [
		[
			'name' => 'idx_reference',
			'columns' => ['Reference'],
			'unique' => false
		]
	]
)]
final class IncorrectIndexColumnCaseRecord extends IndexMetadataBaseRecord {}

#[OTable(
	indexes: [
		[
			'name' => 'idx_description',
			'columns' => ['description'],
			'unique' => false
		]
	]
)]
final class TextIndexRecord extends IndexMetadataBaseRecord {
	#[OField(type: OField::LONGTEXT)]
	public ?string $description = null;
}

#[OTable(
	indexes: [
		[
			'name' => 'idx_document',
			'columns' => ['document'],
			'unique' => false
		]
	]
)]
final class JsonIndexRecord extends IndexMetadataBaseRecord {
	#[OField(type: OField::JSON)]
	public ?string $document = null;
}

#[OTable(
	indexes: [
		[
			'name' => 'idx_generated',
			'columns' => ['generated_value'],
			'unique' => false
		]
	]
)]
final class GeneratedIndexRecord extends IndexMetadataBaseRecord {
	#[OField(type: OField::INT, generated: OField::STORED)]
	public ?int $generated_value = null;
}

abstract class LegacyIndexBaseRecord extends IndexMetadataBaseRecord {
	#[OField(type: OField::INT, ref: 'customers.id')]
	public ?int $customer_id = null;
}

#[OTable(name: 'index_legacy_records')]
final class LegacyIndexRecord extends LegacyIndexBaseRecord {}

#[OTable(
	name: 'index_legacy_records',
	indexes: [
		[
			'name' => 'idx_customer_tenant',
			'columns' => ['customer_id', 'tenant_id'],
			'unique' => false
		]
	]
)]
final class MixedIndexRecord extends LegacyIndexBaseRecord {}

#[OTable(
	name: 'index_legacy_records',
	indexes: [
		[
			'name' => 'FK_INDEX_LEGACY_RECORDS_CUSTOMER_ID_CUSTOMERS_IDX',
			'columns' => ['tenant_id'],
			'unique' => false
		]
	]
)]
final class ConflictingIndexRecord extends LegacyIndexBaseRecord {}

final class OModelIndexTest extends TestCase {
	public function testModelWithoutIndexesPreservesLegacySql(): void {
		$model = new NoIndexesRecord();

		self::assertSame([], $model->getModel()['table_indexes']);

		self::assertStringNotContainsString('USING BTREE', $model->toSQL());
		self::assertStringNotContainsString('ALTER TABLE', $model->toSQL());
	}

	public function testExplicitIndexMetadata(): void {
		$model = new ExplicitIndexesRecord();
		$second = new ExplicitIndexesRecord();

		$expected = [
			[
				'name' => 'idx_tenant',
				'columns' => ['tenant_id'],
				'unique' => false
			],
			[
				'name' => 'uq_tenant_reference',
				'columns' => ['tenant_id', 'reference'],
				'unique' => true
			],
			[
				'name' => 'idx_reference_tenant',
				'columns' => ['reference', 'tenant_id'],
				'unique' => false
			],
			[
				'name' => 'idx_created_at',
				'columns' => ['created_at'],
				'unique' => false
			]
		];

		self::assertSame($expected, $model->getModel()['table_indexes']);
		self::assertSame($model->getModel(), $second->getModel());
		self::assertSame($model->toSQL(), $second->toSQL());
		self::assertArrayNotHasKey('table_indexes', $model->toArray());
	}

	public function testExplicitIndexesAreGeneratedInCreateTable(): void {
		$sql = new ExplicitIndexesRecord()->toSQL();

		$expected = implode(",\n  ", [
			'PRIMARY KEY (`id`)',
			'KEY `idx_tenant` USING BTREE (`tenant_id`)',
			'UNIQUE KEY `uq_tenant_reference` USING BTREE (`tenant_id`, `reference`)',
			'KEY `idx_reference_tenant` USING BTREE (`reference`, `tenant_id`)',
			'KEY `idx_created_at` USING BTREE (`created_at`)'
		]);

		self::assertStringContainsString($expected, $sql);
		self::assertStringNotContainsString('ALTER TABLE', $sql);
	}

	public function testTableIndexesAreNotInherited(): void {
		$model = new ChildIndexesRecord();

		self::assertSame([], $model->getModel()['table_indexes']);
		self::assertStringNotContainsString('USING BTREE', $model->toSQL());
	}

	public function testIndexIdentifierMaximumLength(): void {
		$name = str_repeat('a', 64);

		$table = new OTable(
			indexes: [
				[
					'name' => $name,
					'columns' => ['tenant_id'],
					'unique' => false
				]
			]
		);

		self::assertSame($name, $table->indexes[0]['name']);
	}

	/**
	 * @return array<string, array{array<array-key, mixed>, string}>
	 */
	public static function invalidIndexDefinitions(): array {
		$valid = [
			'name' => 'idx_tenant',
			'columns' => ['tenant_id'],
			'unique' => false
		];

		return [
			'associative index list' => [['index' => $valid], 'must be a list'],
			'non-array definition' => [['invalid'], 'exactly name, columns and unique'],
			'missing unique' => [
				[
					[
						'name' => 'idx_tenant',
						'columns' => ['tenant_id']
					]
				],
				'exactly name, columns and unique'
			],
			'unknown property' => [[$valid + ['extra' => true]], 'exactly name, columns and unique'],
			'null name' => [
				[array_replace($valid, ['name' => null])],
				'exactly name, columns and unique'
			],
			'non-string name' => [[array_replace($valid, ['name' => 123])], 'Invalid index name'],
			'reserved name' => [[array_replace($valid, ['name' => 'primary'])], 'reserved index name'],
			'unsafe name' => [[array_replace($valid, ['name' => 'invalid`name'])], 'Invalid index name'],
			'trailing newline' => [
				[array_replace($valid, ['name' => "idx_tenant\n"])],
				'Invalid index name'
			],
			'too long name' => [
				[array_replace($valid, ['name' => str_repeat('a', 65)])],
				'Invalid index name'
			],
			'duplicate names' => [
				[$valid, array_replace($valid, ['name' => 'IDX_TENANT'])],
				'Duplicate index name'
			],
			'empty columns' => [[array_replace($valid, ['columns' => []])], 'non-empty list of columns'],
			'associative columns' => [
				[array_replace($valid, ['columns' => ['field' => 'tenant_id']])],
				'non-empty list of columns'
			],
			'non-string column' => [[array_replace($valid, ['columns' => [123]])], 'invalid column name'],
			'unsafe column' => [
				[array_replace($valid, ['columns' => ['tenant_id(10)']])],
				'invalid column name'
			],
			'duplicate columns' => [
				[array_replace($valid, ['columns' => ['tenant_id', 'TENANT_ID']])],
				'duplicate column'
			],
			'integer unique' => [[array_replace($valid, ['unique' => 1])], 'unique as a boolean'],
			'string unique' => [[array_replace($valid, ['unique' => 'false'])], 'unique as a boolean']
		];
	}

	#[DataProvider('invalidIndexDefinitions')]
	public function testInvalidIndexDefinitionIsRejected(array $indexes, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new OTable(indexes: $indexes);
	}

	/**
	 * @return array<string, array{class-string<OModel>, string}>
	 */
	public static function invalidIndexModels(): array {
		return [
			'unknown column' => [UnknownIndexColumnRecord::class, "unknown model column 'missing'"],
			'incorrect column case' => [
				IncorrectIndexColumnCaseRecord::class,
				"unknown model column 'Reference'"
			],
			'byte-limited text' => [TextIndexRecord::class, "column 'description' of type 'LONGTEXT'"],
			'JSON' => [JsonIndexRecord::class, "column 'document' of type 'JSON'"]
		];
	}

	#[DataProvider('invalidIndexModels')]
	public function testInvalidIndexModelIsRejected(string $model_class, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		new $model_class();
	}

	public function testGeneratedColumnIndexMetadata(): void {
		$model = new GeneratedIndexRecord();

		self::assertSame(
			[
				[
					'name' => 'idx_generated',
					'columns' => ['generated_value'],
					'unique' => false
				]
			],
			$model->getModel()['table_indexes']
		);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage(
			"Cannot generate SQL for database-managed field 'generated_value'"
		);

		$model->toSQL();
	}

	public function testLegacyReferenceSqlIsPreserved(): void {
		$sql = new LegacyIndexRecord()->toSQL();

		self::assertStringNotContainsString('USING BTREE', $sql);

		self::assertStringEndsWith($this->getLegacyAlterSql(), $sql);
	}

	public function testExplicitAndLegacyIndexesCanCoexist(): void {
		$sql = new MixedIndexRecord()->toSQL();

		self::assertStringContainsString(
			'KEY `idx_customer_tenant` USING BTREE (`customer_id`, `tenant_id`)',
			$sql
		);

		self::assertStringEndsWith($this->getLegacyAlterSql(), $sql);
	}

	public function testLegacyIndexNameConflictIsRejected(): void {
		$model = new ConflictingIndexRecord();

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('conflicts with a legacy foreign key index');

		$model->toSQL();
	}

	private function getLegacyAlterSql(): string {
		return "ALTER TABLE `index_legacy_records`\n" .
			"  ADD KEY `fk_index_legacy_records_customer_id_customers_idx` (`customer_id`),\n" .
			'  ADD CONSTRAINT `fk_index_legacy_records_customer_id_customers` ' .
			'FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ' .
			'ON DELETE NO ACTION ON UPDATE NO ACTION;';
	}
}

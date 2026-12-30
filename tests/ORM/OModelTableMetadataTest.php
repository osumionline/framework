<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use LogicException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OSqlComment;
use Osumi\OsumiFramework\ORM\OTable;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

abstract class TableMetadataRecord extends OModel {
	#[OPK(comment: '0')]
	public ?int $id = null;

	#[OField(type: OField::VARCHAR, max: 100, comment: "O'Brien — Euskara")]
	public ?string $label = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	public static function tableNameForTest(): string {
		return static::getTableName();
	}
}

final class InferredTableRecord extends TableMetadataRecord {}

#[OTable]
final class EmptyTableAttributeRecord extends TableMetadataRecord {}

#[OTable(comment: '0')]
final class CommentOnlyTableRecord extends TableMetadataRecord {}

#[OTable(name: 'orm_contract_table_metadata', comment: "Iñigo's table")]
class AttributeNamedTableRecord extends TableMetadataRecord {}

final class ChildTableRecord extends AttributeNamedTableRecord {}

final class LegacyNamedTableRecord extends TableMetadataRecord {
	protected static function getTableName(): string {
		return 'legacy_records';
	}
}

#[OTable(comment: 'Legacy table comment')]
final class LegacyCommentedTableRecord extends TableMetadataRecord {
	protected static function getTableName(): string {
		return 'legacy_commented_records';
	}
}

#[OTable(name: 'matching_records')]
final class MatchingTableRecord extends TableMetadataRecord {
	protected static function getTableName(): string {
		return 'matching_records';
	}
}

#[OTable(name: 'parent_derived_table_records')]
final class ParentDerivedTableRecord extends TableMetadataRecord {
	protected static function getTableName(): string {
		return parent::getTableName() . 's';
	}
}

#[OTable(name: 'declared_records')]
final class ConflictingTableRecord extends TableMetadataRecord {
	protected static function getTableName(): string {
		return 'different_records';
	}
}

#[OTable(name: '')]
final class EmptyTableNameRecord extends TableMetadataRecord {}

#[OTable(name: 'invalid`table')]
final class UnsafeTableNameRecord extends TableMetadataRecord {}

#[OTable(name: "invalid_table\n")]
final class TrailingNewlineTableRecord extends TableMetadataRecord {}

#[OTable(name: 'first_records')]
#[OTable(name: 'second_records')]
final class DuplicateTableAttributeRecord extends TableMetadataRecord {}

#[OTable(comment: 'C:\\tmp\\file')]
final class UnsupportedTableCommentRecord extends TableMetadataRecord {}

final class UnsupportedColumnCommentRecord extends TableMetadataRecord {
	#[OField(type: OField::VARCHAR, comment: 'é🚀')]
	public ?string $extra = null;
}

final class OModelTableMetadataTest extends TestCase {
	/**
	 * @return array<string, array{class-string<OModel>, string, string}>
	 */
	public static function tableMetadataCases(): array {
		return [
			'inferred name' => [InferredTableRecord::class, 'inferred_table_record', ''],
			'empty attribute' => [EmptyTableAttributeRecord::class, 'empty_table_attribute_record', ''],
			'comment only' => [CommentOnlyTableRecord::class, 'comment_only_table_record', '0'],
			'explicit attribute' => [
				AttributeNamedTableRecord::class,
				'orm_contract_table_metadata',
				"Iñigo's table"
			],
			'attribute is not inherited' => [ChildTableRecord::class, 'child_table_record', ''],
			'legacy override' => [LegacyNamedTableRecord::class, 'legacy_records', ''],
			'legacy override with comment' => [
				LegacyCommentedTableRecord::class,
				'legacy_commented_records',
				'Legacy table comment'
			],
			'matching declarations' => [MatchingTableRecord::class, 'matching_records', ''],
			'legacy delegation to parent' => [
				ParentDerivedTableRecord::class,
				'parent_derived_table_records',
				''
			]
		];
	}

	/**
	 * Verify physical table metadata on cold and warm model instances.
	 *
	 * @param class-string<OModel> $model_class Model class.
	 * @param string $table_name Expected physical table name.
	 * @param string $comment Expected table comment.
	 */
	#[DataProvider('tableMetadataCases')]
	public function testTableMetadata(
		string $model_class,
		string $table_name,
		string $comment
	): void {
		$first = new $model_class();
		$second = new $model_class();

		$schema = $first->getModel();

		self::assertSame($table_name, $schema['table_name']);
		self::assertSame($comment, $schema['table_comment']);
		self::assertSame($schema, $second->getModel());

		self::assertStringContainsString("CREATE TABLE `{$table_name}`", $first->toSQL());

		self::assertSame($first->toSQL(), $second->toSQL());
	}

	public function testDefaultMethodReturnsAttributeName(): void {
		self::assertSame('orm_contract_table_metadata', AttributeNamedTableRecord::tableNameForTest());

		new AttributeNamedTableRecord();

		self::assertSame('orm_contract_table_metadata', AttributeNamedTableRecord::tableNameForTest());
	}

	public function testParentDelegationPreservesLegacyInference(): void {
		self::assertSame('parent_derived_table_records', ParentDerivedTableRecord::tableNameForTest());

		new ParentDerivedTableRecord();

		self::assertSame('parent_derived_table_records', ParentDerivedTableRecord::tableNameForTest());
	}

	public function testConflictingTableNamesAreRejected(): void {
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('conflicting table names');

		new ConflictingTableRecord();
	}

	public function testDuplicateTableAttributesAreRejected(): void {
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('more than one OTable attribute');

		new DuplicateTableAttributeRecord();
	}

	/**
	 * @return array<string, array{class-string<OModel>}>
	 */
	public static function invalidTableNames(): array {
		return [
			'empty' => [EmptyTableNameRecord::class],
			'unsafe identifier' => [UnsafeTableNameRecord::class],
			'trailing newline' => [TrailingNewlineTableRecord::class]
		];
	}

	/**
	 * @param class-string<OModel> $model_class Invalid model class.
	 */
	#[DataProvider('invalidTableNames')]
	public function testInvalidTableNameIsRejected(string $model_class): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Invalid SQL table');

		new $model_class();
	}

	public function testTableAndColumnCommentsAreGenerated(): void {
		$model = new AttributeNamedTableRecord();

		$sql = $model->toSQL();

		self::assertStringContainsString("COMMENT 'O''Brien — Euskara'", $sql);

		self::assertStringContainsString("COMMENT '0'", $sql);

		self::assertStringEndsWith("COMMENT='Iñigo''s table';", $sql);
	}

	public function testZeroTableCommentIsPreserved(): void {
		$model = new CommentOnlyTableRecord();

		self::assertStringEndsWith("COMMENT='0';", $model->toSQL());
	}

	public function testEmptyTableCommentDoesNotChangeLegacySql(): void {
		$model = new InferredTableRecord();

		self::assertStringEndsWith(
			'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;',
			$model->toSQL()
		);
	}

	public function testUnsupportedTableCommentRemainsAvailableAsMetadata(): void {
		$model = UnsupportedTableCommentRecord::create([
			'label' => 'Answer'
		]);

		self::assertSame('Answer', $model->label);

		self::assertSame('C:\\tmp\\file', $model->getModel()['table_comment']);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("table 'unsupported_table_comment_record'");

		$model->toSQL();
	}

	public function testUnsupportedColumnCommentRemainsAvailableAsMetadata(): void {
		$model = new UnsupportedColumnCommentRecord();

		self::assertSame('é🚀', $model->getModel()['fields']['extra']['comment']);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("column 'unsupported_column_comment_record.extra'");

		$model->toSQL();
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function supportedComments(): array {
		return [
			'empty' => ['', "''"],
			'zero' => ['0', "'0'"],
			'ascii' => ['Example', "'Example'"],
			'apostrophes' => ["O'Brien", "'O''Brien'"],
			'BMP Unicode' => ['Iñigo — Euskara', "'Iñigo — Euskara'"],
			'controls' => ["line1\nline2\tend\r", "'line1\nline2\tend\r'"],
			'trailing spaces' => ['value  ', "'value  '"]
		];
	}

	#[DataProvider('supportedComments')]
	public function testSupportedSqlComments(string $comment, string $expected): void {
		self::assertSame(
			$expected,
			OSqlComment::quote($comment, OSqlComment::COLUMN_MAX_LENGTH, 'test column')
		);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function unsupportedComments(): array {
		return [
			'invalid UTF-8' => ["\xC3\x28", 'valid UTF-8'],
			'supplementary Unicode' => ['é🚀', 'supplementary Unicode'],
			'backslashes' => ['C:\\tmp\\file', 'backslashes'],
			'null byte' => ["a\0b", 'control characters'],
			'ASCII control' => ["a\x01b", 'control characters'],
			'delete control' => ["a\x7Fb", 'control characters'],
			'C1 control' => ["a\u{0085}b", 'control characters']
		];
	}

	#[DataProvider('unsupportedComments')]
	public function testUnsupportedSqlCommentsAreRejected(string $comment, string $message): void {
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage($message);

		OSqlComment::quote($comment, OSqlComment::COLUMN_MAX_LENGTH, 'test column');
	}

	/**
	 * @return array<string, array{int, string}>
	 */
	public static function commentLengthCases(): array {
		return [
			'column ASCII' => [OSqlComment::COLUMN_MAX_LENGTH, 'a'],
			'column BMP' => [OSqlComment::COLUMN_MAX_LENGTH, 'é'],
			'table ASCII' => [OSqlComment::TABLE_MAX_LENGTH, 'a'],
			'table BMP' => [OSqlComment::TABLE_MAX_LENGTH, 'é']
		];
	}

	#[DataProvider('commentLengthCases')]
	public function testCommentLengthUsesUnicodeCodePoints(int $maximum, string $character): void {
		$allowed = str_repeat($character, $maximum);

		self::assertSame("'" . $allowed . "'", OSqlComment::quote($allowed, $maximum, 'test comment'));

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("maximum of {$maximum} Unicode code points");

		OSqlComment::quote($allowed . $character, $maximum, 'test comment');
	}

	public function testReadAndWriteOperationsUseAttributeTableName(): void {
		$had_core = array_key_exists('core', $GLOBALS);
		$previous_core = $GLOBALS['core'] ?? null;

		$pdo = new SqlContractPDO();

		$core = new stdClass();
		$core->config = new class {
			public function getDB(string $key): string {
				return $key === 'driver' ? 'mysql' : '';
			}
		};

		$core->db_container = new SqlContractConnectionContainer($pdo);

		$GLOBALS['core'] = $core;

		try {
			OModel::invalidateResultsCache();

			AttributeNamedTableRecord::all();

			self::assertStringContainsString('FROM `orm_contract_table_metadata`', $pdo->queries[0]);

			$pdo->last_insert_id_result = '42';

			$model = AttributeNamedTableRecord::create([
				'label' => 'The answer'
			]);

			self::assertTrue($model->save());
			self::assertSame(42, $model->id);

			self::assertStringContainsString(
				'INSERT INTO `orm_contract_table_metadata`',
				$pdo->queries[1]
			);

			$model->label = 'Life, the Universe and Everything';

			self::assertTrue($model->save());

			self::assertStringContainsString('UPDATE `orm_contract_table_metadata`', $pdo->queries[2]);

			self::assertTrue($model->delete());

			self::assertStringContainsString(
				'DELETE FROM `orm_contract_table_metadata`',
				$pdo->queries[3]
			);

			self::assertCount(4, $pdo->queries);
		} finally {
			OModel::invalidateResultsCache();

			if ($had_core) {
				$GLOBALS['core'] = $previous_core;
			} else {
				unset($GLOBALS['core']);
			}
		}
	}
}

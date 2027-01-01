<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Integration\ORM;

use PDO;
use JsonException;
use RuntimeException;
use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;
use ReflectionMethod;
use ReflectionProperty;
use PDOException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\ODBContainer;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record as PluralRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\ProjectedRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite\MembershipRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Timestamp\Record as TimestampRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Generated\Record as GeneratedRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Generated\HardDeleteRecord as GeneratedHardDeleteRecord;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Opt-in native ORM acceptance tests against an isolated MariaDB schema.
 *
 * No schema DDL is executed by these tests.
 * Writes are rolled back by default.
 * Explicitly authorized committed fixtures are deleted after execution.
 */
#[Group('mariadb-integration')]
final class OModelMariaDbContractTest extends TestCase {
	private const string DATABASE = 'ofw10_orm_contract_test';
	private const string LOCK_NAME = 'ofw10_orm_s05_contract';
	private const int EXPECTED_TABLE_COUNT = 12;

	private const string SCHEMA_METADATA_TABLE = 'orm_contract_schema__Records';

	private const string SCHEMA_METADATA_TABLE_COLLATION = 'utf8mb4_bin';

	private const string SCHEMA_METADATA_LABEL_COLLATION = 'utf8mb4_unicode_ci';

	private const string SCHEMA_METADATA_COMMENT = "Iñigo's table — 雪 {{fields}} ?";

	private const array SCHEMA_METADATA_COLUMN_COMMENTS = [
		'id' => '0',
		'label' => "O'Brien — Euskara 雪 {{table_attribute}}",
		'created_at' => 'Creation timestamp',
		'updated_at' => 'Update timestamp',
		'deleted_at' => ''
	];

	private const int LOCK_RECORD_ID = 42;

	private const string LOCK_RECORD_ORIGINAL = 'S04 original';
	private const string LOCK_RECORD_UPDATED = 'S04 primary update';
	private const string LOCK_RECORD_SECONDARY = 'S04 secondary update';

	/**
	 * Verify that default ODB instances share the same native
	 * connection and preserve the application-owned transaction.
	 *
	 * @return void
	 */
	public function testNativeDefaultConnectionIdentity(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$connection_id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

			$first = new ODB();
			$second = new ODB();

			self::assertNotSame($first, $second);

			self::assertSame($pdo, $first->link);
			self::assertSame($pdo, $second->link);
			self::assertSame($pdo, ODB::getInstance());

			self::assertTrue($first->connect());
			self::assertTrue($second->connect());

			self::assertSame($pdo, $first->link);
			self::assertSame($pdo, $second->link);

			self::assertSame(
				$connection_id,
				(int) ODB::getInstance()->query('SELECT CONNECTION_ID()')->fetchColumn()
			);

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify that two authorized native connections maintain
	 * independent physical transaction states.
	 *
	 * No fixture rows are inserted by this test.
	 *
	 * @return void
	 */
	public function testNativeIndependentConnectionsTransactionState(): void {
		$this->withAuthorizedIndependentDatabase(static function (PDO $primary, PDO $secondary): void {
			self::assertNotSame($primary, $secondary);

			self::assertSame($primary, ODB::getInstance());

			self::assertTrue($primary->inTransaction());

			self::assertFalse($secondary->inTransaction());

			/*
			 * Starting and rolling back a transaction on the
			 * secondary connection must not affect the primary.
			 */
			self::assertTrue($secondary->beginTransaction());

			self::assertTrue($secondary->inTransaction());

			self::assertTrue($primary->inTransaction());

			self::assertTrue($secondary->rollBack());

			self::assertFalse($secondary->inTransaction());

			self::assertTrue($primary->inTransaction());

			/*
			 * Committing an independent transaction must
			 * not commit the primary transaction either.
			 */
			self::assertTrue($secondary->beginTransaction());

			self::assertTrue($secondary->commit());

			self::assertFalse($secondary->inTransaction());

			self::assertTrue($primary->inTransaction());

			self::assertTrue(ODB::inTransaction());

			self::assertSame($primary, ODB::getInstance());
		});
	}

	/**
	 * Verify that a failing concurrent test rolls back both
	 * transactions and releases the exclusive advisory lock.
	 *
	 * No fixture rows are inserted by this test.
	 *
	 * @return void
	 */
	public function testNativeIndependentConnectionsFailureCleanup(): void {
		$original = new RuntimeException('Synthetic concurrent transaction failure.');

		$primary_connection = null;
		$secondary_connection = null;

		try {
			$this->withAuthorizedIndependentDatabase(static function (PDO $primary, PDO $secondary) use (
				$original,
				&$primary_connection,
				&$secondary_connection
			): never {
				$primary_connection = $primary;
				$secondary_connection = $secondary;

				self::assertTrue($primary->inTransaction());

				self::assertTrue($secondary->beginTransaction());

				self::assertTrue($secondary->inTransaction());

				throw $original;
			});

			self::fail('The concurrent test was expected to fail.');
		} catch (RuntimeException $failure) {
			if ($failure !== $original) {
				throw $failure;
			}
		}

		try {
			self::assertInstanceOf(PDO::class, $primary_connection);

			self::assertInstanceOf(PDO::class, $secondary_connection);

			self::assertFalse($primary_connection->inTransaction());

			self::assertFalse($secondary_connection->inTransaction());

			$primary_id = (int) $primary_connection->query('SELECT CONNECTION_ID()')->fetchColumn();

			$lock_owner = $primary_connection
				->query("SELECT IS_USED_LOCK('" . self::LOCK_NAME . "')")
				->fetchColumn();

			self::assertNotSame($primary_id, (int) $lock_owner);
		} finally {
			$primary_connection = null;
			$secondary_connection = null;
		}
	}

	/**
	 * Prove native CRUD and all five read paths for an explicit plural table.
	 *
	 * @return void
	 */
	public function testPluralTableCrudAndAllReadPaths(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$label = "Registro Ñ: O'Reilly 🌌";
			$record = PluralRecord::create(['label' => $label]);

			self::assertTrue($record->save());
			self::assertNotNull($record->id);
			$id = $record->id;

			$statement = $pdo->prepare(
				'SELECT label, created_at, updated_at ' . 'FROM `orm_contract_records` WHERE id = :id'
			);
			$statement->execute([':id' => $id]);
			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($row);
			self::assertSame($label, $row['label']);
			self::assertMatchesRegularExpression(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.000$/D',
				$row['created_at']
			);

			$found = PluralRecord::findOne(['id' => $id]);
			self::assertInstanceOf(PluralRecord::class, $found);
			self::assertSame($label, $found->label);

			self::assertSame($record->created_at, $found->created_at);

			self::assertSame($record->updated_at, $found->updated_at);

			$matches = PluralRecord::where(['id' => $id]);
			self::assertCount(1, $matches);
			self::assertSame($id, $matches[0]->id);

			$all = PluralRecord::all();
			self::assertCount(1, $all);
			self::assertSame($label, $all[0]->label);

			self::assertSame(1, PluralRecord::count());
			self::assertSame(1, PluralRecord::count(['id' => $id]));

			$found->label = 'Changed record';

			self::assertTrue($found->save());

			self::assertSame('Changed record', PluralRecord::findOne(['id' => $id])?->label);

			self::assertTrue($found->delete());
			self::assertSame(0, PluralRecord::count());
			self::assertNull(PluralRecord::findOne(['id' => $id]));
		});
	}

	/**
	 * Verify that native reads support models representing only
	 * a subset of an existing physical table.
	 *
	 * The fixture uses the existing dedicated schema without DDL.
	 */
	public function testNativeModelProjectionOmitsUndeclaredPhysicalFields(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$label = 'Native projection contract';

			$record = PluralRecord::create([
				'label' => $label
			]);

			self::assertTrue($record->save());
			self::assertNotNull($record->id);

			$id = $record->id;

			$expected = [
				'id' => $id,
				'created_at' => $record->created_at,
				'updated_at' => $record->updated_at
			];

			$results = [
				[ProjectedRecord::findOne(['id' => $id])],
				[ProjectedRecord::findOneFresh(['id' => $id])],
				ProjectedRecord::where(['id' => $id]),
				ProjectedRecord::where([]),
				ProjectedRecord::all()
			];

			foreach ($results as $models) {
				self::assertCount(1, $models);

				self::assertInstanceOf(ProjectedRecord::class, $models[0]);

				self::assertSame($expected, $models[0]->toArray());

				self::assertArrayNotHasKey('label', $models[0]->getModel()['fields']);
			}

			self::assertSame(1, ProjectedRecord::count());

			self::assertSame(1, ProjectedRecord::count(['id' => $id]));

			$complete = PluralRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(PluralRecord::class, $complete);

			self::assertSame($label, $complete->label);

			self::assertTrue($record->delete());

			self::assertSame(0, ProjectedRecord::count());
			self::assertSame([], ProjectedRecord::all());

			self::assertTrue($pdo->inTransaction());
		}, 3);
	}

	/**
	 * Verify native DATETIME(3) persistence using global timestamp precision.
	 *
	 * @return void
	 */
	public function testMillisecondTimestampRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$record = PluralRecord::create([
				'label' => 'Millisecond contract'
			]);

			self::assertTrue($record->save());

			self::assertNotNull($record->id);
			self::assertIsString($record->created_at);

			self::assertSame($record->created_at, $record->updated_at);

			self::assertMatchesRegularExpression(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/D',
				$record->created_at
			);

			$id = $record->id;
			$created_at = $record->created_at;

			$statement = $pdo->prepare(
				'SELECT created_at, updated_at ' . 'FROM `orm_contract_records` ' . 'WHERE id = :id'
			);

			$statement->execute([
				':id' => $id
			]);

			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertSame(
				[
					'created_at' => $record->created_at,
					'updated_at' => $record->updated_at
				],
				$row
			);

			$found = PluralRecord::findOne([
				'id' => $id,
				'created_at' => $created_at . '000'
			]);

			self::assertInstanceOf(PluralRecord::class, $found);

			self::assertSame($created_at, $found->created_at);

			self::assertSame(
				1,
				PluralRecord::count([
					'created_at' => $created_at . '000'
				])
			);

			self::assertCount(
				1,
				PluralRecord::where([
					'created_at' => $created_at
				])
			);

			self::assertCount(1, PluralRecord::all());

			$found->label = 'Updated millisecond record';

			self::assertTrue($found->save());

			$statement->execute([
				':id' => $id
			]);

			self::assertSame(
				[
					'created_at' => $created_at,
					'updated_at' => $found->updated_at
				],
				$statement->fetch(PDO::FETCH_ASSOC)
			);

			self::assertTrue($found->delete());

			self::assertSame(0, PluralRecord::count());
		}, 3);
	}

	/**
	 * Verify mixed DATETIME precisions, deterministic updates,
	 * dynamic defaults and soft deletion against native MariaDB.
	 *
	 * @return void
	 */
	public function testMixedTimestampPrecisionsRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$timezone = new DateTimeZone('UTC');

			$record = TimestampRecord::create([
				'label' => 'Mixed timestamp contract',
				'occurred_at' => '2026-12-23 23:59:59.12',
				'legacy_at' => '2026-12-23 23:59:59.000000'
			]);

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-31 23:59:59.999999', $timezone));

			self::assertTrue($record->save());

			self::assertNotNull($record->id);

			$id = $record->id;

			$expected = [
				'occurred_at' => '2026-12-23 23:59:59.120000',
				'legacy_at' => '2026-12-23 23:59:59',
				'received_at' => '2026-12-31 23:59:59.999',
				'created_at' => '2026-12-31 23:59:59.999',
				'updated_at' => '2026-12-31 23:59:59.999999',
				'deleted_at' => null
			];

			self::assertSame($expected, self::readTimestampRow($pdo, $id));

			$found = TimestampRecord::findOne([
				'id' => $id,
				'occurred_at' => '2026-12-23 23:59:59.12'
			]);

			self::assertInstanceOf(TimestampRecord::class, $found);

			foreach ($expected as $field_name => $value) {
				self::assertSame($value, $found->$field_name);
			}

			self::assertSame('999', $found->get('created_at', 'v'));

			self::assertSame('999999', $found->get('updated_at', 'u'));

			$found->setTimestampForTest(new DateTimeImmutable('2027-01-01 00:00:00.000123', $timezone));

			$found->label = 'Updated mixed timestamp contract';

			$found->occurred_at = '2027-01-01 00:00:00.1';

			self::assertTrue($found->save());

			$expected['occurred_at'] = '2027-01-01 00:00:00.100000';

			$expected['updated_at'] = '2027-01-01 00:00:00.000123';

			self::assertSame($expected, self::readTimestampRow($pdo, $id));

			// An unchanged save must not generate a new updated_at.
			$found->setTimestampForTest(new DateTimeImmutable('2027-01-01 00:00:01.123456', $timezone));

			self::assertTrue($found->save());

			self::assertSame($expected, self::readTimestampRow($pdo, $id));

			// Soft deletion uses the explicit precision of deleted_at.
			$found->setTimestampForTest(new DateTimeImmutable('2027-01-01 00:00:02.987654', $timezone));

			self::assertTrue($found->delete());

			$expected['deleted_at'] = '2027-01-01 00:00:02.987';

			self::assertSame($expected, self::readTimestampRow($pdo, $id));

			self::assertSame(
				1,
				TimestampRecord::count([
					'id' => $id,
					'deleted_at' => '2027-01-01 00:00:02.987000'
				])
			);

			$deleted = TimestampRecord::findOne([
				'id' => $id
			]);

			self::assertInstanceOf(TimestampRecord::class, $deleted);

			self::assertSame($expected['deleted_at'], $deleted->deleted_at);

			self::assertSame($expected['updated_at'], $deleted->updated_at);
		}, 6);
	}

	/**
	 * Read the native timestamp column values directly through PDO.
	 *
	 * @param PDO $pdo Active database connection.
	 * @param int $id Record identifier.
	 *
	 * @return array<string, mixed> Native database row.
	 */
	private static function readTimestampRow(PDO $pdo, int $id): array {
		$statement = $pdo->prepare(
			'SELECT occurred_at, legacy_at, received_at, ' .
				'created_at, updated_at, deleted_at ' .
				'FROM `orm_contract_timestamps` ' .
				'WHERE id = :id'
		);

		$statement->execute([
			':id' => $id
		]);

		$row = $statement->fetch(PDO::FETCH_ASSOC);

		self::assertIsArray($row);

		return $row;
	}

	/**
	 * Verify that native database values are not silently truncated
	 * when the model uses insufficient timestamp precision.
	 *
	 * @return void
	 */
	public function testIncompatiblePhysicalTimestampIsRejected(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$statement = $pdo->prepare(
				'INSERT INTO `orm_contract_records` ' .
					'(`label`, `created_at`, `updated_at`) ' .
					'VALUES (:label, :created_at, :updated_at)'
			);

			self::assertTrue(
				$statement->execute([
					':label' => 'Incompatible precision',
					':created_at' => '2026-12-23 10:34:12.347',
					':updated_at' => '2026-12-23 10:34:12.000'
				])
			);

			$id = (int) $pdo->lastInsertId();

			try {
				PluralRecord::findOne([
					'id' => $id
				]);

				self::fail('Non-representable timestamp was expected to be rejected.');
			} catch (UnexpectedValueException $e) {
				self::assertStringContainsString("DATETIME field 'created_at'", $e->getMessage());

				self::assertStringContainsString('precision 0', $e->getMessage());
			}

			self::assertSame(
				1,
				PluralRecord::count([
					'id' => $id
				])
			);
		}, 0);
	}

	/**
	 * Prove composite-key insertion, reads, updates and deletion on MariaDB.
	 *
	 * @return void
	 */
	public function testCompositePrimaryKeyCrud(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$record = MembershipRecord::create([
				'tenant_id' => 19,
				'code' => 'A-ñ',
				'label' => 'Original'
			]);

			self::assertTrue($record->save());
			self::assertSame(19, $record->tenant_id);
			self::assertSame('A-ñ', $record->code);

			$conditions = [
				'tenant_id' => 19,
				'code' => 'A-ñ'
			];

			$found = MembershipRecord::findOne($conditions);
			self::assertInstanceOf(MembershipRecord::class, $found);
			self::assertSame('Original', $found->label);
			self::assertSame(1, MembershipRecord::count($conditions));

			$record->label = 'Updated';
			self::assertTrue($record->save());

			self::assertSame('Updated', MembershipRecord::findOne($conditions)?->label);

			self::assertTrue($record->delete());
			self::assertSame(0, MembershipRecord::count($conditions));
			self::assertNull(MembershipRecord::findOne($conditions));
		});
	}

	/**
	 * Verify that native MariaDB metadata preserves timestamp precision
	 * when generating model definitions.
	 *
	 * @return void
	 */
	public function testNativeReverseTimestampMetadata(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$method = new ReflectionMethod($task, 'getColumns');

			$columns = $method->invoke($task, 'orm_contract_timestamps');

			self::assertIsArray($columns);
			self::assertCount(8, $columns);

			$fields = array_column($columns, null, 'name');

			$expected = [
				'occurred_at' => ['OField', 6],
				'legacy_at' => ['OField', 0],
				'received_at' => ['OField', 3],
				'created_at' => ['OCreatedAt', 3],
				'updated_at' => ['OUpdatedAt', 6],
				'deleted_at' => ['ODeletedAt', 3]
			];

			foreach ($expected as $name => [$decorator, $precision]) {
				self::assertSame($decorator, $fields[$name]['decorator']);

				self::assertSame($precision, $fields[$name]['timestamp_precision']);
			}

			self::assertSame(OField::CURRENT_TIMESTAMP, $fields['received_at']['default']);

			self::assertFalse($fields['received_at']['nullable']);

			self::assertTrue($fields['legacy_at']['nullable']);
		}, 1);
	}

	/**
	 * Update a synthetic membership row using native PDO.
	 *
	 * @param PDO $pdo Active database connection.
	 * @param array{tenant_id: int, code: string} $conditions Primary key.
	 * @param string $label New record label.
	 *
	 * @return void
	 */
	private function updateMembershipLabel(PDO $pdo, array $conditions, string $label): void {
		$statement = $pdo->prepare(
			'UPDATE `orm_contract_memberships` ' .
				'SET `label` = :label ' .
				'WHERE `tenant_id` = :tenant_id ' .
				'AND `code` = :code'
		);

		self::assertTrue($statement->execute([...$conditions, 'label' => $label]));

		self::assertSame(1, $statement->rowCount());
	}

	/**
	 * Execute a native test with a single explicitly authorized
	 * committed membership fixture.
	 *
	 * The fixture is removed by its complete primary key, even
	 * when the test body fails.
	 *
	 * @param callable(PDO, array{tenant_id: int, code: string}): void $test Test body.
	 *
	 * @return void
	 */
	private function withCommittedMembership(callable $test): void {
		$this->withAuthorizedDatabase(function (PDO $pdo) use ($test): void {
			self::assertFalse($pdo->inTransaction());

			self::assertSame(1, (int) $pdo->query('SELECT @@autocommit')->fetchColumn());

			$conditions = [
				'tenant_id' => 15015,
				'code' => 'ofw-s15-' . bin2hex(random_bytes(8))
			];

			try {
				$statement = $pdo->prepare(
					'INSERT INTO `orm_contract_memberships` ' .
						'(`tenant_id`, `code`, `label`, ' .
						'`created_at`, `updated_at`) ' .
						'VALUES (:tenant_id, :code, :label, ' .
						':created_at, :updated_at)'
				);

				self::assertTrue(
					$statement->execute([
						...$conditions,
						'label' => 'S15 original',
						'created_at' => '2026-12-23 10:34:12.000',
						'updated_at' => '2026-12-23 10:34:12.000'
					])
				);

				self::assertSame(1, $statement->rowCount());

				OModel::invalidateResultsCache();

				$test($pdo, $conditions);
			} finally {
				try {
					if ($pdo->inTransaction()) {
						self::assertTrue($pdo->rollBack());
					}

					$statement = $pdo->prepare(
						'DELETE FROM `orm_contract_memberships` ' .
							'WHERE `tenant_id` = :tenant_id ' .
							'AND `code` = :code'
					);

					self::assertTrue($statement->execute($conditions));

					$verification = $pdo->prepare(
						'SELECT COUNT(*) FROM `orm_contract_memberships` ' .
							'WHERE `tenant_id` = :tenant_id ' .
							'AND `code` = :code'
					);

					self::assertTrue($verification->execute($conditions));

					self::assertSame(0, (int) $verification->fetchColumn());
				} finally {
					OModel::invalidateResultsCache();
				}
			}
		}, rollback_only: false);
	}

	/**
	 * Execute a native cache test with an authorized committed
	 * generated-column fixture.
	 *
	 * The fixture uses an explicit primary key so its cleanup
	 * never depends on recovering an auto-increment identity.
	 *
	 * @param callable(PDO, int): void $test Test callback.
	 *
	 * @return void
	 */
	private function withCommittedGeneratedRecord(callable $test): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo) use ($test): void {
			self::assertFalse($pdo->inTransaction());

			self::assertSame(1, (int) $pdo->query('SELECT @@autocommit')->fetchColumn());

			$id = 1;

			try {
				$statement = $pdo->prepare(
					'INSERT INTO `orm_contract_generated_records` ' .
						'(`id`, `quantity`, `unit_price`, `label`, ' .
						'`created_at`, `updated_at`) ' .
						'VALUES (:id, :quantity, :unit_price, :label, ' .
						':created_at, :updated_at)'
				);

				self::assertTrue(
					$statement->execute([
						':id' => $id,
						':quantity' => 2,
						':unit_price' => '5.2500',
						':label' => 'S03 cache fixture 🚀',
						':created_at' => '2026-12-29 12:00:00.123',
						':updated_at' => '2026-12-29 12:00:00.123'
					])
				);

				self::assertSame(1, $statement->rowCount());

				OModel::invalidateResultsCache();

				$test($pdo, $id);
			} finally {
				try {
					if ($pdo->inTransaction()) {
						self::assertTrue($pdo->rollBack());
					}

					$delete = $pdo->prepare(
						'DELETE FROM `orm_contract_generated_records` ' . 'WHERE id = :id'
					);

					self::assertTrue(
						$delete->execute([
							':id' => $id
						])
					);

					$verification = $pdo->prepare(
						'SELECT COUNT(*) ' . 'FROM `orm_contract_generated_records` ' . 'WHERE id = :id'
					);

					self::assertTrue(
						$verification->execute([
							':id' => $id
						])
					);

					self::assertSame(0, (int) $verification->fetchColumn());
				} finally {
					OModel::invalidateResultsCache();
				}
			}
		}, rollback_only: false);
	}

	/**
	 * Modify a generated-column fixture outside ORM persistence.
	 *
	 * @param PDO $pdo Active database connection.
	 * @param int $id Fixture identifier.
	 * @param int $quantity New quantity.
	 * @param int $revision New managed revision.
	 *
	 * @return void
	 */
	private static function updateGeneratedCacheFixture(
		PDO $pdo,
		int $id,
		int $quantity,
		int $revision
	): void {
		$statement = $pdo->prepare(
			'UPDATE `orm_contract_generated_records` ' .
				'SET quantity = :quantity, ' .
				'managed_revision = :revision ' .
				'WHERE id = :id'
		);

		self::assertTrue(
			$statement->execute([
				':quantity' => $quantity,
				':revision' => $revision,
				':id' => $id
			])
		);

		self::assertSame(1, $statement->rowCount());
	}

	/**
	 * Verify that transactional ORM reads immediately observe
	 * native PDO writes made inside the same transaction.
	 *
	 * @return void
	 */
	public function testNativeTransactionalReadsObserveDirectWrites(): void {
		$this->withAuthorizedDatabase(function (PDO $pdo): void {
			$conditions = [
				'tenant_id' => 15015,
				'code' => 'ofw-s15-transaction'
			];

			$record = MembershipRecord::create([...$conditions, 'label' => 'Original transaction value']);

			self::assertTrue($record->save());

			self::assertTrue($pdo->inTransaction());

			self::assertSame(
				'Original transaction value',
				MembershipRecord::findOne($conditions)?->label
			);

			$this->updateMembershipLabel($pdo, $conditions, 'First native update');

			self::assertSame('First native update', MembershipRecord::findOne($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Second native update');

			$records = MembershipRecord::where($conditions, ['cache' => true]);

			self::assertCount(1, $records);
			self::assertSame('Second native update', $records[0]->label);
		});
	}

	/**
	 * Verify native result cache controls after direct PDO writes.
	 *
	 * @return void
	 */
	public function testNativeResultCacheDirectWritesAndPolicyChanges(): void {
		$this->withCommittedMembership(function (PDO $pdo, array $conditions): void {
			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			self::assertTrue($config->getOrmResultsCacheEnabled());

			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Direct PDO update');

			/*
			 * Legacy cached reads do not automatically detect
			 * external database writes.
			 */
			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			self::assertSame('Direct PDO update', MembershipRecord::findOneFresh($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'After fresh read');

			/*
			 * The fresh read must not have populated the cache.
			 */
			self::assertSame('After fresh read', MembershipRecord::findOne($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Fresh where value');

			$records = MembershipRecord::where($conditions, ['cache' => false]);

			self::assertCount(1, $records);
			self::assertSame('Fresh where value', $records[0]->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Fresh all value');

			$records = MembershipRecord::all([
				'cache' => false
			]);

			self::assertCount(1, $records);
			self::assertSame('Fresh all value', $records[0]->label);

			/*
			 * Populate the result cache before testing
			 * explicit invalidation.
			 */
			self::assertSame('Fresh all value', MembershipRecord::findOne($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Explicit invalidation value');

			OModel::invalidateResultsCache();

			self::assertSame(
				'Explicit invalidation value',
				MembershipRecord::findOne($conditions)?->label
			);

			$config->setOrmResultsCacheEnabled(false);

			$this->updateMembershipLabel($pdo, $conditions, 'Disabled cache first value');

			self::assertSame(
				'Disabled cache first value',
				MembershipRecord::findOne($conditions)?->label
			);

			$this->updateMembershipLabel($pdo, $conditions, 'Disabled cache second value');

			self::assertSame(
				'Disabled cache second value',
				MembershipRecord::findOne($conditions)?->label
			);

			$config->setOrmResultsCacheEnabled(true);

			$this->updateMembershipLabel($pdo, $conditions, 'Reenabled cache value');

			self::assertSame('Reenabled cache value', MembershipRecord::findOne($conditions)?->label);
		});
	}

	/**
	 * Verify fresh reads and result cache isolation using two
	 * independent native MariaDB connections.
	 *
	 * @return void
	 */
	public function testNativeResultCacheIndependentConnection(): void {
		$this->withCommittedMembership(function (PDO $pdo, array $conditions): void {
			$core = $GLOBALS['core'];
			$config = $core->config;

			$primary_container = $core->db_container;
			$secondary_container = new ODBContainer();

			$secondary_pdo = null;

			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			try {
				$connection = $secondary_container->getConnection(
					$config->getDB('driver'),
					$config->getDB('host'),
					$config->getDB('user'),
					$config->getDB('pass'),
					$config->getDB('name'),
					$config->getDB('charset')
				);

				$secondary_pdo = $connection['link'];

				self::assertNotSame($pdo, $secondary_pdo);

				self::assertNotSame(
					(int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
					(int) $secondary_pdo->query('SELECT CONNECTION_ID()')->fetchColumn()
				);

				self::assertSame(self::DATABASE, $secondary_pdo->query('SELECT DATABASE()')->fetchColumn());

				self::assertSame(
					'ofw10_orm_test@localhost',
					$secondary_pdo->query('SELECT CURRENT_USER()')->fetchColumn()
				);

				self::assertSame(1, (int) $secondary_pdo->query('SELECT @@autocommit')->fetchColumn());

				$secondary_pdo->exec("SET time_zone = '+00:00'");

				self::assertTrue($secondary_pdo->beginTransaction());

				$this->updateMembershipLabel($secondary_pdo, $conditions, 'Independent committed value');

				self::assertTrue($secondary_pdo->commit());

				/*
				 * The first connection still has its
				 * original cached row.
				 */
				self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

				self::assertSame(
					'Independent committed value',
					MembershipRecord::findOneFresh($conditions)?->label
				);

				/*
				 * Populate the primary connection cache again.
				 */
				self::assertSame(
					'Independent committed value',
					MembershipRecord::findOne($conditions)?->label
				);

				$this->updateMembershipLabel($secondary_pdo, $conditions, 'Secondary connection value');

				self::assertSame(
					'Independent committed value',
					MembershipRecord::findOne($conditions)?->label
				);

				/*
				 * Switch the active ORM connection without
				 * explicitly invalidating cached results.
				 */
				$core->db_container = $secondary_container;

				self::assertSame($secondary_pdo, ODB::getInstance());

				self::assertSame(
					'Secondary connection value',
					MembershipRecord::findOne($conditions)?->label
				);

				$this->updateMembershipLabel($secondary_pdo, $conditions, 'Value after switching back');

				$core->db_container = $primary_container;

				self::assertSame($pdo, ODB::getInstance());

				self::assertSame(
					'Value after switching back',
					MembershipRecord::findOne($conditions)?->label
				);
			} finally {
				$core->db_container = $primary_container;

				try {
					if ($secondary_pdo !== null && $secondary_pdo->inTransaction()) {
						self::assertTrue($secondary_pdo->rollBack());
					}
				} finally {
					$secondary_container->closeAllConnections();
					OModel::invalidateResultsCache();
				}
			}
		});
	}

	/**
	 * Verify that transactional results cannot survive
	 * either rollback or commit in the ORM result cache.
	 *
	 * @return void
	 */
	public function testNativeResultCacheAfterCommitAndRollback(): void {
		$this->withCommittedMembership(function (PDO $pdo, array $conditions): void {
			/*
			 * Populate the cache outside a transaction.
			 */
			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			self::assertTrue($pdo->beginTransaction());

			$this->updateMembershipLabel($pdo, $conditions, 'First uncommitted value');

			self::assertSame('First uncommitted value', MembershipRecord::findOne($conditions)?->label);

			$this->updateMembershipLabel($pdo, $conditions, 'Second uncommitted value');

			self::assertSame('Second uncommitted value', MembershipRecord::findOne($conditions)?->label);

			self::assertTrue($pdo->rollBack());

			/*
			 * No result obtained inside the reverted
			 * transaction may survive in the cache.
			 */
			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			self::assertTrue($pdo->beginTransaction());

			$this->updateMembershipLabel($pdo, $conditions, 'Value before commit');

			self::assertSame('Value before commit', MembershipRecord::findOne($conditions)?->label);

			self::assertTrue($pdo->commit());

			/*
			 * Change the committed value before performing
			 * another ordinary ORM read.
			 *
			 * This demonstrates that the transactional
			 * result was not cached before commit.
			 */
			$this->updateMembershipLabel($pdo, $conditions, 'Value after commit');

			self::assertSame('Value after commit', MembershipRecord::findOne($conditions)?->label);
		});
	}

	/**
	 * Execute one test against a dedicated MariaDB schema under an explicit
	 * authorization flag, with an exclusive advisory lock and rollback.
	 *
	 * @param callable(PDO): void $test Test body using native OFW's PDO.
	 * @param int $timestamp_precision Global automatic timestamp precision.
	 * @param bool $rollback_only Whether the test must run inside a rollback-only transaction.
	 *
	 * @return void
	 *
	 * @throws JsonException If the private configuration is malformed.
	 * @throws RuntimeException If authorization or schema guards fail.
	 */
	private function withAuthorizedDatabase(
		callable $test,
		int $timestamp_precision = 0,
		bool $rollback_only = true
	): void {
		if (getenv('OFW_ORM_S05_ENABLE') !== 'I_ALLOW_TEST_WRITES') {
			self::markTestSkipped(
				'MariaDB acceptance requires explicit OFW_ORM_S05_ENABLE authorization.'
			);
		}

		if (
			!$rollback_only &&
			getenv('OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES') !== 'I_ALLOW_COMMITTED_TEST_ROWS'
		) {
			self::markTestSkipped(
				'S15 acceptance requires explicit authorization for committed test fixtures.'
			);
		}

		$private_file = getenv('OFW_ORM_S05_CONFIG');

		if (!is_string($private_file) || !is_file($private_file)) {
			throw new RuntimeException('OFW_ORM_S05_CONFIG must point to an existing private JSON file.');
		}

		$private_realpath = realpath($private_file);
		$repository_root = realpath(dirname(__DIR__, 3));

		if (
			$private_realpath === false ||
			($repository_root !== false &&
				($private_realpath === $repository_root ||
					str_starts_with($private_realpath, $repository_root . DIRECTORY_SEPARATOR)))
		) {
			throw new RuntimeException('MariaDB credentials must be stored outside the repository.');
		}

		$json = file_get_contents($private_realpath);

		if ($json === false) {
			throw new RuntimeException('Cannot read private MariaDB test configuration.');
		}

		$credentials = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

		if (
			!is_array($credentials) ||
			($credentials['database'] ?? null) !== self::DATABASE ||
			!in_array($credentials['host'] ?? null, ['localhost', '127.0.0.1'], true) ||
			($credentials['user'] ?? null) !== 'ofw10_orm_test' ||
			($credentials['host'] ?? null) !== 'localhost' ||
			!is_string($credentials['user'] ?? null) ||
			$credentials['user'] === '' ||
			!is_string($credentials['password'] ?? null) ||
			$credentials['password'] === ''
		) {
			throw new RuntimeException('Unsafe or incomplete MariaDB test connection configuration.');
		}

		$project = new TemporaryProject();

		$had_core = array_key_exists('core', $GLOBALS);
		$previous_core = $GLOBALS['core'] ?? null;
		$previous_timezone = date_default_timezone_get();

		$core_installed = false;
		$lock_acquired = false;
		$schema_verified = false;
		$pdo = null;

		try {
			$config = new OConfig($project->getBasePath());

			$config->setDB('driver', 'mysql');
			$config->setDB('host', $credentials['host']);
			$config->setDB('user', $credentials['user']);
			$config->setDB('pass', $credentials['password']);
			$config->setDB('name', self::DATABASE);
			$config->setDB('charset', 'utf8mb4');
			$config->setOrmTimestampPrecision($timestamp_precision);

			$GLOBALS['core'] = (object) [
				'config' => $config,
				'db_container' => new ODBContainer()
			];
			$core_installed = true;

			date_default_timezone_set('UTC');

			$pdo = ODB::getInstance();

			self::assertSame(self::DATABASE, $pdo->query('SELECT DATABASE()')->fetchColumn());

			$effective_account = $pdo->query('SELECT CURRENT_USER()')->fetchColumn();

			if ($effective_account !== 'ofw10_orm_test@localhost') {
				throw new RuntimeException(
					'Unexpected effective MariaDB account for ORM acceptance tests.'
				);
			}

			self::assertStringContainsString(
				'MariaDB',
				(string) $pdo->query('SELECT VERSION()')->fetchColumn()
			);

			$pdo->exec("SET time_zone = '+00:00'");

			$lock = $pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)");

			if ((int) $lock->fetchColumn() !== 1) {
				throw new RuntimeException('The exclusive MariaDB ORM contract lock is already held.');
			}

			$lock_acquired = true;

			$this->assertDedicatedSchema($pdo);

			$schema_verified = true;

			OModel::invalidateResultsCache();

			if ($rollback_only) {
				self::assertTrue($pdo->beginTransaction());
			}

			$test($pdo);

			if ($rollback_only) {
				self::assertTrue($pdo->rollBack());
			}

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_json_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_memberships`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_timestamps`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_text_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_unsigned_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_numeric_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_generated_records`')->fetchColumn()
			);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_schema__Records`')->fetchColumn()
			);
		} finally {
			try {
				if ($pdo !== null && $pdo->inTransaction()) {
					self::assertTrue($pdo->rollBack());
				}

				if ($pdo !== null && $schema_verified) {
					$this->assertDedicatedSchema($pdo);
				}
			} finally {
				try {
					if ($pdo !== null && $lock_acquired) {
						$pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')");
					}
				} finally {
					if ($core_installed) {
						$GLOBALS['core']->db_container->closeAllConnections();
						OModel::invalidateResultsCache();
					}

					if ($had_core) {
						$GLOBALS['core'] = $previous_core;
					} else {
						unset($GLOBALS['core']);
					}

					date_default_timezone_set($previous_timezone);
					$project->remove();
				}
			}
		}
	}

	/**
	 * Verify the identity and safety settings of a native
	 * MariaDB session used for concurrent transaction tests.
	 *
	 * @param PDO $pdo Native database connection.
	 *
	 * @return int Verified MariaDB connection identifier.
	 */
	private static function assertConcurrentSession(PDO $pdo): int {
		self::assertSame('mysql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

		self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));

		self::assertFalse((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));

		self::assertSame(self::DATABASE, $pdo->query('SELECT DATABASE()')->fetchColumn());

		self::assertSame(
			'ofw10_orm_test@localhost',
			$pdo->query('SELECT CURRENT_USER()')->fetchColumn()
		);

		self::assertStringContainsString(
			'MariaDB',
			(string) $pdo->query('SELECT VERSION()')->fetchColumn()
		);

		self::assertSame(1, (int) $pdo->query('SELECT @@SESSION.autocommit')->fetchColumn());

		self::assertSame(1, (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn());

		self::assertSame(
			1,
			(int) $pdo->query('SELECT @@SESSION.check_constraint_checks')->fetchColumn()
		);

		$connection_id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

		self::assertGreaterThan(0, $connection_id);

		return $connection_id;
	}

	/**
	 * Configure bounded lock waits for an authorized
	 * native MariaDB test session.
	 *
	 * These settings apply exclusively to the current
	 * database session and do not modify server defaults.
	 *
	 * @param PDO $pdo Authorized native database connection.
	 *
	 * @return void
	 */
	private static function configureConcurrentSession(PDO $pdo): void {
		$transaction_active = $pdo->inTransaction();

		self::assertNotFalse($pdo->exec("SET SESSION time_zone = '+00:00'"));

		self::assertNotFalse($pdo->exec('SET SESSION innodb_lock_wait_timeout = 1'));

		self::assertNotFalse($pdo->exec('SET SESSION lock_wait_timeout = 3'));

		self::assertSame('+00:00', $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn());

		self::assertSame(
			1,
			(int) $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn()
		);

		self::assertSame(3, (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn());

		self::assertSame($transaction_active, $pdo->inTransaction());
	}

	/**
	 * Execute a native test with two independently authorized
	 * MariaDB connections under the existing exclusive test lock.
	 *
	 * The primary connection remains registered as the framework
	 * default connection. The secondary connection is available
	 * exclusively through the supplied callback.
	 *
	 * No test fixtures may exist before the secondary connection
	 * has completed all identity and schema checks.
	 *
	 * @param callable(PDO, PDO): void $test Test callback.
	 * @param int $timestamp_precision Global timestamp precision.
	 * @param bool $rollback_only Whether the primary connection
	 *                            starts with an active transaction.
	 *
	 * @return void
	 */
	private function withAuthorizedIndependentDatabase(
		callable $test,
		int $timestamp_precision = 0,
		bool $rollback_only = true
	): void {
		$this->withAuthorizedDatabase(
			function (PDO $primary) use ($test, $rollback_only): void {
				$core = $GLOBALS['core'];
				$config = $core->config;
				$primary_container = $core->db_container;

				self::assertInstanceOf(OConfig::class, $config);

				self::assertInstanceOf(ODBContainer::class, $primary_container);

				self::assertSame($primary, ODB::getInstance());

				self::assertSame($rollback_only, $primary->inTransaction());

				self::assertSame('mysql', $config->getDB('driver'));
				self::assertSame('localhost', $config->getDB('host'));
				self::assertSame('ofw10_orm_test', $config->getDB('user'));
				self::assertSame(self::DATABASE, $config->getDB('name'));
				self::assertSame('utf8mb4', $config->getDB('charset'));

				if ($config->getDB('pass') === '') {
					throw new RuntimeException('The authorized test database password is unavailable.');
				}

				$primary_id = self::assertConcurrentSession($primary);

				self::assertSame(
					$primary_id,
					(int) $primary->query("SELECT IS_USED_LOCK('" . self::LOCK_NAME . "')")->fetchColumn()
				);

				self::configureConcurrentSession($primary);

				$secondary_container = new ODBContainer();

				$secondary = null;
				$secondary_authorized = false;

				try {
					$connection = $secondary_container->getConnection(
						$config->getDB('driver'),
						$config->getDB('host'),
						$config->getDB('user'),
						$config->getDB('pass'),
						$config->getDB('name'),
						$config->getDB('charset')
					);

					$secondary = $connection['link'];

					self::assertNotSame($primary, $secondary);

					$secondary_id = self::assertConcurrentSession($secondary);

					self::assertNotSame($primary_id, $secondary_id);

					self::assertFalse($secondary->inTransaction());

					/*
					 * Both sessions must observe the same exclusive
					 * advisory lock owned by the primary connection.
					 */
					self::assertSame(
						$primary_id,
						(int) $secondary->query("SELECT IS_USED_LOCK('" . self::LOCK_NAME . "')")->fetchColumn()
					);

					$secondary_authorized = true;

					self::configureConcurrentSession($secondary);

					/*
					 * Validate the complete dedicated schema before
					 * allowing the test callback to perform operations.
					 */
					$this->assertDedicatedSchema($secondary);

					self::assertSame($primary, ODB::getInstance());

					self::assertSame($rollback_only, $primary->inTransaction());

					self::assertFalse($secondary->inTransaction());

					OModel::invalidateResultsCache();

					$test($primary, $secondary);

					self::assertSame($core, $GLOBALS['core'] ?? null);

					self::assertSame($config, $core->config);

					self::assertSame($primary_container, $core->db_container);

					self::assertSame($primary, ODB::getInstance());

					self::assertSame(
						$primary_id,
						(int) $primary->query("SELECT IS_USED_LOCK('" . self::LOCK_NAME . "')")->fetchColumn()
					);
				} finally {
					/*
					 * Restore the primary framework context before
					 * the outer authorization helper performs cleanup.
					 */
					$GLOBALS['core'] = $core;
					$core->config = $config;
					$core->db_container = $primary_container;

					try {
						if ($secondary_authorized && $secondary !== null && $secondary->inTransaction()) {
							self::assertTrue($secondary->rollBack());

							self::assertFalse($secondary->inTransaction());
						}
					} finally {
						$secondary_container->closeAllConnections();

						OModel::invalidateResultsCache();
					}
				}
			},
			timestamp_precision: $timestamp_precision,
			rollback_only: $rollback_only
		);
	}

	/**
	 * Execute a native locking test using an explicitly
	 * authorized committed record and two independent connections.
	 *
	 * The record is inserted with a known primary key so its
	 * cleanup never depends on recovering an insert identity.
	 *
	 * @param callable(PDO, PDO, int): void $test Test callback.
	 *
	 * @return void
	 */
	private function withCommittedLockingRecord(callable $test): void {
		$this->withAuthorizedIndependentDatabase(
			static function (PDO $primary, PDO $secondary) use ($test): void {
				self::assertFalse($primary->inTransaction());
				self::assertFalse($secondary->inTransaction());

				self::assertSame(1, (int) $primary->query('SELECT @@SESSION.autocommit')->fetchColumn());

				$id = self::LOCK_RECORD_ID;

				try {
					$statement = $primary->prepare(
						'INSERT INTO `orm_contract_records` ' .
							'(`id`, `label`, `created_at`, `updated_at`) ' .
							'VALUES (:id, :label, :created_at, :updated_at)'
					);

					self::assertTrue(
						$statement->execute([
							':id' => $id,
							':label' => self::LOCK_RECORD_ORIGINAL,
							':created_at' => '2026-01-01 10:00:00.123',
							':updated_at' => '2026-01-01 10:00:00.123'
						])
					);

					self::assertSame(1, $statement->rowCount());

					/*
					 * The committed fixture must be visible from
					 * the independent connection before testing locks.
					 */
					$verification = $secondary->prepare(
						'SELECT `label` FROM `orm_contract_records` ' . 'WHERE `id` = :id'
					);

					self::assertTrue($verification->execute([':id' => $id]));

					self::assertSame(self::LOCK_RECORD_ORIGINAL, $verification->fetchColumn());

					$verification->closeCursor();

					OModel::invalidateResultsCache();

					$test($primary, $secondary, $id);
				} finally {
					try {
						/*
						 * Both transactions must be finalized before
						 * removing the committed fixture.
						 */
						try {
							if ($secondary->inTransaction()) {
								self::assertTrue($secondary->rollBack());
							}
						} finally {
							if ($primary->inTransaction()) {
								self::assertTrue($primary->rollBack());
							}
						}

						self::assertFalse($secondary->inTransaction());
						self::assertFalse($primary->inTransaction());

						$delete = $primary->prepare('DELETE FROM `orm_contract_records` ' . 'WHERE `id` = :id');

						self::assertTrue($delete->execute([':id' => $id]));

						/*
						 * Both connections must observe the removal
						 * of the committed test fixture.
						 */
						foreach ([$primary, $secondary] as $connection) {
							$verification = $connection->prepare(
								'SELECT COUNT(*) ' . 'FROM `orm_contract_records` ' . 'WHERE `id` = :id'
							);

							self::assertTrue($verification->execute([':id' => $id]));

							self::assertSame(0, (int) $verification->fetchColumn());

							$verification->closeCursor();
						}
					} finally {
						OModel::invalidateResultsCache();
					}
				}
			},
			timestamp_precision: 3,
			rollback_only: false
		);
	}

	/**
	 * Execute a native atomicity test involving a regular
	 * model and a generated-column model.
	 *
	 * Both fixtures use a known primary key and are removed
	 * independently after the test completes.
	 *
	 * @param callable(PDO, PDO, int): void $test Test callback.
	 *
	 * @return void
	 */
	private function withCommittedAtomicityRecords(callable $test): void {
		$this->withCommittedLockingRecord(static function (PDO $primary, PDO $secondary, int $id) use (
			$test
		): void {
			self::assertFalse($primary->inTransaction());
			self::assertFalse($secondary->inTransaction());

			/*
			 * Use committed reads on the observer connection
			 * independently of the server's default isolation level.
			 */
			self::assertNotFalse(
				$secondary->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED')
			);

			try {
				$statement = $primary->prepare(
					'INSERT INTO `orm_contract_generated_records` ' .
						'(`id`, `quantity`, `unit_price`, `label`, ' .
						'`created_at`, `updated_at`) ' .
						'VALUES (:id, :quantity, :unit_price, :label, ' .
						':created_at, :updated_at)'
				);

				self::assertTrue(
					$statement->execute([
						':id' => $id,
						':quantity' => 2,
						':unit_price' => '5.2500',
						':label' => 'S04 atomicity fixture',
						':created_at' => '2026-01-01 10:00:00.123',
						':updated_at' => '2026-01-01 10:00:00.123'
					])
				);

				self::assertSame(1, $statement->rowCount());

				$row = self::readGeneratedRow($secondary, $id);

				self::assertSame('10.5000', $row['stored_amount']);

				OModel::invalidateResultsCache();

				$test($primary, $secondary, $id);
			} finally {
				try {
					try {
						if ($secondary->inTransaction()) {
							self::assertTrue($secondary->rollBack());
						}
					} finally {
						if ($primary->inTransaction()) {
							self::assertTrue($primary->rollBack());
						}
					}

					self::assertFalse($primary->inTransaction());
					self::assertFalse($secondary->inTransaction());

					$delete = $primary->prepare(
						'DELETE FROM `orm_contract_generated_records` ' . 'WHERE `id` = :id'
					);

					self::assertTrue($delete->execute([':id' => $id]));

					foreach ([$primary, $secondary] as $connection) {
						$verification = $connection->prepare(
							'SELECT COUNT(*) ' . 'FROM `orm_contract_generated_records` ' . 'WHERE `id` = :id'
						);

						self::assertTrue($verification->execute([':id' => $id]));

						self::assertSame(0, (int) $verification->fetchColumn());

						$verification->closeCursor();
					}
				} finally {
					OModel::invalidateResultsCache();
				}
			}
		});
	}

	/**
	 * Read an ordinary fixture directly through PDO without
	 * requesting an exclusive database lock.
	 *
	 * @param PDO $pdo Database connection.
	 * @param int $id Fixture identifier.
	 *
	 * @return string Persisted record label.
	 */
	private static function readNativePluralLabel(PDO $pdo, int $id): string {
		$statement = $pdo->prepare('SELECT `label` FROM `orm_contract_records` ' . 'WHERE `id` = :id');

		self::assertTrue($statement->execute([':id' => $id]));

		$label = $statement->fetchColumn();

		$statement->closeCursor();

		self::assertIsString($label);

		return $label;
	}

	/**
	 * Verify that a database operation fails because an
	 * incompatible InnoDB lock could not be acquired.
	 *
	 * @param callable(): mixed $operation Tested operation.
	 *
	 * @return void
	 */
	private static function assertNativeLockWaitTimeout(callable $operation): void {
		try {
			$operation();
		} catch (PDOException $exception) {
			self::assertSame('HY000', $exception->errorInfo[0] ?? null);

			self::assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));

			return;
		}

		self::fail('The database operation was expected to encounter a lock wait timeout.');
	}

	/**
	 * Read the locking fixture directly through a native
	 * SQL statement using an exclusive database lock.
	 *
	 * @param PDO $pdo Active database connection.
	 * @param int $id Fixture identifier.
	 *
	 * @return string Persisted record label.
	 */
	private static function readNativeLockedRecord(PDO $pdo, int $id): string {
		self::assertTrue($pdo->inTransaction());

		$statement = $pdo->prepare(
			'SELECT `label` FROM `orm_contract_records` ' . 'WHERE `id` = :id FOR UPDATE'
		);

		self::assertTrue($statement->execute([':id' => $id]));

		$label = $statement->fetchColumn();

		$statement->closeCursor();

		self::assertIsString($label);

		return $label;
	}

	/**
	 * Verify that an independent connection cannot acquire
	 * an incompatible lock or update a locked record.
	 *
	 * Each attempt uses a separate database transaction.
	 *
	 * @param PDO $secondary Independent database connection.
	 * @param int $id Fixture identifier.
	 * @param bool $write Whether to attempt an UPDATE.
	 *
	 * @return void
	 */
	private static function assertSecondaryLockConflict(PDO $secondary, int $id, bool $write): void {
		self::assertFalse($secondary->inTransaction());

		self::assertTrue($secondary->beginTransaction());

		try {
			self::assertNativeLockWaitTimeout(static function () use ($secondary, $id, $write): void {
				if ($write) {
					$statement = $secondary->prepare(
						'UPDATE `orm_contract_records` ' . 'SET `label` = :label WHERE `id` = :id'
					);

					self::assertTrue(
						$statement->execute([
							':label' => self::LOCK_RECORD_SECONDARY,
							':id' => $id
						])
					);

					return;
				}

				self::readNativeLockedRecord($secondary, $id);
			});
		} finally {
			if ($secondary->inTransaction()) {
				self::assertTrue($secondary->rollBack());
			}
		}

		self::assertFalse($secondary->inTransaction());
	}

	/**
	 * Acquire an ORM locking read, verify conflicting native
	 * operations and update the locked model.
	 *
	 * @param PDO $primary Framework-owned database connection.
	 * @param PDO $secondary Independent database connection.
	 * @param int $id Fixture identifier.
	 * @param string $operation ORM locking read operation.
	 *
	 * @return void
	 */
	private static function exerciseNativeOrmLock(
		PDO $primary,
		PDO $secondary,
		int $id,
		string $operation
	): void {
		self::assertSame($primary, ODB::getInstance());

		self::assertTrue($primary->inTransaction());
		self::assertFalse($secondary->inTransaction());

		$conditions = ['id' => $id];

		$records = match ($operation) {
			'findOne' => [PluralRecord::findOneForUpdate($conditions)],
			'where' => PluralRecord::where($conditions, [
				'order_by' => 'id#ASC',
				'limit' => 1,
				'offset' => 0,
				'for_update' => true,
				'cache' => true
			]),
			'all' => PluralRecord::all([
				'order_by' => 'id#ASC',
				'limit' => 1,
				'offset' => 0,
				'for_update' => true
			]),
			default => throw new RuntimeException('Unknown native locking read operation.')
		};

		self::assertCount(1, $records);

		$record = $records[0];

		self::assertInstanceOf(PluralRecord::class, $record);

		self::assertSame($id, $record->id);

		self::assertSame(self::LOCK_RECORD_ORIGINAL, $record->label);

		/*
		 * The ORM SELECT alone must have acquired the lock.
		 * No ORM write has been performed yet.
		 */
		self::assertSecondaryLockConflict($secondary, $id, false);

		self::assertTrue($primary->inTransaction());

		self::assertSecondaryLockConflict($secondary, $id, true);

		self::assertTrue($primary->inTransaction());

		/*
		 * The primary transaction must still be able to
		 * update the record that it previously locked.
		 */
		$record->label = self::LOCK_RECORD_UPDATED;

		self::assertTrue($record->save());

		self::assertTrue($primary->inTransaction());

		self::assertSame(self::LOCK_RECORD_UPDATED, PluralRecord::findOne(['id' => $id])?->label);
	}

	/**
	 * Verify that an independent connection can acquire
	 * and update a record after the primary transaction ends.
	 *
	 * @param PDO $primary Framework-owned database connection.
	 * @param PDO $secondary Independent database connection.
	 * @param int $id Fixture identifier.
	 * @param string $expected_label Expected committed label.
	 *
	 * @return void
	 */
	private static function assertNativeLockReleased(
		PDO $primary,
		PDO $secondary,
		int $id,
		string $expected_label
	): void {
		self::assertFalse($primary->inTransaction());
		self::assertFalse($secondary->inTransaction());

		self::assertTrue($secondary->beginTransaction());

		try {
			self::assertSame($expected_label, self::readNativeLockedRecord($secondary, $id));

			$statement = $secondary->prepare(
				'UPDATE `orm_contract_records` ' . 'SET `label` = :label WHERE `id` = :id'
			);

			self::assertTrue(
				$statement->execute([
					':id' => $id,
					':label' => self::LOCK_RECORD_SECONDARY
				])
			);

			self::assertSame(1, $statement->rowCount());

			self::assertTrue($secondary->inTransaction());

			self::assertTrue($secondary->rollBack());
		} finally {
			if ($secondary->inTransaction()) {
				self::assertTrue($secondary->rollBack());
			}
		}

		self::assertFalse($primary->inTransaction());
		self::assertFalse($secondary->inTransaction());

		self::assertSame($expected_label, PluralRecord::findOneFresh(['id' => $id])?->label);
	}

	/**
	 * Provide native locking read paths and transaction
	 * ownership and completion modes.
	 *
	 * @return array<string, array{bool, bool, string}>
	 */
	public static function nativeLockingReadModes(): array {
		return [
			'external commit with findOneForUpdate' => [false, true, 'findOne'],
			'external rollback with where' => [false, false, 'where'],
			'managed commit with all' => [true, true, 'all'],
			'managed rollback with findOneForUpdate' => [true, false, 'findOne']
		];
	}

	/**
	 * Verify that native ORM locking reads acquire physical
	 * database locks and release them at transaction completion.
	 *
	 * @param bool $managed Whether OFW owns the transaction.
	 * @param bool $commit Whether the transaction commits.
	 * @param string $operation ORM locking read operation.
	 *
	 * @return void
	 */
	#[DataProvider('nativeLockingReadModes')]
	public function testNativeForUpdateAcquiresAndReleasesLock(
		bool $managed,
		bool $commit,
		string $operation
	): void {
		$this->withCommittedLockingRecord(static function (PDO $primary, PDO $secondary, int $id) use (
			$managed,
			$commit,
			$operation
		): void {
			$lock_and_update = static function (PDO $pdo) use (
				$primary,
				$secondary,
				$id,
				$operation
			): void {
				self::assertSame($primary, $pdo);

				self::exerciseNativeOrmLock($pdo, $secondary, $id, $operation);
			};

			if ($managed) {
				$rollback = new RuntimeException('Deliberate managed locking test rollback.');

				try {
					ODB::transaction(static function (PDO $pdo) use (
						$lock_and_update,
						$commit,
						$rollback
					): void {
						$lock_and_update($pdo);

						if (!$commit) {
							throw $rollback;
						}
					});

					self::assertTrue($commit, 'The managed transaction was expected to roll back.');
				} catch (RuntimeException $failure) {
					if ($commit || $failure !== $rollback) {
						throw $failure;
					}
				}
			} else {
				self::assertTrue($primary->beginTransaction());

				$lock_and_update($primary);

				if ($commit) {
					self::assertTrue($primary->commit());
				} else {
					self::assertTrue($primary->rollBack());
				}
			}

			$expected_label = $commit ? self::LOCK_RECORD_UPDATED : self::LOCK_RECORD_ORIGINAL;

			self::assertNativeLockReleased($primary, $secondary, $id, $expected_label);
		});
	}

	/**
	 * Verify that a native lock owned by an independent
	 * connection causes the ORM locking read to fail.
	 *
	 * The native database exception must propagate through
	 * the managed transaction and trigger its rollback.
	 *
	 * @return void
	 */
	public function testNativeForUpdateReportsConnectionContention(): void {
		$this->withCommittedLockingRecord(static function (
			PDO $primary,
			PDO $secondary,
			int $id
		): void {
			/*
			 * Acquire the record lock outside the ORM.
			 */
			self::assertTrue($secondary->beginTransaction());

			self::assertSame(self::LOCK_RECORD_ORIGINAL, self::readNativeLockedRecord($secondary, $id));

			self::assertFalse($primary->inTransaction());

			/*
			 * The ORM must propagate the original native
			 * lock wait timeout to its transaction owner.
			 */
			self::assertNativeLockWaitTimeout(static function () use ($primary, $id): void {
				ODB::transaction(static function (PDO $pdo) use ($primary, $id): void {
					self::assertSame($primary, $pdo);

					PluralRecord::findOneForUpdate([
						'id' => $id
					]);
				});
			});

			self::assertFalse($primary->inTransaction());

			/*
			 * Rolling back the failing managed transaction
			 * must not release the independent owner's lock.
			 */
			self::assertTrue($secondary->inTransaction());

			self::assertTrue($secondary->rollBack());

			self::assertFalse($secondary->inTransaction());

			/*
			 * A new managed transaction must now be able
			 * to acquire the previously conflicting lock.
			 */
			$result = ODB::transaction(static function (PDO $pdo) use ($primary, $id): int {
				self::assertSame($primary, $pdo);

				$record = PluralRecord::findOneForUpdate([
					'id' => $id
				]);

				self::assertNotNull($record);

				self::assertSame($id, $record->id);

				self::assertSame(self::LOCK_RECORD_ORIGINAL, $record->label);

				return $id;
			});

			self::assertSame($id, $result);

			self::assertFalse($primary->inTransaction());
		});
	}

	/**
	 * Provide managed transaction completion scenarios.
	 *
	 * @return array<string, array{string}>
	 */
	public static function nativeManagedAtomicityModes(): array {
		return [
			'successful commit' => ['commit'],
			'outer callback failure' => ['rollback'],
			'caught nested callback failure' => ['rollback-only']
		];
	}

	/**
	 * Verify atomic persistence of multiple models, generated
	 * field refreshes and native SQL inside one managed transaction.
	 *
	 * @param string $mode Expected transaction completion mode.
	 *
	 * @return void
	 */
	#[DataProvider('nativeManagedAtomicityModes')]
	public function testNativeManagedTransactionAtomicity(string $mode): void {
		$this->withCommittedAtomicityRecords(static function (
			PDO $primary,
			PDO $secondary,
			int $id
		) use ($mode): void {
			$conditions = ['id' => $id];

			$original_generated = self::readGeneratedRow($primary, $id);

			self::assertSame($original_generated, self::readGeneratedRow($secondary, $id));

			self::assertSame(self::LOCK_RECORD_ORIGINAL, self::readNativePluralLabel($secondary, $id));

			/*
			 * Warm positive and negative result cache entries
			 * before starting the managed transaction.
			 */
			self::assertSame(self::LOCK_RECORD_ORIGINAL, PluralRecord::findOne($conditions)?->label);

			self::assertSame($original_generated, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertSame(
				$id,
				GeneratedRecord::findOne([
					'stored_amount' => '10.5000'
				])?->id
			);

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_amount' => '21.0000'
				])
			);

			$cache = new ReflectionProperty(OModel::class, 'results_cache');

			self::assertNotEmpty($cache->getValue());

			$updated_generated = null;

			$original_failure = new RuntimeException('Deliberate atomicity test failure.');

			try {
				$result = ODB::transaction(static function (PDO $pdo) use (
					$primary,
					$secondary,
					$conditions,
					$id,
					$mode,
					$cache,
					$original_generated,
					$original_failure,
					&$updated_generated
				): int {
					self::assertSame($primary, $pdo);
					self::assertTrue($pdo->inTransaction());

					self::assertSame([], $cache->getValue());

					/*
					 * Update the ordinary model in the
					 * outer managed transaction.
					 */
					$ordinary = PluralRecord::findOneForUpdate($conditions);

					self::assertInstanceOf(PluralRecord::class, $ordinary);

					$ordinary->label = self::LOCK_RECORD_UPDATED;

					self::assertTrue($ordinary->save());

					/*
					 * Update another model through a nested
					 * transaction using the same physical PDO.
					 */
					$updated_generated = ODB::transaction(static function (PDO $inner) use (
						$pdo,
						$conditions,
						$id
					): GeneratedRecord {
						self::assertSame($pdo, $inner);
						self::assertTrue($inner->inTransaction());

						$record = GeneratedRecord::findOneForUpdate($conditions);

						self::assertInstanceOf(GeneratedRecord::class, $record);

						self::assertSame('10.5000', $record->stored_amount);

						$record->quantity = 4;

						self::assertTrue($record->save());

						/*
						 * The automatic refresh must
						 * observe the uncommitted write.
						 */
						self::assertSame('21.0000', $record->stored_amount);

						self::assertSame(self::readGeneratedRow($inner, $id), $record->toArray());

						/*
						 * Execute a direct SQL update
						 * using the callback connection.
						 */
						self::updateGeneratedCacheFixture($inner, $id, 4, 42);

						$record->refreshDatabaseManagedFields();

						self::assertSame(42, $record->managed_revision);

						self::assertSame(4, $record->quantity);

						self::assertSame('21.0000', $record->stored_amount);

						self::assertSame(self::readGeneratedRow($inner, $id), $record->toArray());

						return $record;
					});

					/*
					 * Completing the nested callback must
					 * not commit either model's changes.
					 */
					self::assertTrue($pdo->inTransaction());

					self::assertSame(
						self::LOCK_RECORD_ORIGINAL,
						self::readNativePluralLabel($secondary, $id)
					);

					self::assertSame($original_generated, self::readGeneratedRow($secondary, $id));

					/*
					 * The primary transaction must observe
					 * its own changes without using the cache.
					 */
					self::assertSame(self::LOCK_RECORD_UPDATED, PluralRecord::findOne($conditions)?->label);

					self::assertSame(
						$updated_generated->toArray(),
						GeneratedRecord::findOne($conditions)?->toArray()
					);

					self::assertNull(
						GeneratedRecord::findOne([
							'stored_amount' => '10.5000'
						])
					);

					self::assertSame(
						$id,
						GeneratedRecord::findOne([
							'stored_amount' => '21.0000'
						])?->id
					);

					self::assertSame([], $cache->getValue());

					if ($mode === 'rollback') {
						throw $original_failure;
					}

					if ($mode === 'rollback-only') {
						try {
							ODB::transaction(static function (PDO $inner) use ($original_failure): never {
								throw $original_failure;
							});
						} catch (RuntimeException $failure) {
							if ($failure !== $original_failure) {
								throw $failure;
							}
						}

						self::assertTrue($pdo->inTransaction());
					}

					return $id;
				});

				self::assertSame('commit', $mode);
				self::assertSame($id, $result);
			} catch (RuntimeException $failure) {
				if ($mode === 'rollback') {
					self::assertSame($original_failure, $failure);
				} elseif ($mode === 'rollback-only') {
					self::assertInstanceOf(OTransactionException::class, $failure);

					self::assertStringContainsString('marked rollback-only', $failure->getMessage());

					self::assertSame($original_failure, $failure->getPrevious());

					self::assertNull($failure->getRollbackFailure());
				} else {
					throw $failure;
				}
			}

			self::assertFalse($primary->inTransaction());
			self::assertFalse($secondary->inTransaction());

			self::assertSame([], $cache->getValue());

			self::assertInstanceOf(GeneratedRecord::class, $updated_generated);

			$committed = $mode === 'commit';

			$expected_label = $committed ? self::LOCK_RECORD_UPDATED : self::LOCK_RECORD_ORIGINAL;

			$expected_generated = $committed ? $updated_generated->toArray() : $original_generated;

			/*
			 * Verify the final database state independently
			 * on both physical connections.
			 */
			foreach ([$primary, $secondary] as $connection) {
				self::assertSame($expected_label, self::readNativePluralLabel($connection, $id));

				self::assertSame($expected_generated, self::readGeneratedRow($connection, $id));
			}

			/*
			 * Use ordinary ORM reads without performing an
			 * explicit cache invalidation or a fresh read.
			 */
			self::assertSame($expected_label, PluralRecord::findOne($conditions)?->label);

			self::assertSame($expected_generated, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertSame(
				$committed ? null : $id,
				GeneratedRecord::findOne([
					'stored_amount' => '10.5000'
				])?->id
			);

			self::assertSame(
				$committed ? $id : null,
				GeneratedRecord::findOne([
					'stored_amount' => '21.0000'
				])?->id
			);

			/*
			 * Transaction rollback does not automatically
			 * restore previously hydrated PHP model instances.
			 */
			self::assertSame(4, $updated_generated->quantity);

			self::assertSame('21.0000', $updated_generated->stored_amount);

			self::assertSame(42, $updated_generated->managed_revision);
		});
	}

	/**
	 * Provide completion modes for managed SQL-only transactions.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function nativeManagedSqlOnlyModes(): array {
		return [
			'commit' => [true],
			'rollback' => [false]
		];
	}

	/**
	 * Verify that managed transaction boundaries invalidate
	 * cached results even when the callback uses only native SQL.
	 *
	 * @param bool $commit Whether the transaction commits.
	 *
	 * @return void
	 */
	#[DataProvider('nativeManagedSqlOnlyModes')]
	public function testNativeManagedSqlOnlyTransactionCacheBoundaries(bool $commit): void {
		$this->withCommittedMembership(function (PDO $pdo, array $conditions) use ($commit): void {
			$updated_label = 'S04 direct SQL update';

			self::assertSame('S15 original', MembershipRecord::findOne($conditions)?->label);

			self::assertNull(MembershipRecord::findOne([...$conditions, 'label' => $updated_label]));

			$cache = new ReflectionProperty(OModel::class, 'results_cache');

			self::assertCount(2, $cache->getValue());

			$original_failure = new RuntimeException('Deliberate SQL-only transaction rollback.');

			try {
				$result = ODB::transaction(function (PDO $transaction) use (
					$pdo,
					$conditions,
					$updated_label,
					$commit,
					$cache,
					$original_failure
				): int {
					self::assertSame($pdo, $transaction);

					self::assertTrue($transaction->inTransaction());

					self::assertSame([], $cache->getValue());

					/*
					 * No ORM read or write occurs inside
					 * this managed transaction callback.
					 */
					$this->updateMembershipLabel($transaction, $conditions, $updated_label);

					if (!$commit) {
						throw $original_failure;
					}

					return 42;
				});

				self::assertTrue($commit);

				self::assertSame(42, $result);
			} catch (RuntimeException $failure) {
				if ($commit || $failure !== $original_failure) {
					throw $failure;
				}
			}

			self::assertFalse($pdo->inTransaction());

			self::assertSame([], $cache->getValue());

			$expected_label = $commit ? $updated_label : 'S15 original';

			self::assertSame($expected_label, MembershipRecord::findOne($conditions)?->label);

			$matching = MembershipRecord::findOne([...$conditions, 'label' => $updated_label]);

			if ($commit) {
				self::assertInstanceOf(MembershipRecord::class, $matching);

				self::assertSame($updated_label, $matching->label);
			} else {
				self::assertNull($matching);
			}
		});
	}

	/**
	 * Verify the exact dedicated tables, engines, columns and empty state.
	 * This routine never creates, drops or alters schema objects.
	 *
	 * @param PDO $pdo Active PDO connection to the test schema.
	 *
	 * @return void
	 */
	private function assertDedicatedSchema(PDO $pdo): void {
		$tables = $pdo
			->query(
				'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES ' .
					'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			[
				[
					'TABLE_NAME' => 'orm_contract_constraint_customers',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_constraint_orders',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_constraint_regions',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_generated_records',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_json_records',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_memberships',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_numeric_records',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_records',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => self::SCHEMA_METADATA_TABLE,
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_text_records',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_timestamps',
					'ENGINE' => 'InnoDB'
				],
				[
					'TABLE_NAME' => 'orm_contract_unsigned_records',
					'ENGINE' => 'InnoDB'
				]
			],
			$tables
		);

		$columns = $pdo
			->query(
				"SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ':', DATA_TYPE, ':', " .
					"IS_NULLABLE, ':', CASE " .
					"WHEN TABLE_NAME IN ('orm_contract_text_records', 'orm_contract_json_records') " .
					"AND DATA_TYPE IN ('tinytext', 'mediumtext', 'longtext') THEN -1 " .
					'ELSE COALESCE(DATETIME_PRECISION, CHARACTER_MAXIMUM_LENGTH, -1) ' .
					'END) ' .
					'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ' .
					'ORDER BY TABLE_NAME, ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_COLUMN);

		self::assertSame(
			[
				'orm_contract_constraint_customers.tenant_id:int:NO:-1',
				'orm_contract_constraint_customers.code:varchar:NO:30',
				'orm_contract_constraint_customers.created_at:datetime:NO:3',
				'orm_contract_constraint_customers.updated_at:datetime:NO:3',

				'orm_contract_constraint_orders.id:int:NO:-1',
				'orm_contract_constraint_orders.tenant_id:int:NO:-1',
				'orm_contract_constraint_orders.customer_code:varchar:YES:30',
				'orm_contract_constraint_orders.region_id:int:YES:-1',
				'orm_contract_constraint_orders.order_code:varchar:NO:32',
				'orm_contract_constraint_orders.created_at:datetime:NO:3',
				'orm_contract_constraint_orders.updated_at:datetime:NO:3',

				'orm_contract_constraint_regions.id:int:NO:-1',
				'orm_contract_constraint_regions.created_at:datetime:NO:3',
				'orm_contract_constraint_regions.updated_at:datetime:NO:3',
				'orm_contract_generated_records.id:int:NO:-1',
				'orm_contract_generated_records.quantity:int:NO:-1',
				'orm_contract_generated_records.unit_price:decimal:NO:-1',
				'orm_contract_generated_records.label:varchar:NO:64',
				'orm_contract_generated_records.managed_revision:int:NO:-1',
				'orm_contract_generated_records.managed_at:datetime:NO:6',
				'orm_contract_generated_records.created_at:datetime:NO:3',
				'orm_contract_generated_records.updated_at:datetime:NO:3',
				'orm_contract_generated_records.deleted_at:datetime:YES:3',
				'orm_contract_generated_records.virtual_quantity:int:YES:-1',
				'orm_contract_generated_records.stored_amount:decimal:YES:-1',
				'orm_contract_generated_records.virtual_label:varchar:YES:128',
				'orm_contract_generated_records.stored_deleted:tinyint:YES:-1',
				'orm_contract_json_records.id:int:NO:-1',
				'orm_contract_json_records.payload:longtext:YES:-1',
				'orm_contract_json_records.json_null_value:longtext:NO:-1',
				'orm_contract_json_records.unicode_value:longtext:NO:-1',
				'orm_contract_json_records.escaped_value:longtext:NO:-1',
				'orm_contract_json_records.plain_value:longtext:YES:-1',
				'orm_contract_json_records.binary_value:longtext:YES:-1',
				'orm_contract_json_records.column_checked_value:longtext:YES:-1',
				'orm_contract_json_records.table_checked_value:longtext:YES:-1',
				'orm_contract_json_records.compound_value:longtext:YES:-1',
				'orm_contract_json_records.nonbinary_checked_value:longtext:YES:-1',
				'orm_contract_json_records.created_at:datetime:NO:3',
				'orm_contract_json_records.updated_at:datetime:NO:3',
				'orm_contract_memberships.tenant_id:int:NO:-1',
				'orm_contract_memberships.code:varchar:NO:40',
				'orm_contract_memberships.label:varchar:NO:64',
				'orm_contract_memberships.created_at:datetime:NO:3',
				'orm_contract_memberships.updated_at:datetime:NO:3',
				'orm_contract_numeric_records.id:int:NO:-1',
				'orm_contract_numeric_records.signed_float:float:NO:-1',
				'orm_contract_numeric_records.unsigned_float:float:NO:-1',
				'orm_contract_numeric_records.signed_double:double:NO:-1',
				'orm_contract_numeric_records.unsigned_double:double:NO:-1',
				'orm_contract_numeric_records.signed_decimal:decimal:NO:-1',
				'orm_contract_numeric_records.unsigned_decimal:decimal:NO:-1',
				'orm_contract_numeric_records.nullable_decimal:decimal:YES:-1',
				'orm_contract_numeric_records.created_at:datetime:NO:3',
				'orm_contract_numeric_records.updated_at:datetime:NO:3',
				'orm_contract_records.id:int:NO:-1',
				'orm_contract_records.label:varchar:NO:64',
				'orm_contract_records.created_at:datetime:NO:3',
				'orm_contract_records.updated_at:datetime:NO:3',
				'orm_contract_schema__Records.id:int:NO:-1',
				'orm_contract_schema__Records.label:varchar:NO:64',
				'orm_contract_schema__Records.created_at:datetime:YES:3',
				'orm_contract_schema__Records.updated_at:datetime:YES:6',
				'orm_contract_schema__Records.deleted_at:datetime:YES:3',
				'orm_contract_text_records.code:char:NO:4',
				'orm_contract_text_records.fixed_value:char:NO:4',
				'orm_contract_text_records.varchar_value:varchar:NO:4',
				'orm_contract_text_records.tiny_value:tinytext:NO:-1',
				'orm_contract_text_records.medium_value:mediumtext:NO:-1',
				'orm_contract_text_records.long_value:longtext:YES:-1',
				'orm_contract_text_records.created_at:datetime:NO:3',
				'orm_contract_text_records.updated_at:datetime:NO:3',
				'orm_contract_timestamps.id:int:NO:-1',
				'orm_contract_timestamps.label:varchar:NO:64',
				'orm_contract_timestamps.occurred_at:datetime:YES:6',
				'orm_contract_timestamps.legacy_at:datetime:YES:0',
				'orm_contract_timestamps.received_at:datetime:NO:3',
				'orm_contract_timestamps.created_at:datetime:NO:3',
				'orm_contract_timestamps.updated_at:datetime:NO:6',
				'orm_contract_timestamps.deleted_at:datetime:YES:3',

				'orm_contract_unsigned_records.id:bigint:NO:-1',

				'orm_contract_unsigned_records.tiny:tinyint:NO:-1',

				'orm_contract_unsigned_records.small:smallint:NO:-1',

				'orm_contract_unsigned_records.medium:mediumint:NO:-1',

				'orm_contract_unsigned_records.quantity:int:NO:-1',

				'orm_contract_unsigned_records.large_value:bigint:NO:-1',

				'orm_contract_unsigned_records.created_at:datetime:NO:3',

				'orm_contract_unsigned_records.updated_at:datetime:NO:3'
			],
			$columns
		);

		$unsigned_columns = $pdo
			->query(
				'SELECT COLUMN_NAME, COLUMN_TYPE, EXTRA ' .
					'FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_unsigned_records' " .
					"AND DATA_TYPE IN ('tinyint', 'smallint', " .
					"'mediumint', 'int', 'bigint') " .
					'ORDER BY ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			['id', 'tiny', 'small', 'medium', 'quantity', 'large_value'],
			array_column($unsigned_columns, 'COLUMN_NAME')
		);

		foreach ($unsigned_columns as $column) {
			self::assertMatchesRegularExpression('/\bunsigned\b/i', $column['COLUMN_TYPE']);

			self::assertStringNotContainsString('zerofill', strtolower($column['COLUMN_TYPE']));

			self::assertSame(
				$column['COLUMN_NAME'] === 'id',
				str_contains(strtolower($column['EXTRA']), 'auto_increment')
			);
		}

		$numeric_columns = $pdo
			->query(
				'SELECT COLUMN_NAME, LOWER(COLUMN_TYPE) AS COLUMN_TYPE, ' .
					'NUMERIC_PRECISION, NUMERIC_SCALE ' .
					'FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_numeric_records' " .
					"AND DATA_TYPE IN ('float', 'double', 'decimal') " .
					'ORDER BY ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			[
				'signed_float' => 'float',
				'unsigned_float' => 'float unsigned',
				'signed_double' => 'double',
				'unsigned_double' => 'double unsigned',
				'signed_decimal' => 'decimal(24,4)',
				'unsigned_decimal' => 'decimal(24,4) unsigned',
				'nullable_decimal' => 'decimal(24,4) unsigned'
			],
			array_column($numeric_columns, 'COLUMN_TYPE', 'COLUMN_NAME')
		);

		foreach ($numeric_columns as $column) {
			if (str_starts_with($column['COLUMN_TYPE'], 'decimal')) {
				self::assertSame(24, (int) $column['NUMERIC_PRECISION']);

				self::assertSame(4, (int) $column['NUMERIC_SCALE']);
			}
		}

		$numeric_id_extra = $pdo
			->query(
				'SELECT EXTRA FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_numeric_records' " .
					"AND COLUMN_NAME = 'id'"
			)
			->fetchColumn();

		self::assertSame('auto_increment', $numeric_id_extra);

		$text_columns = $pdo
			->query(
				'SELECT COLUMN_NAME, CHARACTER_SET_NAME ' .
					'FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_text_records' " .
					'AND CHARACTER_SET_NAME IS NOT NULL ' .
					'ORDER BY ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			[
				'code' => 'utf8mb4',
				'fixed_value' => 'utf8mb4',
				'varchar_value' => 'utf8mb4',
				'tiny_value' => 'utf8mb4',
				'medium_value' => 'utf8mb4',
				'long_value' => 'utf8mb4'
			],
			array_column($text_columns, 'CHARACTER_SET_NAME', 'COLUMN_NAME')
		);

		$this->assertJsonFixtureSchema($pdo);
		$this->assertGeneratedFixtureSchema($pdo);
		$this->assertSchemaMetadataFixtureSchema($pdo);
		$this->assertConstraintFixtureSchema($pdo);

		$keys = $pdo
			->query(
				"SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) " .
					'FROM information_schema.KEY_COLUMN_USAGE ' .
					"WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' " .
					'ORDER BY TABLE_NAME, ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_COLUMN);

		self::assertSame(
			[
				'orm_contract_constraint_customers.tenant_id',
				'orm_contract_constraint_customers.code',
				'orm_contract_constraint_orders.id',
				'orm_contract_constraint_regions.id',
				'orm_contract_generated_records.id',
				'orm_contract_json_records.id',
				'orm_contract_memberships.tenant_id',
				'orm_contract_memberships.code',
				'orm_contract_numeric_records.id',
				'orm_contract_records.id',
				'orm_contract_schema__Records.id',
				'orm_contract_text_records.code',
				'orm_contract_timestamps.id',
				'orm_contract_unsigned_records.id'
			],
			$keys
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_json_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_memberships`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_timestamps`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_text_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_unsigned_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_numeric_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_generated_records`')->fetchColumn()
		);

		self::assertSame(
			0,
			(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_schema__Records`')->fetchColumn()
		);
	}

	/**
	 * Verify the native index and foreign key fixtures.
	 *
	 * @param PDO $pdo Active connection to the authorized test database.
	 *
	 * @return void
	 */
	private function assertConstraintFixtureSchema(PDO $pdo): void {
		self::assertSame(1, (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn());

		$indexes = $pdo
			->query(
				"SELECT CONCAT(TABLE_NAME, '.', INDEX_NAME, ':', " .
					"COLUMN_NAME, ':', NON_UNIQUE, ':', SEQ_IN_INDEX) AS signature, " .
					'INDEX_TYPE, COLLATION, SUB_PART, PACKED, IGNORED, ' .
					'COMMENT, INDEX_COMMENT ' .
					'FROM information_schema.STATISTICS ' .
					'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
					'AND BINARY TABLE_NAME IN (' .
					"'orm_contract_constraint_customers', " .
					"'orm_contract_constraint_orders', " .
					"'orm_contract_constraint_regions') " .
					'ORDER BY BINARY TABLE_NAME, BINARY INDEX_NAME, SEQ_IN_INDEX'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			[
				'orm_contract_constraint_customers.PRIMARY:tenant_id:0:1',
				'orm_contract_constraint_customers.PRIMARY:code:0:2',

				'orm_contract_constraint_orders.PRIMARY:id:0:1',
				'orm_contract_constraint_orders.idx_c17_customer:tenant_id:1:1',
				'orm_contract_constraint_orders.idx_c17_customer:customer_code:1:2',
				'orm_contract_constraint_orders.idx_c17_customer:created_at:1:3',
				'orm_contract_constraint_orders.idx_c17_region:region_id:1:1',
				'orm_contract_constraint_orders.uq_c17_order_code:tenant_id:0:1',
				'orm_contract_constraint_orders.uq_c17_order_code:order_code:0:2',

				'orm_contract_constraint_regions.PRIMARY:id:0:1'
			],
			array_column($indexes, 'signature')
		);

		foreach ($indexes as $index) {
			self::assertSame('BTREE', $index['INDEX_TYPE']);
			self::assertSame('A', $index['COLLATION']);
			self::assertNull($index['SUB_PART']);
			self::assertNull($index['PACKED']);
			self::assertSame('NO', $index['IGNORED']);
			self::assertSame('', $index['COMMENT']);
			self::assertSame('', $index['INDEX_COMMENT']);
		}

		$foreign_keys = $pdo
			->query(
				"SELECT CONCAT(rc.TABLE_NAME, '.', rc.CONSTRAINT_NAME, ':', " .
					"kcu.ORDINAL_POSITION, ':', kcu.COLUMN_NAME, '->', " .
					"kcu.REFERENCED_TABLE_SCHEMA, '.', " .
					"kcu.REFERENCED_TABLE_NAME, '.', kcu.REFERENCED_COLUMN_NAME, ':', " .
					"rc.DELETE_RULE, ':', rc.UPDATE_RULE, ':', rc.MATCH_OPTION) " .
					'FROM information_schema.REFERENTIAL_CONSTRAINTS rc ' .
					'LEFT JOIN information_schema.KEY_COLUMN_USAGE kcu ' .
					'ON BINARY kcu.CONSTRAINT_SCHEMA = BINARY rc.CONSTRAINT_SCHEMA ' .
					'AND BINARY kcu.TABLE_SCHEMA = BINARY rc.CONSTRAINT_SCHEMA ' .
					'AND BINARY kcu.TABLE_NAME = BINARY rc.TABLE_NAME ' .
					'AND BINARY kcu.CONSTRAINT_NAME = BINARY rc.CONSTRAINT_NAME ' .
					'AND BINARY kcu.REFERENCED_TABLE_NAME = BINARY rc.REFERENCED_TABLE_NAME ' .
					'WHERE BINARY rc.CONSTRAINT_SCHEMA = DATABASE() ' .
					'ORDER BY BINARY rc.TABLE_NAME, ' .
					'BINARY rc.CONSTRAINT_NAME, kcu.ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_COLUMN);

		self::assertSame(
			[
				'orm_contract_constraint_orders.fk_c17_customer:1:tenant_id->' .
				'ofw10_orm_contract_test.orm_contract_constraint_customers.tenant_id:' .
				'RESTRICT:CASCADE:NONE',

				'orm_contract_constraint_orders.fk_c17_customer:2:customer_code->' .
				'ofw10_orm_contract_test.orm_contract_constraint_customers.code:' .
				'RESTRICT:CASCADE:NONE',

				'orm_contract_constraint_orders.fk_c17_region:1:region_id->' .
				'ofw10_orm_contract_test.orm_contract_constraint_regions.id:' .
				'SET NULL:RESTRICT:NONE'
			],
			$foreign_keys
		);

		$constraints = $pdo
			->query(
				"SELECT CONCAT(TABLE_NAME, '.', CONSTRAINT_NAME, ':', CONSTRAINT_TYPE) " .
					'FROM information_schema.TABLE_CONSTRAINTS ' .
					'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
					'AND BINARY TABLE_NAME IN (' .
					"'orm_contract_constraint_customers', " .
					"'orm_contract_constraint_orders', " .
					"'orm_contract_constraint_regions') " .
					'ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME'
			)
			->fetchAll(PDO::FETCH_COLUMN);

		self::assertSame(
			[
				'orm_contract_constraint_customers.PRIMARY:PRIMARY KEY',
				'orm_contract_constraint_orders.PRIMARY:PRIMARY KEY',
				'orm_contract_constraint_orders.fk_c17_customer:FOREIGN KEY',
				'orm_contract_constraint_orders.fk_c17_region:FOREIGN KEY',
				'orm_contract_constraint_orders.uq_c17_order_code:UNIQUE',
				'orm_contract_constraint_regions.PRIMARY:PRIMARY KEY'
			],
			$constraints
		);

		self::assertSame(
			0,
			(int) $pdo
				->query(
					'SELECT COUNT(*) FROM information_schema.TRIGGERS ' .
						'WHERE BINARY TRIGGER_SCHEMA = DATABASE()'
				)
				->fetchColumn()
		);

		foreach (
			[
				'orm_contract_constraint_customers',
				'orm_contract_constraint_orders',
				'orm_contract_constraint_regions'
			]
			as $table_name
		) {
			self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$table_name}`")->fetchColumn());
		}
	}

	/**
	 * Verify the physical schema metadata fixture.
	 *
	 * @param PDO $pdo Active connection to the authorized test database.
	 *
	 * @return void
	 */
	private function assertSchemaMetadataFixtureSchema(PDO $pdo): void {
		$table_statement = $pdo->prepare(
			'SELECT TABLE_NAME, TABLE_COLLATION, ' .
				'HEX(CONVERT(TABLE_COMMENT USING utf8mb4)) AS COMMENT_HEX ' .
				'FROM information_schema.TABLES ' .
				'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
				'AND BINARY TABLE_NAME = :table_name'
		);

		self::assertTrue(
			$table_statement->execute([
				'table_name' => self::SCHEMA_METADATA_TABLE
			])
		);

		self::assertSame(
			[
				[
					'TABLE_NAME' => self::SCHEMA_METADATA_TABLE,
					'TABLE_COLLATION' => self::SCHEMA_METADATA_TABLE_COLLATION,
					'COMMENT_HEX' => strtoupper(bin2hex(self::SCHEMA_METADATA_COMMENT))
				]
			],
			$table_statement->fetchAll(PDO::FETCH_ASSOC)
		);

		$column_statement = $pdo->prepare(
			'SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME, ' .
				'HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) AS COMMENT_HEX ' .
				'FROM information_schema.COLUMNS ' .
				'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
				'AND BINARY TABLE_NAME = :table_name ' .
				'ORDER BY ORDINAL_POSITION'
		);

		self::assertTrue(
			$column_statement->execute([
				'table_name' => self::SCHEMA_METADATA_TABLE
			])
		);

		$expected_comments = [];

		foreach (self::SCHEMA_METADATA_COLUMN_COMMENTS as $field_name => $comment) {
			$expected_comments[] = [
				'COLUMN_NAME' => $field_name,
				'CHARACTER_SET_NAME' => $field_name === 'label' ? 'utf8mb4' : null,
				'COLLATION_NAME' => $field_name === 'label' ? self::SCHEMA_METADATA_LABEL_COLLATION : null,
				'COMMENT_HEX' => strtoupper(bin2hex($comment))
			];
		}

		self::assertSame($expected_comments, $column_statement->fetchAll(PDO::FETCH_ASSOC));

		$index_statement = $pdo->prepare(
			"SELECT CONCAT(INDEX_NAME, ':', COLUMN_NAME, ':', " .
				"NON_UNIQUE, ':', SEQ_IN_INDEX) " .
				'FROM information_schema.STATISTICS ' .
				'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
				'AND BINARY TABLE_NAME = :table_name ' .
				'ORDER BY INDEX_NAME, SEQ_IN_INDEX'
		);

		self::assertTrue(
			$index_statement->execute([
				'table_name' => self::SCHEMA_METADATA_TABLE
			])
		);

		self::assertSame(['PRIMARY:id:0:1'], $index_statement->fetchAll(PDO::FETCH_COLUMN));

		$constraint_statement = $pdo->prepare(
			'SELECT CONSTRAINT_TYPE ' .
				'FROM information_schema.TABLE_CONSTRAINTS ' .
				'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
				'AND BINARY TABLE_NAME = :table_name'
		);

		self::assertTrue(
			$constraint_statement->execute([
				'table_name' => self::SCHEMA_METADATA_TABLE
			])
		);

		self::assertSame(['PRIMARY KEY'], $constraint_statement->fetchAll(PDO::FETCH_COLUMN));

		$trigger_statement = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.TRIGGERS ' .
				'WHERE BINARY TRIGGER_SCHEMA = DATABASE() ' .
				'AND BINARY EVENT_OBJECT_TABLE = :table_name'
		);

		self::assertTrue(
			$trigger_statement->execute([
				'table_name' => self::SCHEMA_METADATA_TABLE
			])
		);

		self::assertSame(0, (int) $trigger_statement->fetchColumn());
	}

	/**
	 * Verify the physical JSON fixture representation and its constraints.
	 *
	 * @param PDO $pdo Active connection to the authorized test database.
	 *
	 * @return void
	 */
	private function assertJsonFixtureSchema(PDO $pdo): void {
		self::assertSame(
			1,
			(int) $pdo->query('SELECT @@SESSION.check_constraint_checks')->fetchColumn()
		);

		$columns = $pdo
			->query(
				'SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME ' .
					'FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_json_records' " .
					"AND DATA_TYPE = 'longtext' " .
					'ORDER BY ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		self::assertSame(
			[
				'payload' => 'utf8mb4_bin',
				'json_null_value' => 'utf8mb4_bin',
				'unicode_value' => 'utf8mb4_bin',
				'escaped_value' => 'utf8mb4_bin',
				'plain_value' => 'utf8mb4_unicode_ci',
				'binary_value' => 'utf8mb4_bin',
				'column_checked_value' => 'utf8mb4_bin',
				'table_checked_value' => 'utf8mb4_bin',
				'compound_value' => 'utf8mb4_bin',
				'nonbinary_checked_value' => 'utf8mb4_unicode_ci'
			],
			array_column($columns, 'COLLATION_NAME', 'COLUMN_NAME')
		);

		foreach ($columns as $column) {
			self::assertSame('utf8mb4', $column['CHARACTER_SET_NAME']);
		}

		$constraints = $pdo
			->query(
				'SELECT CONSTRAINT_NAME, CHECK_CLAUSE ' .
					'FROM information_schema.CHECK_CONSTRAINTS ' .
					'WHERE CONSTRAINT_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_json_records' " .
					'ORDER BY BINARY CONSTRAINT_NAME'
			)
			->fetchAll(PDO::FETCH_KEY_PAIR);

		self::assertSame(
			[
				'ck_contract_json_object' =>
					"json_valid(`compound_value`) and json_type(`compound_value`) = 'OBJECT'",

				'ck_contract_json_table' => 'json_valid(`table_checked_value`)',

				'column_checked_value' => 'json_valid(`column_checked_value`)',

				'escaped_value' => 'json_valid(`escaped_value`)',

				'json_null_value' => 'json_valid(`json_null_value`)',

				'nonbinary_checked_value' => 'json_valid(`nonbinary_checked_value`)',

				'payload' => 'json_valid(`payload`)',

				'unicode_value' => 'json_valid(`unicode_value`)'
			],
			$constraints
		);

		$id_extra = $pdo
			->query(
				'SELECT EXTRA FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_json_records' " .
					"AND COLUMN_NAME = 'id'"
			)
			->fetchColumn();

		self::assertSame('auto_increment', $id_extra);
	}

	/**
	 * Verify the physical generated column fixture and its constraints.
	 *
	 * @param PDO $pdo Active connection to the authorized test database.
	 *
	 * @return void
	 */
	private function assertGeneratedFixtureSchema(PDO $pdo): void {
		self::assertSame(1, (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn());

		$sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

		self::assertIsString($sql_mode);

		self::assertNotEmpty(
			array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], explode(',', $sql_mode))
		);

		$rows = $pdo
			->query(
				'SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT, ' .
					'CHARACTER_SET_NAME, COLLATION_NAME, ' .
					'IS_GENERATED, GENERATION_EXPRESSION, EXTRA ' .
					'FROM information_schema.COLUMNS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_generated_records' " .
					'ORDER BY ORDINAL_POSITION'
			)
			->fetchAll(PDO::FETCH_ASSOC);

		$columns = array_column($rows, null, 'COLUMN_NAME');

		$generated_fields = [
			'virtual_quantity' => ['VIRTUAL GENERATED', 'nullif(`quantity`,0)'],
			'stored_amount' => ['STORED GENERATED', '`quantity`*`unit_price`'],
			'virtual_label' => ['VIRTUAL GENERATED', 'concat(`label`,`label`)'],
			'stored_deleted' => ['STORED GENERATED', '`deleted_at`isnotnull']
		];

		foreach ($columns as $name => $column) {
			self::assertDoesNotMatchRegularExpression(
				'/\b(?:unsigned|zerofill)\b/i',
				$column['COLUMN_TYPE']
			);

			if (!isset($generated_fields[$name])) {
				self::assertSame('NEVER', $column['IS_GENERATED']);

				self::assertContains($column['GENERATION_EXPRESSION'], [null, '']);

				$expected_extra = match ($name) {
					'id' => 'auto_increment',
					'managed_at' => 'on update current_timestamp(6)',
					default => ''
				};

				self::assertSame($expected_extra, strtolower($column['EXTRA']));

				continue;
			}

			[$expected_mode, $expected_expression] = $generated_fields[$name];

			self::assertSame('ALWAYS', $column['IS_GENERATED']);

			self::assertSame($expected_mode, $column['EXTRA']);

			self::assertIsString($column['GENERATION_EXPRESSION']);

			$expression = preg_replace('/\s+/', '', strtolower($column['GENERATION_EXPRESSION']));

			self::assertContains(
				$expression,
				[$expected_expression, '(' . $expected_expression . ')'],
				"Unexpected generation expression for '{$name}'."
			);
		}

		self::assertSame('decimal(12,4)', $columns['unit_price']['COLUMN_TYPE']);

		self::assertSame('decimal(22,4)', $columns['stored_amount']['COLUMN_TYPE']);

		self::assertSame('tinyint(1)', $columns['stored_deleted']['COLUMN_TYPE']);

		self::assertSame('1', (string) $columns['managed_revision']['COLUMN_DEFAULT']);

		self::assertIsString($columns['managed_at']['COLUMN_DEFAULT']);

		self::assertSame('current_timestamp(6)', strtolower($columns['managed_at']['COLUMN_DEFAULT']));

		foreach (['label', 'virtual_label'] as $name) {
			self::assertSame('utf8mb4', $columns[$name]['CHARACTER_SET_NAME']);

			self::assertSame('utf8mb4_bin', $columns[$name]['COLLATION_NAME']);
		}

		$constraints = $pdo
			->query(
				'SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE ' .
					'FROM information_schema.TABLE_CONSTRAINTS ' .
					'WHERE CONSTRAINT_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_generated_records'"
			)
			->fetchAll(PDO::FETCH_KEY_PAIR);

		self::assertSame(['PRIMARY' => 'PRIMARY KEY'], $constraints);

		$indexes = $pdo
			->query(
				"SELECT CONCAT(INDEX_NAME, ':', NON_UNIQUE, ':', " .
					"SEQ_IN_INDEX, ':', COLUMN_NAME) " .
					'FROM information_schema.STATISTICS ' .
					'WHERE TABLE_SCHEMA = DATABASE() ' .
					"AND TABLE_NAME = 'orm_contract_generated_records' " .
					'ORDER BY INDEX_NAME, SEQ_IN_INDEX'
			)
			->fetchAll(PDO::FETCH_COLUMN);

		self::assertSame(['PRIMARY:0:1:id'], $indexes);
	}

	/**
	 * Verify generated column introspection against native MariaDB metadata.
	 *
	 * This test does not insert, update or delete any records.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnMetadata(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$table_name = 'orm_contract_generated_records';

			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$columns = $get_columns->invoke($task, $table_name);

			self::assertIsArray($columns);
			self::assertCount(13, $columns);

			$get_pk = new ReflectionMethod($task, 'getPK');

			$definition = $get_pk->invoke($task, [
				'name' => $table_name,
				'fields' => $columns
			]);

			self::assertIsArray($definition);

			$fields = array_column($definition['fields'], null, 'name');

			self::assertSame('OPK', $fields['id']['decorator']);

			self::assertTrue($fields['id']['incr']);

			$expected = [
				'virtual_quantity' => ['OField::INT', 'int', 'OField::VIRTUAL'],
				'stored_amount' => ['OField::DECIMAL', 'string', 'OField::STORED'],
				'virtual_label' => ['OField::VARCHAR', 'string', 'OField::VIRTUAL'],
				'stored_deleted' => ['OField::BOOL', 'bool', 'OField::STORED']
			];

			foreach ($expected as $name => [$type, $attribute_type, $mode]) {
				$field = $fields[$name];

				self::assertSame('OField', $field['decorator']);

				self::assertSame($type, $field['type']);

				self::assertSame($attribute_type, $field['attribute_type']);

				self::assertSame($mode, $field['generated']);

				self::assertTrue($field['database_managed']);

				self::assertTrue($field['nullable']);

				self::assertArrayNotHasKey('default', $field);

				self::assertArrayNotHasKey('generation_expression', $field);
			}

			self::assertSame(22, $fields['stored_amount']['precision']);

			self::assertSame(4, $fields['stored_amount']['scale']);

			self::assertSame(128, $fields['virtual_label']['max']);

			self::assertSame('utf8mb4_bin', $fields['virtual_label']['collation']);

			foreach (['managed_revision', 'managed_at'] as $name) {
				self::assertArrayNotHasKey('database_managed', $fields[$name]);

				self::assertArrayNotHasKey('generated', $fields[$name]);
			}

			self::assertSame(1, $fields['managed_revision']['default']);

			self::assertSame(6, $fields['managed_at']['timestamp_precision']);

			self::assertSame(OField::CURRENT_TIMESTAMP, $fields['managed_at']['default']);

			self::assertSame('OCreatedAt', $fields['created_at']['decorator']);

			self::assertSame('OUpdatedAt', $fields['updated_at']['decorator']);

			self::assertSame('ODeletedAt', $fields['deleted_at']['decorator']);

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_generated_records`')->fetchColumn()
			);
		});
	}

	/**
	 * Verify native inserts, updates and reads of generated
	 * and explicitly database-managed fields.
	 *
	 * All writes are performed inside a rollback-only transaction.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnInsertAndUpdate(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$timezone = new DateTimeZone('UTC');
			$label = 'é雪🚀';

			$record = GeneratedRecord::create([
				'quantity' => 3,
				'unit_price' => '12.34',
				'label' => $label
			]);

			$managed_fields = [
				'managed_revision',
				'managed_at',
				'virtual_quantity',
				'stored_amount',
				'virtual_label',
				'stored_deleted'
			];

			self::assertSame($managed_fields, $record->getModel()['database_managed_fields']);

			/*
			 * Database-managed fields have no values before
			 * the first successful persistence operation.
			 */
			foreach ($managed_fields as $field_name) {
				self::assertNull($record->$field_name);
			}

			self::assertNull($record->id);

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:00:00.123456', $timezone));

			/*
			 * INSERT must omit all database-managed fields
			 * and automatically recover their database values.
			 */
			self::assertTrue($record->save());

			self::assertIsInt($record->id);
			self::assertGreaterThan(0, $record->id);

			$id = $record->id;

			self::assertIsString($record->managed_at);

			self::assertMatchesRegularExpression(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D',
				$record->managed_at
			);

			$expected = [
				'id' => $id,
				'quantity' => 3,
				'unit_price' => '12.3400',
				'label' => $label,
				'managed_revision' => 1,
				'managed_at' => $record->managed_at,
				'created_at' => '2026-12-29 12:00:00.123',
				'updated_at' => '2026-12-29 12:00:00.123',
				'deleted_at' => null,
				'virtual_quantity' => 3,
				'stored_amount' => '37.0200',
				'virtual_label' => $label . $label,
				'stored_deleted' => false
			];

			self::assertSame($expected, $record->toArray());

			self::assertSame($expected, self::readGeneratedRow($pdo, $id));

			self::assertSame($expected, json_decode($record->toJSON(), true, 512, JSON_THROW_ON_ERROR));

			self::assertSame('37.0200', $record->get('stored_amount'));

			self::assertSame($expected['managed_at'], $record->get('managed_at', 'Y-m-d H:i:s.u'));

			/*
			 * Generated fields can be used as query conditions.
			 */
			$matches = GeneratedRecord::where([
				'virtual_quantity' => 3,
				'stored_amount' => '37.0200',
				'virtual_label' => $label . $label,
				'stored_deleted' => false
			]);

			self::assertCount(1, $matches);

			self::assertSame($expected, $matches[0]->toArray());

			/*
			 * Assign deterministic database-managed timestamps
			 * using native SQL. This avoids timing dependencies
			 * and makes stale ORM writes detectable.
			 */
			$first_managed_at = '2000-01-01 00:00:00.123456';
			$second_managed_at = '2001-01-01 00:00:00.654321';

			$statement = $pdo->prepare(
				'UPDATE `orm_contract_generated_records` ' .
					'SET managed_revision = :revision, ' .
					'managed_at = :managed_at ' .
					'WHERE id = :id'
			);

			self::assertTrue(
				$statement->execute([
					':revision' => 1,
					':managed_at' => $first_managed_at,
					':id' => $id
				])
			);

			$record = GeneratedRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedRecord::class, $record);

			self::assertSame($first_managed_at, $record->managed_at);

			self::assertSame(1, $record->managed_revision);

			/*
			 * Simulate external changes after ORM hydration.
			 * The next ORM UPDATE must not overwrite them
			 * using stale in-memory managed values.
			 */
			self::assertTrue(
				$statement->execute([
					':revision' => 7,
					':managed_at' => $second_managed_at,
					':id' => $id
				])
			);

			self::assertSame(7, self::readGeneratedRow($pdo, $id)['managed_revision']);

			self::assertSame($second_managed_at, self::readGeneratedRow($pdo, $id)['managed_at']);

			self::assertSame(1, $record->managed_revision);

			self::assertSame($first_managed_at, $record->managed_at);

			/*
			 * An effective ORM update must preserve the external
			 * revision, allow MariaDB to update its timestamp,
			 * and refresh all generated values automatically.
			 */
			$updated_label = 'Changed 雪🚀';

			$record->quantity = 0;
			$record->unit_price = '99.1250';
			$record->label = $updated_label;

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:00:01.987654', $timezone));

			self::assertTrue($record->save());

			self::assertIsString($record->managed_at);

			self::assertMatchesRegularExpression(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D',
				$record->managed_at
			);

			self::assertNotSame($first_managed_at, $record->managed_at);

			self::assertNotSame($second_managed_at, $record->managed_at);

			$expected = [
				'id' => $id,
				'quantity' => 0,
				'unit_price' => '99.1250',
				'label' => $updated_label,
				'managed_revision' => 7,
				'managed_at' => $record->managed_at,
				'created_at' => '2026-12-29 12:00:00.123',
				'updated_at' => '2026-12-29 12:00:01.987',
				'deleted_at' => null,
				'virtual_quantity' => null,
				'stored_amount' => '0.0000',
				'virtual_label' => $updated_label . $updated_label,
				'stored_deleted' => false
			];

			self::assertSame($expected, $record->toArray());

			self::assertSame($expected, self::readGeneratedRow($pdo, $id));

			self::assertSame($expected, json_decode($record->toJSON(), true, 512, JSON_THROW_ON_ERROR));

			$found = GeneratedRecord::findOne([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedRecord::class, $found);

			self::assertSame($expected, $found->toArray());

			$fresh = GeneratedRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedRecord::class, $fresh);

			self::assertSame($expected, $fresh->toArray());

			$matches = GeneratedRecord::where([
				'virtual_quantity' => null,
				'stored_amount' => '0.0000'
			]);

			self::assertCount(1, $matches);

			self::assertSame($expected, $matches[0]->toArray());

			self::assertSame(
				1,
				GeneratedRecord::count([
					'virtual_quantity' => null
				])
			);

			self::assertSame(
				0,
				GeneratedRecord::count([
					'virtual_quantity' => 3
				])
			);

			self::assertSame(
				0,
				GeneratedRecord::count([
					'stored_amount' => '37.0200'
				])
			);

			$all = GeneratedRecord::all();

			self::assertCount(1, $all);

			self::assertSame($expected, $all[0]->toArray());

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify explicit managed field refresh and unchanged saves.
	 *
	 * External changes must not cause an unchanged save to write
	 * or refresh the record. An explicit refresh must preserve
	 * pending ordinary changes and their original values.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnExplicitRefreshAndNoOp(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$timezone = new DateTimeZone('UTC');

			$record = GeneratedRecord::create([
				'quantity' => 2,
				'unit_price' => '5.2500',
				'label' => 'Original'
			]);

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:00:00.123456', $timezone));

			self::assertTrue($record->save());
			self::assertIsInt($record->id);

			$id = $record->id;
			$initial = $record->toArray();

			self::assertSame('10.5000', $record->stored_amount);

			self::assertSame($initial, self::readGeneratedRow($pdo, $id));

			/*
			 * Simulate external changes to ordinary and
			 * explicitly database-managed fields.
			 */
			$external_label = 'External 雪🚀';
			$external_timestamp = '2000-01-01 00:00:00.123456';

			$statement = $pdo->prepare(
				'UPDATE `orm_contract_generated_records` ' .
					'SET quantity = :quantity, ' .
					'unit_price = :unit_price, ' .
					'label = :label, ' .
					'managed_revision = :revision, ' .
					'managed_at = :managed_at ' .
					'WHERE id = :id'
			);

			self::assertTrue(
				$statement->execute([
					':quantity' => 4,
					':unit_price' => '7.1250',
					':label' => $external_label,
					':revision' => 9,
					':managed_at' => $external_timestamp,
					':id' => $id
				])
			);

			$physical = array_replace($initial, [
				'quantity' => 4,
				'unit_price' => '7.1250',
				'label' => $external_label,
				'managed_revision' => 9,
				'managed_at' => $external_timestamp,
				'virtual_quantity' => 4,
				'stored_amount' => '28.5000',
				'virtual_label' => $external_label . $external_label
			]);

			self::assertSame($physical, self::readGeneratedRow($pdo, $id));

			/*
			 * A save without local changes must neither
			 * overwrite external values nor refresh the model.
			 */
			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:00:01.987654', $timezone));

			self::assertTrue($record->save());

			self::assertSame($initial, $record->toArray());

			self::assertSame($physical, self::readGeneratedRow($pdo, $id));

			/*
			 * Introduce a pending local change before
			 * refreshing database-managed values.
			 */
			$pending_label = 'Pending local change 🚀';

			$record->label = $pending_label;

			$expected = $initial;
			$expected['label'] = $pending_label;

			$managed_fields = $record->getModel()['database_managed_fields'];

			foreach ($managed_fields as $field_name) {
				$expected[$field_name] = $physical[$field_name];
			}

			$record->refreshDatabaseManagedFields();

			self::assertSame($expected, $record->toArray());

			/*
			 * Refresh must be read-only and preserve
			 * all ordinary fields, including pending edits.
			 */
			self::assertSame($physical, self::readGeneratedRow($pdo, $id));

			self::assertSame(2, $record->quantity);

			self::assertSame('5.2500', $record->unit_price);

			self::assertSame($pending_label, $record->label);

			self::assertSame(4, $record->virtual_quantity);

			self::assertSame('28.5000', $record->stored_amount);

			/*
			 * The pending label must still be dirty.
			 *
			 * Unchanged ordinary fields must not overwrite
			 * their externally modified database values.
			 */
			self::assertTrue($record->save());

			self::assertIsString($record->managed_at);

			self::assertNotSame($external_timestamp, $record->managed_at);

			$physical = array_replace($physical, [
				'label' => $pending_label,
				'managed_at' => $record->managed_at,
				'updated_at' => '2026-12-29 12:00:01.987',
				'virtual_label' => $pending_label . $pending_label
			]);

			self::assertSame($physical, self::readGeneratedRow($pdo, $id));

			/*
			 * Ordinary fields are not implicitly reloaded
			 * by the post-write managed field refresh.
			 */
			self::assertSame(
				array_replace($physical, [
					'quantity' => 2,
					'unit_price' => '5.2500'
				]),
				$record->toArray()
			);

			/*
			 * A fresh model contains the complete current
			 * physical database row.
			 */
			$fresh = GeneratedRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedRecord::class, $fresh);

			self::assertSame($physical, $fresh->toArray());

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify native soft deletion, hard deletion, failed refresh
	 * and reinsertion of a database-managed model.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnDeletionLifecycle(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$timezone = new DateTimeZone('UTC');

			$record = GeneratedRecord::create([
				'quantity' => 3,
				'unit_price' => '12.3400',
				'label' => 'Deletion contract 🚀'
			]);

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:00:00.123456', $timezone));

			self::assertTrue($record->save());
			self::assertIsInt($record->id);

			$id = $record->id;
			$initial = $record->toArray();

			self::assertFalse($record->stored_deleted);
			self::assertNull($record->deleted_at);

			/*
			 * Introduce external managed values before soft
			 * deletion to verify that deletion refreshes them.
			 */
			$external_timestamp = '2000-01-01 00:00:00.654321';

			$statement = $pdo->prepare(
				'UPDATE `orm_contract_generated_records` ' .
					'SET managed_revision = :revision, ' .
					'managed_at = :managed_at ' .
					'WHERE id = :id'
			);

			self::assertTrue(
				$statement->execute([
					':revision' => 11,
					':managed_at' => $external_timestamp,
					':id' => $id
				])
			);

			self::assertSame(1, $record->managed_revision);

			$record->setTimestampForTest(new DateTimeImmutable('2026-12-29 12:05:00.987654', $timezone));

			/*
			 * Soft deletion must update deleted_at and
			 * automatically refresh managed values.
			 */
			self::assertTrue($record->delete());

			self::assertIsString($record->managed_at);

			self::assertNotSame($external_timestamp, $record->managed_at);

			$expected = array_replace($initial, [
				'managed_revision' => 11,
				'managed_at' => $record->managed_at,
				'deleted_at' => '2026-12-29 12:05:00.987',
				'stored_deleted' => true
			]);

			self::assertSame($expected, $record->toArray());

			self::assertSame($expected, self::readGeneratedRow($pdo, $id));

			self::assertSame($initial['updated_at'], $record->updated_at);

			self::assertSame(
				1,
				GeneratedRecord::count([
					'stored_deleted' => true
				])
			);

			self::assertSame(
				0,
				GeneratedRecord::count([
					'stored_deleted' => false
				])
			);

			/*
			 * The record remains physically present and
			 * can be hydrated after soft deletion.
			 */
			$fresh = GeneratedRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedRecord::class, $fresh);

			self::assertSame($expected, $fresh->toArray());

			/*
			 * Hydrate the same physical record through a
			 * model without the ODeletedAt decorator.
			 */
			$hard = GeneratedHardDeleteRecord::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf(GeneratedHardDeleteRecord::class, $hard);

			self::assertNull($hard->getModel()['deleted_at']);

			self::assertSame($expected, $hard->toArray());

			$managed_fields = $hard->getModel()['database_managed_fields'];

			/*
			 * Hard deletion must remove the physical record
			 * and reset every database-managed property.
			 */
			self::assertTrue($hard->delete());

			self::assertSame(0, GeneratedHardDeleteRecord::count());

			self::assertNull(
				GeneratedRecord::findOneFresh([
					'id' => $id
				])
			);

			foreach ($managed_fields as $field_name) {
				self::assertNull($hard->$field_name);
			}

			/*
			 * The hard-deleted instance is transient and
			 * cannot refresh database-managed fields.
			 */
			try {
				$hard->refreshDatabaseManagedFields();

				self::fail('A hard-deleted model must reject refresh.');
			} catch (\LogicException $exception) {
				self::assertStringContainsString('existing persisted model', $exception->getMessage());
			}

			/*
			 * Another instance still represents the former
			 * persisted identity. Refresh must fail without
			 * modifying its previously hydrated values.
			 */
			$stale_values = $record->toArray();

			try {
				$record->refreshDatabaseManagedFields();

				self::fail('Refreshing a missing database row must fail.');
			} catch (ODatabaseManagedRefreshException $exception) {
				self::assertFalse($exception->wasWriteExecuted());

				self::assertInstanceOf(UnexpectedValueException::class, $exception->getPrevious());
			}

			self::assertSame($stale_values, $record->toArray());

			self::assertSame(0, GeneratedHardDeleteRecord::count());

			/*
			 * The hard-deleted model can be inserted again.
			 * Managed values must be recovered from the
			 * new physical record, not from its former state.
			 */
			$hard->deleted_at = null;
			$hard->quantity = 2;

			self::assertTrue($hard->save());

			self::assertIsInt($hard->id);

			self::assertGreaterThan(0, $hard->id);

			self::assertNotSame($id, $hard->id);

			self::assertSame(1, $hard->managed_revision);

			self::assertIsString($hard->managed_at);

			self::assertSame(2, $hard->virtual_quantity);

			self::assertSame('24.6800', $hard->stored_amount);

			self::assertFalse($hard->stored_deleted);

			self::assertNull($hard->deleted_at);

			self::assertSame($hard->toArray(), self::readGeneratedRow($pdo, $hard->id));

			self::assertSame(1, GeneratedHardDeleteRecord::count());

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify result cache invalidation when generated and
	 * database-managed fields are explicitly refreshed.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnResultCacheRefresh(): void {
		$this->withCommittedGeneratedRecord(static function (PDO $pdo, int $id): void {
			self::assertFalse($pdo->inTransaction());

			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			self::assertTrue($config->getOrmResultsCacheEnabled());

			$conditions = ['id' => $id];

			$initial = self::readGeneratedRow($pdo, $id);

			/*
			 * Populate independent cache entries using
			 * different models and query conditions.
			 */
			$record = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $record);

			self::assertSame($initial, $record->toArray());

			self::assertSame('10.5000', $record->stored_amount);

			$cached = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $cached);

			self::assertNotSame($record, $cached);

			self::assertSame($initial, $cached->toArray());

			self::assertSame($initial, GeneratedHardDeleteRecord::findOne($conditions)?->toArray());

			$all = GeneratedRecord::all();

			self::assertCount(1, $all);

			self::assertSame($initial, $all[0]->toArray());

			$matches = GeneratedRecord::where([
				'stored_amount' => '10.5000'
			]);

			self::assertCount(1, $matches);

			self::assertSame($initial, $matches[0]->toArray());

			/*
			 * Cache an empty query result as well.
			 */
			self::assertNull(
				GeneratedRecord::findOne([
					'virtual_quantity' => null
				])
			);

			/*
			 * External writes change physical generated
			 * values without notifying the ORM cache.
			 */
			self::updateGeneratedCacheFixture($pdo, $id, 0, 2);

			$physical = self::readGeneratedRow($pdo, $id);

			self::assertNull($physical['virtual_quantity']);

			self::assertSame('0.0000', $physical['stored_amount']);

			self::assertSame(2, $physical['managed_revision']);

			self::assertSame($initial, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertSame($initial, GeneratedHardDeleteRecord::findOne($conditions)?->toArray());

			self::assertNull(
				GeneratedRecord::findOne([
					'virtual_quantity' => null
				])
			);

			/*
			 * Explicit refresh must bypass the result cache
			 * and invalidate previously cached query results.
			 */
			$record->refreshDatabaseManagedFields();

			self::assertSame(2, $record->quantity);

			self::assertNull($record->virtual_quantity);

			self::assertSame('0.0000', $record->stored_amount);

			self::assertSame(2, $record->managed_revision);

			self::assertSame($physical['managed_at'], $record->managed_at);

			/*
			 * Both model classes must now observe the
			 * current physical row through ordinary reads.
			 */
			self::assertSame($physical, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertSame($physical, GeneratedHardDeleteRecord::findOne($conditions)?->toArray());

			$all = GeneratedRecord::all();

			self::assertCount(1, $all);

			self::assertSame($physical, $all[0]->toArray());

			/*
			 * Previously cached positive and negative
			 * query results must also be invalidated.
			 */
			self::assertSame(
				[],
				GeneratedRecord::where([
					'stored_amount' => '10.5000'
				])
			);

			self::assertSame(
				$physical,
				GeneratedRecord::findOne([
					'virtual_quantity' => null
				])?->toArray()
			);

			/*
			 * A fresh read must invalidate old cached rows
			 * without populating the cache again.
			 */
			self::updateGeneratedCacheFixture($pdo, $id, 4, 3);

			self::assertSame($physical, GeneratedRecord::findOne($conditions)?->toArray());

			$fresh_physical = self::readGeneratedRow($pdo, $id);

			$fresh = GeneratedRecord::findOneFresh($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $fresh);

			self::assertSame($fresh_physical, $fresh->toArray());

			self::assertSame('21.0000', $fresh->stored_amount);

			self::updateGeneratedCacheFixture($pdo, $id, 5, 4);

			$latest_physical = self::readGeneratedRow($pdo, $id);

			$latest = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $latest);

			self::assertSame($latest_physical, $latest->toArray());

			self::assertSame('26.2500', $latest->stored_amount);

			self::assertSame(
				$latest_physical,
				GeneratedHardDeleteRecord::findOne($conditions)?->toArray()
			);

			/*
			 * An already hydrated model must retain its
			 * own values independently of other reads.
			 */
			self::assertSame($fresh_physical, $fresh->toArray());

			/*
			 * Remove the row through native SQL without
			 * invalidating the ORM result cache.
			 */
			$delete = $pdo->prepare('DELETE FROM `orm_contract_generated_records` ' . 'WHERE id = :id');

			self::assertTrue(
				$delete->execute([
					':id' => $id
				])
			);

			self::assertSame(1, $delete->rowCount());

			self::assertSame($latest_physical, GeneratedRecord::findOne($conditions)?->toArray());

			/*
			 * Even a failed explicit refresh must invalidate
			 * cached results while preserving model values.
			 */
			try {
				$latest->refreshDatabaseManagedFields();

				self::fail('Refreshing a missing database row must fail.');
			} catch (ODatabaseManagedRefreshException $exception) {
				self::assertFalse($exception->wasWriteExecuted());
			}

			self::assertSame($latest_physical, $latest->toArray());

			self::assertNull(GeneratedRecord::findOne($conditions));

			self::assertNull(GeneratedHardDeleteRecord::findOne($conditions));

			self::assertSame([], GeneratedRecord::all());

			self::assertFalse($pdo->inTransaction());
		});
	}

	/**
	 * Verify result cache coherence after ORM writes,
	 * transaction boundaries and generated-column changes.
	 *
	 * @return void
	 */
	public function testNativeGeneratedColumnResultCacheWritesAndTransactions(): void {
		$this->withCommittedGeneratedRecord(static function (PDO $pdo, int $id): void {
			self::assertFalse($pdo->inTransaction());

			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			self::assertTrue($config->getOrmResultsCacheEnabled());

			$conditions = ['id' => $id];

			$record = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $record);

			/*
			 * Warm positive and negative cache entries
			 * before an effective ORM update.
			 */
			self::assertSame(
				$id,
				GeneratedRecord::findOne([
					'stored_amount' => '10.5000'
				])?->id
			);

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_amount' => '15.7500'
				])
			);

			self::assertSame('10.5000', GeneratedHardDeleteRecord::findOne($conditions)?->stored_amount);

			self::assertCount(1, GeneratedRecord::all());

			/*
			 * UPDATE must refresh generated values and
			 * invalidate all previous result entries.
			 */
			$record->quantity = 3;

			self::assertTrue($record->save());

			self::assertSame('15.7500', $record->stored_amount);

			$committed = self::readGeneratedRow($pdo, $id);

			self::assertSame($committed, $record->toArray());

			self::assertSame($committed, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_amount' => '10.5000'
				])
			);

			self::assertSame(
				$id,
				GeneratedRecord::findOne([
					'stored_amount' => '15.7500'
				])?->id
			);

			self::assertSame($committed, GeneratedHardDeleteRecord::findOne($conditions)?->toArray());

			$all = GeneratedRecord::all();

			self::assertCount(1, $all);

			self::assertSame($committed, $all[0]->toArray());

			/*
			 * An active transaction must bypass existing
			 * cache entries and never retain its results.
			 */
			self::assertTrue($pdo->beginTransaction());

			self::updateGeneratedCacheFixture($pdo, $id, 0, 7);

			$transactional = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $transactional);

			self::assertSame('0.0000', $transactional->stored_amount);

			self::assertNull($transactional->virtual_quantity);

			self::assertSame(7, $transactional->managed_revision);

			self::updateGeneratedCacheFixture($pdo, $id, 4, 8);

			$transactional->refreshDatabaseManagedFields();

			self::assertSame('21.0000', $transactional->stored_amount);

			self::assertSame(8, $transactional->managed_revision);

			self::assertSame(
				self::readGeneratedRow($pdo, $id),
				GeneratedRecord::findOne($conditions)?->toArray()
			);

			self::assertTrue($pdo->rollBack());

			/*
			 * Values obtained inside the reverted
			 * transaction must not survive in the cache.
			 */
			self::assertSame($committed, self::readGeneratedRow($pdo, $id));

			self::assertSame($committed, GeneratedRecord::findOne($conditions)?->toArray());

			/*
			 * Repeat the transaction scenario with commit.
			 */
			self::assertTrue($pdo->beginTransaction());

			self::updateGeneratedCacheFixture($pdo, $id, 5, 9);

			self::assertSame('26.2500', GeneratedRecord::findOne($conditions)?->stored_amount);

			self::assertTrue($pdo->commit());

			/*
			 * Modify the committed row before the next
			 * normal ORM read. Transactional results must
			 * not have populated the cache.
			 */
			self::updateGeneratedCacheFixture($pdo, $id, 6, 10);

			$record = GeneratedRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedRecord::class, $record);

			self::assertSame('31.5000', $record->stored_amount);

			self::assertSame(10, $record->managed_revision);

			self::assertSame(self::readGeneratedRow($pdo, $id), $record->toArray());

			/*
			 * Warm generated boolean query results
			 * before soft deletion.
			 */
			self::assertSame(
				$id,
				GeneratedRecord::findOne([
					'stored_deleted' => false
				])?->id
			);

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_deleted' => true
				])
			);

			self::assertFalse(GeneratedHardDeleteRecord::findOne($conditions)?->stored_deleted);

			self::assertTrue($record->delete());

			self::assertTrue($record->stored_deleted);

			$deleted = self::readGeneratedRow($pdo, $id);

			self::assertSame($deleted, $record->toArray());

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_deleted' => false
				])
			);

			self::assertSame(
				$deleted,
				GeneratedRecord::findOne([
					'stored_deleted' => true
				])?->toArray()
			);

			/*
			 * Hard deletion must invalidate cached results
			 * belonging to both models of the physical table.
			 */
			$hard = GeneratedHardDeleteRecord::findOne($conditions);

			self::assertInstanceOf(GeneratedHardDeleteRecord::class, $hard);

			self::assertSame($deleted, $hard->toArray());

			self::assertSame($deleted, GeneratedRecord::findOne($conditions)?->toArray());

			self::assertCount(1, GeneratedRecord::all());

			self::assertTrue($hard->delete());

			self::assertNull(GeneratedHardDeleteRecord::findOne($conditions));

			self::assertNull(GeneratedRecord::findOne($conditions));

			self::assertNull(
				GeneratedRecord::findOne([
					'stored_deleted' => true
				])
			);

			self::assertSame([], GeneratedRecord::all());

			self::assertSame(0, GeneratedRecord::count());

			self::assertFalse($pdo->inTransaction());
		});
	}

	/**
	 * Read generated and database-managed values directly through PDO.
	 *
	 * Normalize only the integer and boolean representations that
	 * can differ between PDO configurations. Decimal and temporal
	 * values must retain their exact string representations.
	 *
	 * @param PDO $pdo Active database connection.
	 * @param int $id Record identifier.
	 *
	 * @return array<string, mixed> Native database row.
	 */
	private static function readGeneratedRow(PDO $pdo, int $id): array {
		$statement = $pdo->prepare(
			'SELECT id, quantity, ' .
				'CAST(unit_price AS CHAR) AS unit_price, ' .
				'label, managed_revision, managed_at, ' .
				'created_at, updated_at, deleted_at, ' .
				'virtual_quantity, ' .
				'CAST(stored_amount AS CHAR) AS stored_amount, ' .
				'virtual_label, stored_deleted ' .
				'FROM `orm_contract_generated_records` ' .
				'WHERE id = :id'
		);

		self::assertTrue(
			$statement->execute([
				':id' => $id
			])
		);

		$row = $statement->fetch(PDO::FETCH_ASSOC);

		self::assertIsArray($row);

		foreach (['id', 'quantity', 'managed_revision', 'virtual_quantity'] as $field_name) {
			$value = $row[$field_name];

			if ($value === null) {
				continue;
			}

			self::assertTrue(
				is_int($value) || (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1)
			);

			$row[$field_name] = (int) $value;
		}

		self::assertContains($row['stored_deleted'], [0, 1, '0', '1', false, true]);

		$row['stored_deleted'] = (bool) $row['stored_deleted'];

		self::assertIsString($row['unit_price']);
		self::assertIsString($row['stored_amount']);
		self::assertIsString($row['managed_at']);

		return $row;
	}

	/**
	 * Verify exact native MariaDB unsigned integer conversions.
	 *
	 * This test does not create tables or modify persisted data.
	 */
	public function testNativeUnsignedBigintConversion(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$maximum = '18446744073709551615';
			$previous = '18446744073709551614';

			$statement = $pdo->prepare(
				'SELECT ' .
					'CAST(:maximum AS UNSIGNED) AS maximum_value, ' .
					'CAST(:previous AS UNSIGNED) AS previous_value, ' .
					'(CAST(:left_value AS UNSIGNED) = ' .
					'CAST(:right_value AS UNSIGNED)) AS equal_values'
			);

			$statement->bindValue(':maximum', $maximum, PDO::PARAM_STR);

			$statement->bindValue(':previous', $previous, PDO::PARAM_STR);

			$statement->bindValue(':left_value', $maximum, PDO::PARAM_STR);

			$statement->bindValue(':right_value', $previous, PDO::PARAM_STR);

			self::assertTrue($statement->execute());

			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($row);

			self::assertSame($maximum, (string) $row['maximum_value']);

			self::assertSame($previous, (string) $row['previous_value']);

			self::assertSame(0, (int) $row['equal_values']);
		});
	}

	/**
	 * Verify native unsigned integer introspection, model
	 * generation, identity recovery and CRUD operations.
	 */
	public function testNativeUnsignedModelRoundTrip(): void {
		if (PHP_INT_SIZE < 8) {
			self::markTestSkipped('INT UNSIGNED requires 64-bit PHP.');
		}

		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$maximum = '18446744073709551615';
			$previous = '18446744073709551614';
			$updated = '18446744073709551613';

			/*
			 * Read the actual MariaDB column and primary
			 * key metadata through the ORM generator.
			 */
			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$columns = $get_columns->invoke($task, 'orm_contract_unsigned_records');

			self::assertIsArray($columns);
			self::assertCount(8, $columns);

			$get_pk = new ReflectionMethod($task, 'getPK');

			$definition = $get_pk->invoke($task, [
				'name' => 'orm_contract_unsigned_records',
				'fields' => $columns
			]);

			self::assertIsArray($definition);

			$fields = array_column($definition['fields'], null, 'name');

			self::assertSame('OPK', $fields['id']['decorator']);

			self::assertSame('OField::BIGINT', $fields['id']['type']);

			self::assertSame('string', $fields['id']['attribute_type']);

			self::assertTrue($fields['id']['unsigned']);

			self::assertTrue($fields['id']['incr']);

			$expected_fields = [
				'tiny' => [OField::TINYINT, 255],
				'small' => [OField::SMALLINT, 65535],
				'medium' => [OField::MEDIUMINT, 16777215],
				'quantity' => [OField::INT, 4294967295],
				'large_value' => [OField::BIGINT, $maximum]
			];

			foreach ($expected_fields as $name => [$type, $default]) {
				self::assertSame('OField::' . $type, $fields[$name]['type']);

				self::assertSame(
					$type === OField::BIGINT ? 'string' : 'int',
					$fields[$name]['attribute_type']
				);

				self::assertTrue($fields[$name]['unsigned']);

				self::assertFalse($fields[$name]['nullable']);

				self::assertSame($default, $fields[$name]['default']);
			}

			/*
			 * Generate the actual PHP model in the
			 * isolated temporary project.
			 */
			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

			$short_class_name = 'OrmContractUnsignedRecords';

			$path = $config->getDir('base') . $short_class_name . '.php';

			self::assertSame(
				'ok',
				OBuild::addModelClass([
					'table_name' => $short_class_name,
					'class_file' => $path,
					'fields' => $definition['fields'],
					'refs' => []
				])
			);

			self::assertFileExists($path);

			require_once $path;

			$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

			$prototype = new $class_name();

			$schema = $prototype->getModel();

			self::assertSame('orm_contract_unsigned_records', $schema['table_name']);

			$sql = $prototype->toSQL();

			self::assertStringContainsString('`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', $sql);

			foreach ($expected_fields as $name => [$type, $default]) {
				self::assertStringContainsString(
					"`{$name}` {$type} UNSIGNED NOT NULL DEFAULT {$default}",
					$sql
				);
			}

			/*
			 * Insert a row using all default values.
			 */
			$first = $class_name::create();

			self::assertTrue($first->save());
			self::assertIsString($first->id);

			$first_id = $first->id;

			foreach ($expected_fields as $name => [$type, $default]) {
				self::assertSame($default, $first->$name);
			}

			/*
			 * Insert another row with a different
			 * unsigned BIGINT boundary value.
			 */
			$second = $class_name::create([
				'tiny' => 0,
				'small' => 0,
				'medium' => 0,
				'quantity' => 0,
				'large_value' => $previous
			]);

			self::assertTrue($second->save());
			self::assertIsString($second->id);

			$second_id = $second->id;

			self::assertNotSame($first_id, $second_id);

			/*
			 * Both generated identities must exceed
			 * the signed PHP integer range.
			 */
			foreach ([$first_id, $second_id] as $id) {
				self::assertTrue(
					strlen($id) > 19 || (strlen($id) === 19 && strcmp($id, '9223372036854775807') > 0),
					'Expected an identity above PHP_INT_MAX.'
				);
			}

			/*
			 * Independently verify the stored identities
			 * and values through native MariaDB SQL.
			 */
			$rows = $pdo
				->query(
					'SELECT CAST(id AS CHAR) AS id, ' .
						'CAST(large_value AS CHAR) AS large_value ' .
						'FROM `orm_contract_unsigned_records` ' .
						'ORDER BY id'
				)
				->fetchAll(PDO::FETCH_ASSOC);

			self::assertSame(
				[
					[
						'id' => $first_id,
						'large_value' => $maximum
					],
					[
						'id' => $second_id,
						'large_value' => $previous
					]
				],
				$rows
			);

			/*
			 * Verify exact primary key and field comparisons.
			 */
			$found = $class_name::findOne([
				'id' => $first_id
			]);

			self::assertInstanceOf(OModel::class, $found);

			self::assertSame($first_id, $found->id);

			foreach ($expected_fields as $name => [$type, $default]) {
				self::assertSame($default, $found->$name);
			}

			$matches = $class_name::where([
				'large_value' => $maximum
			]);

			self::assertCount(1, $matches);

			self::assertSame($first_id, $matches[0]->id);

			self::assertSame(
				1,
				$class_name::count([
					'large_value' => $previous
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'id' => $second_id
				])
			);

			self::assertSame(2, $class_name::count());

			self::assertCount(2, $class_name::all());

			/*
			 * Verify that JSON serialization preserves
			 * both unsigned BIGINT values as strings.
			 */
			$json = json_decode($found->toJSON(), true, 512, JSON_THROW_ON_ERROR);

			self::assertIsArray($json);

			self::assertSame($first_id, $json['id']);

			self::assertSame($maximum, $json['large_value']);

			/*
			 * Update only the first row.
			 */
			$found->large_value = $updated;

			self::assertTrue($found->save());

			self::assertSame(
				$updated,
				$class_name::findOneFresh([
					'id' => $first_id
				])?->large_value
			);

			self::assertSame(
				$previous,
				$class_name::findOneFresh([
					'id' => $second_id
				])?->large_value
			);

			self::assertSame(
				0,
				$class_name::count([
					'large_value' => $maximum
				])
			);

			/*
			 * Delete only the first row.
			 */
			self::assertTrue($found->delete());

			self::assertNull(
				$class_name::findOneFresh([
					'id' => $first_id
				])
			);

			self::assertSame(
				$previous,
				$class_name::findOneFresh([
					'id' => $second_id
				])?->large_value
			);

			self::assertSame(1, $class_name::count());

			/*
			 * Leave the second row in the transaction.
			 * The integration harness must roll it back
			 * and independently verify the empty table.
			 */
		});
	}

	/**
	 * Verify native floating-point and decimal introspection,
	 * generation, persistence and exact numeric comparisons.
	 */
	public function testNativeNumericModelRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$signed_default = '-12345678901234567890.1234';
			$signed_next = '-12345678901234567890.1233';

			$maximum = '99999999999999999999.9999';
			$previous = '99999999999999999999.9998';

			$precise_double = 1.2345678901234567;

			/*
			 * Read real MariaDB metadata.
			 */
			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$columns = $get_columns->invoke($task, 'orm_contract_numeric_records');

			self::assertIsArray($columns);
			self::assertCount(10, $columns);

			$get_pk = new ReflectionMethod($task, 'getPK');

			$definition = $get_pk->invoke($task, [
				'name' => 'orm_contract_numeric_records',
				'fields' => $columns
			]);

			self::assertIsArray($definition);

			$fields = array_column($definition['fields'], null, 'name');

			self::assertSame('OPK', $fields['id']['decorator']);

			self::assertSame('OField::INT', $fields['id']['type']);

			self::assertTrue($fields['id']['incr']);

			$expected_fields = [
				'signed_float' => [OField::FLOAT, false, -12.5],
				'unsigned_float' => [OField::FLOAT, true, 12.5],
				'signed_double' => [OField::DOUBLE, false, -1.25],
				'unsigned_double' => [OField::DOUBLE, true, 1.25],
				'signed_decimal' => [OField::DECIMAL, false, $signed_default],
				'unsigned_decimal' => [OField::DECIMAL, true, $maximum],
				'nullable_decimal' => [OField::DECIMAL, true, null]
			];

			foreach ($expected_fields as $name => [$type, $unsigned, $default]) {
				self::assertSame('OField::' . $type, $fields[$name]['type']);

				self::assertSame(
					$type === OField::DECIMAL ? 'string' : 'float',
					$fields[$name]['attribute_type']
				);

				self::assertSame($unsigned, $fields[$name]['unsigned'] ?? false);

				self::assertSame($default, $fields[$name]['default'] ?? null);

				self::assertSame($name === 'nullable_decimal', $fields[$name]['nullable']);

				if ($type === OField::DECIMAL) {
					self::assertSame(24, $fields[$name]['precision']);

					self::assertSame(4, $fields[$name]['scale']);
				}
			}

			/*
			 * Generate the actual ORM model.
			 */
			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

			$short_class_name = 'OrmContractNumericRecords';

			$path = $config->getDir('base') . $short_class_name . '.php';

			self::assertSame(
				'ok',
				OBuild::addModelClass([
					'table_name' => $short_class_name,
					'class_file' => $path,
					'fields' => $definition['fields'],
					'refs' => []
				])
			);

			self::assertFileExists($path);

			require_once $path;

			$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

			$prototype = new $class_name();

			$schema = $prototype->getModel();

			self::assertSame('orm_contract_numeric_records', $schema['table_name']);

			foreach ($expected_fields as $name => [$type, $unsigned, $default]) {
				self::assertSame($type, $schema['fields'][$name]['type']);

				self::assertSame($unsigned, $schema['fields'][$name]['unsigned']);

				self::assertSame($default, $schema['fields'][$name]['default']);
			}

			$sql = $prototype->toSQL();

			foreach (
				[
					'`id` INT NOT NULL AUTO_INCREMENT',
					'`signed_float` FLOAT NOT NULL DEFAULT -12.5',
					'`unsigned_float` FLOAT UNSIGNED NOT NULL DEFAULT 12.5',
					'`signed_double` DOUBLE NOT NULL DEFAULT -1.25',
					'`unsigned_double` DOUBLE UNSIGNED NOT NULL DEFAULT 1.25',
					"`signed_decimal` DECIMAL(24,4) NOT NULL DEFAULT {$signed_default}",
					"`unsigned_decimal` DECIMAL(24,4) UNSIGNED NOT NULL DEFAULT {$maximum}",
					'`nullable_decimal` DECIMAL(24,4) UNSIGNED'
				]
				as $expected_sql
			) {
				self::assertStringContainsString($expected_sql, $sql);
			}

			/*
			 * Insert a record using the original database defaults.
			 */
			$first = $class_name::create();

			self::assertTrue($first->save());

			self::assertIsInt($first->id);

			$first_id = $first->id;

			$first_found = $class_name::findOneFresh([
				'id' => $first_id
			]);

			self::assertInstanceOf(OModel::class, $first_found);

			foreach ($expected_fields as $name => [$type, $unsigned, $default]) {
				self::assertSame($default, $first_found->$name);
			}

			/*
			 * Insert adjacent decimal values and approximate
			 * floating-point values under reduced PHP precision.
			 */
			$previous_precision = ini_get('precision');

			self::assertIsString($previous_precision);

			ini_set('precision', '6');

			try {
				$second = $class_name::create([
					'signed_float' => -0.1,
					'unsigned_float' => 0.1,
					'signed_double' => -$precise_double,
					'unsigned_double' => $precise_double,
					'signed_decimal' => $signed_next,
					'unsigned_decimal' => $previous,
					'nullable_decimal' => '0.0001'
				]);

				self::assertTrue($second->save());
			} finally {
				ini_set('precision', $previous_precision);
			}

			self::assertIsInt($second->id);

			$second_id = $second->id;

			self::assertNotSame($first_id, $second_id);

			$second_found = $class_name::findOneFresh([
				'id' => $second_id
			]);

			self::assertInstanceOf(OModel::class, $second_found);

			self::assertEqualsWithDelta(-0.1, $second_found->signed_float, 0.0000001);

			self::assertEqualsWithDelta(0.1, $second_found->unsigned_float, 0.0000001);

			self::assertSame(-$precise_double, $second_found->signed_double);

			self::assertSame($precise_double, $second_found->unsigned_double);

			self::assertSame($signed_next, $second_found->signed_decimal);

			self::assertSame($previous, $second_found->unsigned_decimal);

			self::assertSame('0.0001', $second_found->nullable_decimal);

			/*
			 * Independently verify the stored values using native SQL.
			 */
			$statement = $pdo->prepare(
				'SELECT signed_float, unsigned_float, ' .
					'signed_double, unsigned_double, ' .
					'CAST(signed_decimal AS CHAR) AS signed_decimal, ' .
					'CAST(unsigned_decimal AS CHAR) AS unsigned_decimal, ' .
					'CAST(nullable_decimal AS CHAR) AS nullable_decimal ' .
					'FROM `orm_contract_numeric_records` ' .
					'WHERE id = :id'
			);

			$statement->bindValue(':id', $second_id, PDO::PARAM_INT);

			self::assertTrue($statement->execute());

			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($row);

			self::assertEqualsWithDelta(0.1, (float) $row['unsigned_float'], 0.0000001);

			self::assertSame($precise_double, (float) $row['unsigned_double']);

			self::assertSame($signed_next, $row['signed_decimal']);

			self::assertSame($previous, $row['unsigned_decimal']);

			self::assertSame('0.0001', $row['nullable_decimal']);

			/*
			 * Exact decimal conditions must distinguish adjacent values.
			 */
			foreach (
				[
					['unsigned_decimal', $maximum, $first_id],
					['unsigned_decimal', $previous, $second_id],
					['signed_decimal', $signed_default, $first_id],
					['signed_decimal', $signed_next, $second_id]
				]
				as [$field, $value, $expected_id]
			) {
				$matches = $class_name::where([
					$field => $value
				]);

				self::assertCount(1, $matches);

				self::assertSame($expected_id, $matches[0]->id);

				self::assertSame(
					1,
					$class_name::count([
						$field => $value
					])
				);
			}

			/*
			 * Verify floating-point conditions with exactly
			 * representable values.
			 */
			self::assertSame(
				$first_id,
				$class_name::findOne([
					'unsigned_float' => 12.5
				])?->id
			);

			self::assertSame(
				$first_id,
				$class_name::findOne([
					'unsigned_double' => 1.25
				])?->id
			);

			self::assertSame(
				1,
				$class_name::count([
					'nullable_decimal' => null
				])
			);

			self::assertSame(2, $class_name::count());

			self::assertCount(2, $class_name::all());

			/*
			 * Verify lossless decimal JSON serialization.
			 */
			$json = json_decode($first_found->toJSON(), true, 512, JSON_THROW_ON_ERROR);

			self::assertIsArray($json);

			self::assertSame($maximum, $json['unsigned_decimal']);

			self::assertSame($signed_default, $json['signed_decimal']);

			self::assertNull($json['nullable_decimal']);

			/*
			 * Invalid unsigned values must not modify existing rows.
			 */
			foreach (
				[
					'unsigned_float' => -1.0,
					'unsigned_double' => -1.0,
					'unsigned_decimal' => '-0.0001'
				]
				as $field => $invalid_value
			) {
				$invalid = $class_name::findOneFresh([
					'id' => $first_id
				]);

				self::assertInstanceOf(OModel::class, $invalid);

				$original_value = $invalid->$field;

				$invalid->$field = $invalid_value;

				try {
					$invalid->save();

					self::fail("Negative unsigned field '{$field}' was accepted.");
				} catch (UnexpectedValueException $exception) {
					self::assertStringContainsString($field, $exception->getMessage());
				}

				self::assertSame(
					$original_value,
					$class_name::findOneFresh([
						'id' => $first_id
					])?->$field
				);
			}

			/*
			 * Update every numeric family.
			 */
			$updated_values = [
				'signed_float' => -2.5,
				'unsigned_float' => 2.5,
				'signed_double' => -2.25,
				'unsigned_double' => 2.25,
				'signed_decimal' => '-0.0001',
				'unsigned_decimal' => '0.0001',
				'nullable_decimal' => '0.0000'
			];

			foreach ($updated_values as $name => $value) {
				$first_found->$name = $value;
			}

			self::assertTrue($first_found->save());

			$updated = $class_name::findOneFresh([
				'id' => $first_id
			]);

			self::assertInstanceOf(OModel::class, $updated);

			foreach ($updated_values as $name => $value) {
				self::assertSame($value, $updated->$name);
			}

			self::assertSame(
				0,
				$class_name::count([
					'unsigned_decimal' => $maximum
				])
			);

			self::assertSame(
				$previous,
				$class_name::findOneFresh([
					'id' => $second_id
				])?->unsigned_decimal
			);

			/*
			 * Delete only the first record.
			 */
			self::assertTrue($updated->delete());

			self::assertNull(
				$class_name::findOneFresh([
					'id' => $first_id
				])
			);

			self::assertSame(
				$previous,
				$class_name::findOneFresh([
					'id' => $second_id
				])?->unsigned_decimal
			);

			self::assertSame(1, $class_name::count());

			/*
			 * Leave the second record in the transaction.
			 * The integration harness must roll it back
			 * and verify the empty dedicated schema.
			 */
		});
	}

	/**
	 * Verify the native textual fixture and its physical default values.
	 *
	 * The record is inserted directly through PDO so that MariaDB applies
	 * its own defaults independently of ORM normalization and generation.
	 *
	 * The authorized integration harness rolls back the inserted record.
	 */
	public function testNativeTextFixtureDefaults(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

			self::assertIsString($sql_mode);

			self::assertNotEmpty(
				array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], explode(',', $sql_mode)),
				'Native textual acceptance requires strict MariaDB SQL mode.'
			);

			$code = 'Ké雪🚀';

			$statement = $pdo->prepare(
				'INSERT INTO `orm_contract_text_records` ' .
					'(`code`, `created_at`, `updated_at`) ' .
					'VALUES (:code, :created_at, :updated_at)'
			);

			self::assertTrue(
				$statement->execute([
					'code' => $code,
					'created_at' => '2026-01-01 00:00:00.000',
					'updated_at' => '2026-01-01 00:00:00.000'
				])
			);

			$statement = $pdo->prepare(
				'SELECT `code`, `fixed_value`, `varchar_value`, ' .
					'`tiny_value`, `medium_value`, `long_value` ' .
					'FROM `orm_contract_text_records` ' .
					'WHERE `code` = :code'
			);

			self::assertTrue(
				$statement->execute([
					'code' => $code
				])
			);

			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($row);

			self::assertSame(
				[
					'code' => $code,
					'fixed_value' => 'é雪🚀x',
					'varchar_value' => 'NULL',
					'tiny_value' => "O'Brien",
					'medium_value' => 'C:\\tmp\\file',
					'long_value' => null
				],
				$row
			);

			self::assertSame(10, strlen($row['fixed_value']));

			self::assertSame(4, preg_match_all('/./us', $row['fixed_value']));

			/*
			 * Decode real MariaDB metadata independently of the physical
			 * default values already verified above.
			 */
			$metadata = $pdo
				->query(
					'SELECT COLUMN_NAME, COLUMN_DEFAULT ' .
						'FROM information_schema.COLUMNS ' .
						'WHERE TABLE_SCHEMA = DATABASE() ' .
						"AND TABLE_NAME = 'orm_contract_text_records' " .
						"AND COLUMN_NAME IN ('varchar_value', 'tiny_value', " .
						"'medium_value', 'long_value')"
				)
				->fetchAll(PDO::FETCH_KEY_PAIR);

			$task = new GenerateModelFromDBTask();

			$parser = new ReflectionMethod($task, 'parseColumnDefault');

			$expected_defaults = [
				'varchar_value' => ['NULL', 'OField::VARCHAR'],
				'tiny_value' => ["O'Brien", 'OField::TINYTEXT'],
				'medium_value' => ['C:\\tmp\\file', 'OField::MEDIUMTEXT'],
				'long_value' => [null, 'OField::LONGTEXT']
			];

			foreach ($expected_defaults as $field => [$expected, $type]) {
				self::assertArrayHasKey($field, $metadata);

				self::assertSame(
					$expected,
					$parser->invoke($task, $field, 'string', $metadata[$field], $type)
				);
			}

			/*
			 * Verify whether DEFAULT() preserves supplementary Unicode
			 * characters when a physical record exists.
			 */
			$physical_default = $pdo
				->query('SELECT HEX(DEFAULT(`fixed_value`)) ' . 'FROM `orm_contract_text_records` LIMIT 1')
				->fetchColumn();

			self::assertSame(strtoupper(bin2hex('é雪🚀x')), $physical_default);

			self::assertSame(
				1,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_text_records`')->fetchColumn()
			);
		});
	}

	/**
	 * Verify lossless textual default introspection without modifying data.
	 *
	 * Empty tables may expose lossy CHAR/VARCHAR metadata.
	 * A physical record allows the native default to be recovered
	 * independently of the actual value stored in that record.
	 */
	public function testNativeTextDefaultRecovery(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$read_default = new ReflectionMethod($task, 'readNativeTextDefault');

			$get_columns = new ReflectionMethod($task, 'getColumns');

			/*
			 * Byte-limited textual defaults are accessible even
			 * when the physical table contains no records.
			 */
			self::assertSame(
				"O'Brien",
				$read_default->invoke($task, 'orm_contract_text_records', 'tiny_value', OField::TINYTEXT)
			);

			self::assertSame(
				'C:\\tmp\\file',
				$read_default->invoke(
					$task,
					'orm_contract_text_records',
					'medium_value',
					OField::MEDIUMTEXT
				)
			);

			self::assertNull(
				$read_default->invoke($task, 'orm_contract_text_records', 'long_value', OField::LONGTEXT)
			);

			/*
			 * An empty table must either provide the exact default
			 * or cause an explicit recovery failure.
			 */
			try {
				$columns = $get_columns->invoke($task, 'orm_contract_text_records');

				$fields = array_column($columns, null, 'name');

				self::assertSame('é雪🚀x', $fields['fixed_value']['default']);
			} catch (RuntimeException $exception) {
				$raw_default = $pdo
					->query(
						'SELECT HEX(CONVERT(COLUMN_DEFAULT USING utf8mb4)) ' .
							'FROM information_schema.COLUMNS ' .
							'WHERE TABLE_SCHEMA = DATABASE() ' .
							"AND TABLE_NAME = 'orm_contract_text_records' " .
							"AND COLUMN_NAME = 'fixed_value'"
					)
					->fetchColumn();

				self::assertSame(strtoupper(bin2hex("'é雪?x'")), $raw_default);

				self::assertStringContainsString(
					'Cannot safely recover textual default for ' . "'orm_contract_text_records.fixed_value'",
					$exception->getMessage()
				);
			}

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_text_records`')->fetchColumn()
			);

			/*
			 * Create an authorized rollback-only fixture whose
			 * stored value differs from the physical column default.
			 */
			$statement = $pdo->prepare(
				'INSERT INTO `orm_contract_text_records` ' .
					'(`code`, `fixed_value`, `varchar_value`, ' .
					'`created_at`, `updated_at`) ' .
					'VALUES (:code, :fixed_value, :varchar_value, ' .
					':created_at, :updated_at)'
			);

			self::assertTrue(
				$statement->execute([
					'code' => 'DEMO',
					'fixed_value' => 'data',
					'varchar_value' => 'diff',
					'created_at' => '2026-01-01 00:00:00.000',
					'updated_at' => '2026-01-01 00:00:00.000'
				])
			);

			/*
			 * Introspection must recover actual column defaults,
			 * not the values stored in the existing record.
			 */
			$columns = $get_columns->invoke($task, 'orm_contract_text_records');

			$fields = array_column($columns, null, 'name');

			$expected_defaults = [
				'fixed_value' => 'é雪🚀x',
				'varchar_value' => 'NULL',
				'tiny_value' => "O'Brien",
				'medium_value' => 'C:\\tmp\\file',
				'long_value' => null
			];

			foreach ($expected_defaults as $field => $default) {
				self::assertArrayHasKey($field, $fields);

				self::assertSame($default, $fields[$field]['default'] ?? null);
			}

			/*
			 * Verify that introspection has not modified the fixture.
			 */
			$row = $pdo
				->query(
					'SELECT `code`, `fixed_value`, `varchar_value` ' . 'FROM `orm_contract_text_records`'
				)
				->fetch(PDO::FETCH_ASSOC);

			self::assertSame(
				[
					'code' => 'DEMO',
					'fixed_value' => 'data',
					'varchar_value' => 'diff'
				],
				$row
			);

			self::assertSame(
				1,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_text_records`')->fetchColumn()
			);
		});
	}

	/**
	 * Verify generated textual SQL literals under both MariaDB
	 * backslash escape modes.
	 *
	 * Only session-local SQL mode settings and read-only SELECT
	 * statements are used.
	 */
	public function testNativeTextSqlDefaultLiterals(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$original_sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

			self::assertIsString($original_sql_mode);

			$mode_flags = array_values(
				array_diff(explode(',', $original_sql_mode), ['', 'NO_BACKSLASH_ESCAPES'])
			);

			$sql_modes = [
				implode(',', $mode_flags),
				implode(',', [...$mode_flags, 'NO_BACKSLASH_ESCAPES'])
			];

			$values = [
				'A\\B',
				"O\\'Brien",
				"line\n\t",
				'C:\\tmp\\file',
				"🚀\0\x08\r\x1a\x7f",
				"O'Brien 🚀",
				'',
				'NULL'
			];

			$quote = new ReflectionMethod(OModel::class, 'quoteCanonicalTextDefault');

			$set_mode = $pdo->prepare('SET SESSION sql_mode = :sql_mode');

			try {
				foreach ($sql_modes as $sql_mode) {
					self::assertTrue(
						$set_mode->execute([
							'sql_mode' => $sql_mode
						])
					);

					foreach ($values as $value) {
						$literal = $quote->invoke(null, $value);

						self::assertIsString($literal);

						$actual = $pdo->query('SELECT HEX(' . $literal . ')')->fetchColumn();

						self::assertSame(
							strtoupper(bin2hex($value)),
							$actual,
							"Generated default changed under SQL mode '{$sql_mode}'."
						);
					}
				}
			} finally {
				self::assertTrue(
					$set_mode->execute([
						'sql_mode' => $original_sql_mode
					])
				);
			}
		});
	}

	/**
	 * Verify the complete textual ORM contract against native MariaDB.
	 *
	 * The model is generated from real database metadata and used
	 * for CRUD, Unicode queries, default handling and length validation.
	 *
	 * All fixture writes remain inside the authorized rollback-only
	 * transaction.
	 */
	public function testNativeTextualModelRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$table_name = 'orm_contract_text_records';

			$sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

			self::assertIsString($sql_mode);

			$mode_flags = explode(',', $sql_mode);

			self::assertNotEmpty(
				array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], $mode_flags)
			);

			/*
			 * Provide a physical row for supplementary Unicode
			 * default recovery during introspection.
			 */
			$statement = $pdo->prepare(
				'INSERT INTO `orm_contract_text_records` ' .
					'(`code`, `created_at`, `updated_at`) ' .
					'VALUES (:code, :created_at, :updated_at)'
			);

			self::assertTrue(
				$statement->execute([
					'code' => 'SEED',
					'created_at' => '2026-01-01 00:00:00.000',
					'updated_at' => '2026-01-01 00:00:00.000'
				])
			);

			/*
			 * Read native column and primary key metadata.
			 */
			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$columns = $get_columns->invoke($task, $table_name);

			self::assertIsArray($columns);
			self::assertCount(8, $columns);

			$get_pk = new ReflectionMethod($task, 'getPK');

			$definition = $get_pk->invoke($task, [
				'name' => $table_name,
				'fields' => $columns
			]);

			self::assertIsArray($definition);

			$metadata = array_column($definition['fields'], null, 'name');

			self::assertSame('OPK', $metadata['code']['decorator']);
			self::assertSame('OField::CHAR', $metadata['code']['type']);
			self::assertSame('string', $metadata['code']['attribute_type']);
			self::assertFalse($metadata['code']['incr']);
			self::assertSame(4, $metadata['code']['max']);

			$expected_types = [
				'code' => OField::CHAR,
				'fixed_value' => OField::CHAR,
				'varchar_value' => OField::VARCHAR,
				'tiny_value' => OField::TINYTEXT,
				'medium_value' => OField::MEDIUMTEXT,
				'long_value' => OField::LONGTEXT
			];

			/*
			 * Recover the actual physical collations independently
			 * of the ORM introspection implementation.
			 */
			$physical_collations = $pdo
				->query(
					'SELECT COLUMN_NAME, COLLATION_NAME ' .
						'FROM information_schema.COLUMNS ' .
						'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
						"AND BINARY TABLE_NAME = 'orm_contract_text_records' " .
						'AND CHARACTER_SET_NAME IS NOT NULL ' .
						'ORDER BY ORDINAL_POSITION'
				)
				->fetchAll(PDO::FETCH_KEY_PAIR);

			self::assertSame(array_keys($expected_types), array_keys($physical_collations));

			foreach ($physical_collations as $field => $collation) {
				self::assertIsString($collation);

				self::assertSame($collation, $metadata[$field]['collation']);
			}

			$expected_defaults = [
				'fixed_value' => 'é雪🚀x',
				'varchar_value' => 'NULL',
				'tiny_value' => "O'Brien",
				'medium_value' => 'C:\\tmp\\file',
				'long_value' => null
			];

			/*
			 * Generate and load the native model.
			 */
			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

			$short_class_name = 'OrmContractTextRecords';

			$path = $config->getDir('base') . $short_class_name . '.php';

			self::assertSame(
				'ok',
				OBuild::addModelClass([
					'table_name' => $short_class_name,
					'class_file' => $path,
					'fields' => $definition['fields'],
					'refs' => []
				])
			);

			self::assertFileExists($path);

			require_once $path;

			$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

			$prototype = new $class_name();

			self::assertInstanceOf(OModel::class, $prototype);

			$schema = $prototype->getModel();

			self::assertSame($table_name, $schema['table_name']);

			self::assertSame(['code'], $schema['primary_key']);

			self::assertFalse($schema['fields']['code']['auto_increment']);

			foreach ($expected_types as $field => $type) {
				self::assertSame($type, $schema['fields'][$field]['type']);

				self::assertSame($field === 'long_value', $schema['fields'][$field]['nullable']);

				self::assertSame($physical_collations[$field], $schema['fields'][$field]['collation']);
			}

			foreach ($expected_defaults as $field => $default) {
				self::assertSame($default, $schema['fields'][$field]['default']);
			}

			self::assertSame(4, $schema['fields']['fixed_value']['max']);
			self::assertSame(4, $schema['fields']['varchar_value']['max']);
			self::assertSame(255, $schema['fields']['tiny_value']['max']);
			self::assertSame(16777215, $schema['fields']['medium_value']['max']);

			self::assertSame(
				OTextType::getMaximumByteLength(OField::LONGTEXT),
				$schema['fields']['long_value']['max']
			);

			self::assertSame(3, $schema['fields']['created_at']['timestamp_precision']);

			self::assertSame(3, $schema['fields']['updated_at']['timestamp_precision']);

			/*
			 * Verify the regenerated SQL without executing DDL.
			 */
			$sql = $prototype->toSQL();

			$expected_sql = [
				"`code` CHAR(4) COLLATE {$physical_collations['code']} NOT NULL",
				"`fixed_value` CHAR(4) COLLATE {$physical_collations['fixed_value']} NOT NULL DEFAULT 'é雪🚀x'",
				"`varchar_value` VARCHAR(4) COLLATE {$physical_collations['varchar_value']} NOT NULL DEFAULT 'NULL'",
				"`tiny_value` TINYTEXT COLLATE {$physical_collations['tiny_value']} NOT NULL DEFAULT 'O''Brien'",
				"`medium_value` MEDIUMTEXT COLLATE {$physical_collations['medium_value']} NOT NULL DEFAULT (CONVERT(UNHEX('433A5C746D705C66696C65') USING utf8mb4))",
				"`long_value` LONGTEXT COLLATE {$physical_collations['long_value']}",
				'`created_at` DATETIME(3)',
				'`updated_at` DATETIME(3)',
				'PRIMARY KEY (`code`)'
			];

			foreach ($expected_sql as $sql_definition) {
				self::assertStringContainsString($sql_definition, $sql);
			}

			self::assertStringNotContainsString('AUTO_INCREMENT', $sql);

			/*
			 * Remove the seed using the generated model.
			 */
			$seed = $class_name::findOneFresh([
				'code' => 'SEED'
			]);

			self::assertInstanceOf(OModel::class, $seed);
			self::assertTrue($seed->delete());
			self::assertSame(0, $class_name::count());

			/*
			 * Insert a record using the recovered model defaults.
			 */
			$first_code = 'Fé雪🚀';

			$first = $class_name::create([
				'code' => $first_code
			]);

			self::assertTrue($first->save());
			self::assertSame($first_code, $first->code);

			$first_found = $class_name::findOne([
				'code' => $first_code
			]);

			self::assertInstanceOf(OModel::class, $first_found);

			foreach ($expected_defaults as $field => $default) {
				self::assertSame($default, $first->$field);
				self::assertSame($default, $first_found->$field);
			}

			/*
			 * Insert Unicode boundary values.
			 *
			 * MEDIUMTEXT and LONGTEXT are tested with values larger
			 * than the native SQL TEXT byte limit, without allocating
			 * strings near their maximum capacities.
			 */
			$second_code = 'Sé雪🚀';

			$values = [
				'fixed_value' => 'é雪🚀Y',
				'varchar_value' => '🚀é雪!',
				'tiny_value' => str_repeat('🚀', 63) . 'abc',
				'medium_value' => str_repeat('é', 32768) . '🚀',
				'long_value' => str_repeat('L', 65536) . "🚀\\'\0\n"
			];

			self::assertSame(4, preg_match_all('/./us', $values['fixed_value']));

			self::assertSame(4, preg_match_all('/./us', $values['varchar_value']));

			self::assertSame(255, strlen($values['tiny_value']));

			self::assertGreaterThan(65535, strlen($values['medium_value']));

			self::assertGreaterThan(65535, strlen($values['long_value']));

			$second = $class_name::create([
				'code' => $second_code,
				...$values
			]);

			self::assertTrue($second->save());
			self::assertSame($second_code, $second->code);

			$second_found = $class_name::findOneFresh([
				'code' => $second_code
			]);

			self::assertInstanceOf(OModel::class, $second_found);

			/*
			 * Verify exact physical values independently of ORM hydration.
			 */
			$statement = $pdo->prepare(
				'SELECT `code`, `fixed_value`, `varchar_value`, ' .
					'`tiny_value`, `medium_value`, `long_value` ' .
					'FROM `orm_contract_text_records` ' .
					'WHERE `code` = :code'
			);

			self::assertTrue(
				$statement->execute([
					'code' => $second_code
				])
			);

			$row = $statement->fetch(PDO::FETCH_ASSOC);

			self::assertSame(
				[
					'code' => $second_code,
					...$values
				],
				$row
			);

			/*
			 * Verify hydration and all read paths.
			 */
			foreach ($values as $field => $value) {
				self::assertSame($value, $second_found->$field);

				$matches = $class_name::where([
					$field => $value
				]);

				self::assertCount(1, $matches);
				self::assertSame($second_code, $matches[0]->code);

				self::assertSame(
					1,
					$class_name::count([
						$field => $value
					])
				);
			}

			self::assertSame(
				$second_code,
				$class_name::findOne([
					'code' => $second_code
				])?->code
			);

			self::assertCount(2, $class_name::all());
			self::assertSame(2, $class_name::count());

			/*
			 * Verify lossless JSON serialization.
			 */
			$json = json_decode($second_found->toJSON(), true, 512, JSON_THROW_ON_ERROR);

			self::assertIsArray($json);

			self::assertSame($second_code, $json['code']);

			foreach ($values as $field => $value) {
				self::assertSame($value, $json[$field]);
			}

			/*
			 * Invalid direct assignments and query conditions
			 * must be rejected before reaching MariaDB.
			 */
			$invalid_values = [
				'fixed_value' => str_repeat('🚀', 5),
				'varchar_value' => str_repeat('é', 5),
				'tiny_value' => str_repeat('🚀', 64),
				'medium_value' => "\xC3\x28",
				'long_value' => "\xF0\x9F"
			];

			foreach ($invalid_values as $field => $invalid_value) {
				$invalid = $class_name::findOneFresh([
					'code' => $second_code
				]);

				self::assertInstanceOf(OModel::class, $invalid);

				$invalid->$field = $invalid_value;

				try {
					$invalid->save();

					self::fail("Invalid assignment to '{$field}' was accepted.");
				} catch (UnexpectedValueException $exception) {
					self::assertStringContainsString($field, $exception->getMessage());
				}

				try {
					$class_name::where([
						$field => $invalid_value
					]);

					self::fail("Invalid query value for '{$field}' was accepted.");
				} catch (UnexpectedValueException $exception) {
					self::assertStringContainsString($field, $exception->getMessage());
				}

				self::assertSame(
					$values[$field],
					$class_name::findOneFresh([
						'code' => $second_code
					])?->$field
				);
			}

			/*
			 * Verify the native TINYTEXT boundary independently
			 * of ORM validation.
			 */
			$statement = $pdo->prepare(
				'UPDATE `orm_contract_text_records` ' .
					'SET `tiny_value` = :value ' .
					'WHERE `code` = :code'
			);

			try {
				$statement->execute([
					'value' => str_repeat('x', 256),
					'code' => $second_code
				]);
				self::fail('MariaDB accepted a TINYTEXT value of 256 bytes.');
			} catch (\PDOException $exception) {
				self::assertContains(
					$exception->errorInfo[1] ?? null,
					[1265, 1406],
					$exception->getMessage()
				);

				self::assertStringContainsString('tiny_value', $exception->getMessage());
			}

			$overflow_check = $pdo->prepare(
				'SELECT tiny_value FROM `orm_contract_text_records` WHERE code = :code'
			);

			self::assertTrue(
				$overflow_check->execute([
					'code' => 'Sé雪🚀'
				])
			);

			self::assertSame(str_repeat('🚀', 63) . 'abc', $overflow_check->fetchColumn());

			self::assertSame(
				$values['tiny_value'],
				$class_name::findOneFresh([
					'code' => $second_code
				])?->tiny_value
			);

			/*
			 * Verify CHAR trailing spaces and empty text values.
			 */
			$updated = $class_name::findOneFresh([
				'code' => $second_code
			]);

			self::assertInstanceOf(OModel::class, $updated);

			$created_at = $updated->created_at;

			$updated->fixed_value = 'A ';
			$updated->varchar_value = 'B ';
			$updated->tiny_value = '';
			$updated->medium_value = '';
			$updated->long_value = '';

			self::assertTrue($updated->save());

			/*
			 * PHP preserves the assigned CHAR value without trimming.
			 */
			self::assertSame('A ', $updated->fixed_value);
			self::assertSame('B ', $updated->varchar_value);

			$stored = $class_name::findOneFresh([
				'code' => $second_code
			]);

			self::assertInstanceOf(OModel::class, $stored);

			$expected_char = in_array('PAD_CHAR_TO_FULL_LENGTH', $mode_flags, true) ? 'A   ' : 'A';

			self::assertSame($expected_char, $stored->fixed_value);
			self::assertSame('B ', $stored->varchar_value);
			self::assertSame('', $stored->tiny_value);
			self::assertSame('', $stored->medium_value);
			self::assertSame('', $stored->long_value);
			self::assertSame($created_at, $stored->created_at);

			/*
			 * SQL NULL and an empty string remain distinct.
			 */
			self::assertSame(
				1,
				$class_name::count([
					'long_value' => null
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'long_value' => ''
				])
			);

			/*
			 * Delete the updated record using its CHAR primary key.
			 */
			self::assertTrue($stored->delete());

			self::assertNull(
				$class_name::findOneFresh([
					'code' => $second_code
				])
			);

			self::assertSame(1, $class_name::count());

			self::assertSame(
				'é雪🚀x',
				$class_name::findOneFresh([
					'code' => $first_code
				])?->fixed_value
			);

			/*
			 * Leave the first record for the integration harness
			 * to roll back and verify the empty dedicated schema.
			 */
		});
	}

	/**
	 * Verify physical JSON defaults and exact UTF-8 byte preservation.
	 *
	 * All inserted records are rolled back by the authorized test harness.
	 */
	public function testNativeJsonFixtureDefaults(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$unicode_default = '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}';

			$escaped_default = '{"line":"\n\t","path":"C:\\\\tmp"}';

			$sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

			self::assertIsString($sql_mode);

			self::assertNotEmpty(
				array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES'], explode(',', $sql_mode))
			);

			$statement = $pdo->prepare(
				'INSERT INTO `orm_contract_json_records` ' .
					'(`created_at`, `updated_at`) ' .
					'VALUES (:created_at, :updated_at)'
			);

			self::assertTrue(
				$statement->execute([
					'created_at' => '2026-01-01 00:00:00.000',
					'updated_at' => '2026-01-01 00:00:00.000'
				])
			);

			$row = $pdo
				->query(
					'SELECT `payload`, `json_null_value`, ' .
						'`unicode_value`, `escaped_value`, ' .
						'`plain_value`, `binary_value`, ' .
						'`column_checked_value`, `table_checked_value`, ' .
						'`compound_value`, `nonbinary_checked_value` ' .
						'FROM `orm_contract_json_records`'
				)
				->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($row);

			self::assertSame(
				[
					'payload' => null,
					'json_null_value' => 'null',
					'unicode_value' => $unicode_default,
					'escaped_value' => $escaped_default,
					'plain_value' => null,
					'binary_value' => null,
					'column_checked_value' => null,
					'table_checked_value' => null,
					'compound_value' => null,
					'nonbinary_checked_value' => null
				],
				$row
			);

			$physical = $pdo
				->query(
					'SELECT ' .
						'HEX(`payload`) AS payload_hex, ' .
						'HEX(`json_null_value`) AS json_null_hex, ' .
						'HEX(`unicode_value`) AS unicode_hex, ' .
						'HEX(`escaped_value`) AS escaped_hex ' .
						'FROM `orm_contract_json_records`'
				)
				->fetch(PDO::FETCH_ASSOC);

			self::assertIsArray($physical);

			self::assertSame(
				[
					'payload_hex' => null,
					'json_null_hex' => '6E756C6C',
					'unicode_hex' => strtoupper(bin2hex($unicode_default)),
					'escaped_hex' => strtoupper(bin2hex($escaped_default))
				],
				$physical
			);

			self::assertSame(
				1,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_json_records`')->fetchColumn()
			);
		});
	}

	/**
	 * Verify native MariaDB JSON introspection on an empty table.
	 *
	 * JSON defaults must be recovered without inserting physical records.
	 * Only the supported physical JSON representation is recognized.
	 */
	public function testNativeJsonIntrospectionOnEmptyTable(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$table_name = 'orm_contract_json_records';

			$unicode_default = '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}';

			$escaped_default = '{"line":"\n\t","path":"C:\\\\tmp"}';

			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_json_records`')->fetchColumn()
			);

			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$columns = $get_columns->invoke($task, $table_name);

			self::assertIsArray($columns);
			self::assertCount(13, $columns);

			$get_pk = new ReflectionMethod($task, 'getPK');

			$definition = $get_pk->invoke($task, [
				'name' => $table_name,
				'fields' => $columns
			]);

			self::assertIsArray($definition);

			$metadata = array_column($definition['fields'], null, 'name');

			self::assertSame('OPK', $metadata['id']['decorator']);

			self::assertSame('OField::INT', $metadata['id']['type']);

			self::assertSame('int', $metadata['id']['attribute_type']);

			self::assertTrue($metadata['id']['incr']);

			$expected_types = [
				'payload' => 'OField::JSON',
				'json_null_value' => 'OField::JSON',
				'unicode_value' => 'OField::JSON',
				'escaped_value' => 'OField::JSON',
				'plain_value' => 'OField::LONGTEXT',
				'binary_value' => 'OField::LONGTEXT',
				'column_checked_value' => 'OField::JSON',
				'table_checked_value' => 'OField::JSON',
				'compound_value' => 'OField::LONGTEXT',
				'nonbinary_checked_value' => 'OField::LONGTEXT'
			];

			foreach ($expected_types as $field => $expected_type) {
				self::assertArrayHasKey($field, $metadata);

				self::assertSame('OField', $metadata[$field]['decorator']);

				self::assertSame(
					$expected_type,
					$metadata[$field]['type'],
					"Unexpected introspected type for '{$field}'."
				);

				self::assertSame('string', $metadata[$field]['attribute_type']);

				self::assertArrayNotHasKey('max', $metadata[$field]);
			}

			$expected_collations = [
				'plain_value' => 'utf8mb4_unicode_ci',
				'binary_value' => 'utf8mb4_bin',
				'compound_value' => 'utf8mb4_bin',
				'nonbinary_checked_value' => 'utf8mb4_unicode_ci'
			];

			foreach ($expected_types as $field => $type) {
				if ($type === 'OField::JSON') {
					self::assertArrayNotHasKey('collation', $metadata[$field]);
				} else {
					self::assertSame($expected_collations[$field], $metadata[$field]['collation']);
				}
			}

			$expected_defaults = [
				'payload' => null,
				'json_null_value' => 'null',
				'unicode_value' => $unicode_default,
				'escaped_value' => $escaped_default,
				'plain_value' => null,
				'binary_value' => null,
				'column_checked_value' => null,
				'table_checked_value' => null,
				'compound_value' => null,
				'nonbinary_checked_value' => null
			];

			foreach ($expected_defaults as $field => $expected_default) {
				if ($expected_default === null) {
					self::assertArrayNotHasKey('default', $metadata[$field]);
				} else {
					self::assertSame(
						$expected_default,
						$metadata[$field]['default'],
						"Unexpected introspected default for '{$field}'."
					);
				}

				self::assertSame(
					!in_array($field, ['json_null_value', 'unicode_value', 'escaped_value'], true),
					$metadata[$field]['nullable']
				);
			}

			self::assertSame('OCreatedAt', $metadata['created_at']['decorator']);

			self::assertSame(3, $metadata['created_at']['timestamp_precision']);

			self::assertSame('OUpdatedAt', $metadata['updated_at']['decorator']);

			self::assertSame(3, $metadata['updated_at']['timestamp_precision']);

			/*
			 * Verify that introspection and default recovery did
			 * not insert any records into the physical table.
			 */
			self::assertSame(
				0,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_json_records`')->fetchColumn()
			);
		});
	}

	private static function loadNativeJsonModel(): string {
		$table_name = 'orm_contract_json_records';

		$task = new GenerateModelFromDBTask();

		$db_name = new ReflectionProperty($task, 'db_name');

		$db_name->setValue($task, self::DATABASE);

		$get_tables = new ReflectionMethod($task, 'getTables');

		$tables = $get_tables->invoke($task);

		self::assertIsArray($tables);

		self::assertCount(self::EXPECTED_TABLE_COUNT, $tables);

		$tables_by_name = array_column($tables, null, 'table_name');

		self::assertArrayHasKey($table_name, $tables_by_name);

		$table = $tables_by_name[$table_name];

		$get_columns = new ReflectionMethod($task, 'getColumns');

		$columns = $get_columns->invoke($task, $table_name);

		self::assertIsArray($columns);
		self::assertCount(13, $columns);

		$get_pk = new ReflectionMethod($task, 'getPK');

		$definition = $get_pk->invoke($task, [
			'name' => $table['table_name'],
			'comment' => $table['table_comment'],
			'collation' => $table['table_collation'],
			'fields' => $columns
		]);

		self::assertIsArray($definition);

		$config = $GLOBALS['core']->config;

		self::assertInstanceOf(OConfig::class, $config);

		$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

		$short_class_name = 'OrmContractJsonRecords';

		$path = $config->getDir('base') . $short_class_name . '.php';

		self::assertSame(
			'ok',
			OBuild::addModelClass([
				'table_name' => $short_class_name,
				'table' => [
					'name' => $definition['name'],
					'comment' => $definition['comment'],
					'collation' => $definition['collation']
				],
				'class_file' => $path,
				'fields' => $definition['fields'],
				'refs' => []
			])
		);

		self::assertFileExists($path);

		$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

		if (!class_exists($class_name, false)) {
			require_once $path;
		}

		self::assertTrue(is_subclass_of($class_name, OModel::class));

		return $class_name;
	}

	/**
	 * Verify the native JSON model round-trip.
	 *
	 * Covers generated metadata, exact document storage,
	 * hydration, binary equality, serialization, updates,
	 * validation and deletion.
	 *
	 * All writes are rolled back by the authorized test harness.
	 */
	public function testNativeJsonModelRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			$class_name = self::loadNativeJsonModel();

			$prototype = new $class_name();

			self::assertInstanceOf(OModel::class, $prototype);

			$schema = $prototype->getModel();

			self::assertSame('orm_contract_json_records', $schema['table_name']);

			$physical_table_collation = $pdo
				->query(
					'SELECT TABLE_COLLATION ' .
						'FROM information_schema.TABLES ' .
						'WHERE BINARY TABLE_SCHEMA = DATABASE() ' .
						"AND BINARY TABLE_NAME = 'orm_contract_json_records'"
				)
				->fetchColumn();

			self::assertIsString($physical_table_collation);

			self::assertSame($physical_table_collation, $schema['table_collation']);

			self::assertSame(['id'], $schema['primary_key']);

			self::assertTrue($schema['fields']['id']['auto_increment']);

			$unicode_default = '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}';

			$escaped_default = '{"line":"\n\t","path":"C:\\\\tmp"}';

			$expected_types = [
				'payload' => OField::JSON,
				'json_null_value' => OField::JSON,
				'unicode_value' => OField::JSON,
				'escaped_value' => OField::JSON,
				'plain_value' => OField::LONGTEXT,
				'binary_value' => OField::LONGTEXT,
				'column_checked_value' => OField::JSON,
				'table_checked_value' => OField::JSON,
				'compound_value' => OField::LONGTEXT,
				'nonbinary_checked_value' => OField::LONGTEXT
			];

			$expected_collations = [
				'plain_value' => 'utf8mb4_unicode_ci',
				'binary_value' => 'utf8mb4_bin',
				'compound_value' => 'utf8mb4_bin',
				'nonbinary_checked_value' => 'utf8mb4_unicode_ci'
			];

			foreach ($expected_types as $field => $type) {
				self::assertSame($type, $schema['fields'][$field]['type']);

				self::assertSame(
					OTextType::getMaximumByteLength(OField::LONGTEXT),
					$schema['fields'][$field]['max']
				);

				self::assertSame(
					$expected_collations[$field] ?? null,
					$schema['fields'][$field]['collation'],
					"Unexpected generated collation for '{$field}'."
				);
			}

			$expected_defaults = [
				'payload' => null,
				'json_null_value' => 'null',
				'unicode_value' => $unicode_default,
				'escaped_value' => $escaped_default
			];

			foreach ($expected_defaults as $field => $default) {
				self::assertSame($default, $schema['fields'][$field]['default']);
			}

			self::assertTrue($schema['fields']['payload']['nullable']);

			self::assertFalse($schema['fields']['json_null_value']['nullable']);

			self::assertSame(3, $schema['fields']['created_at']['timestamp_precision']);

			self::assertSame(3, $schema['fields']['updated_at']['timestamp_precision']);

			/*
			 * Verify regenerated canonical JSON DDL without
			 * executing schema modifications.
			 */
			$sql = $prototype->toSQL();

			$escaped_hex = strtoupper(bin2hex($escaped_default));

			$expected_sql = [
				'`payload` JSON',
				"`json_null_value` JSON NOT NULL DEFAULT 'null'",
				"`unicode_value` JSON NOT NULL DEFAULT '{$unicode_default}'",
				'`escaped_value` JSON NOT NULL DEFAULT ' .
				"(CONVERT(UNHEX('{$escaped_hex}') USING utf8mb4))",
				'`column_checked_value` JSON',
				'`table_checked_value` JSON',
				'`plain_value` LONGTEXT COLLATE utf8mb4_unicode_ci',
				'`binary_value` LONGTEXT COLLATE utf8mb4_bin',
				'`compound_value` LONGTEXT COLLATE utf8mb4_bin',
				'`nonbinary_checked_value` LONGTEXT COLLATE utf8mb4_unicode_ci',
				'PRIMARY KEY (`id`)'
			];

			foreach ($expected_types as $field => $type) {
				if ($type === OField::JSON) {
					self::assertStringNotContainsString("`{$field}` JSON COLLATE", $sql);
				}
			}

			self::assertStringContainsString(
				'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ' . "COLLATE={$physical_table_collation}",
				$sql
			);

			/*
			 * Documents must retain their exact encoded representation.
			 * Semantically equivalent documents remain distinct.
			 */
			$complex_document =
				" \r\n\t" .
				'{"name":"O\'Brien 🚀",' .
				'"id":18446744073709551615,' .
				'"amount":12.3400,' .
				'"path":"C:\\\\tmp",' .
				'"line":"\n\t",' .
				'"token":"$payload"}' .
				"\r\n";

			$large_document = '"' . str_repeat('é', 33000) . '"';

			self::assertGreaterThan(65535, strlen($large_document));

			$documents = [
				'sql_null' => null,
				'json_null' => 'null',
				'literal_null' => '"null"',
				'compact_object' => '{"a":1}',
				'trailing_space' => '{"a":1} ',
				'different_case' => '{"A":1}',
				'internal_space' => '{"a": 1}',
				'ordered_keys' => '{"a":1,"b":2}',
				'reversed_keys' => '{"b":2,"a":1}',
				'duplicate_keys' => '{"a":1,"a":2}',
				'large_integer' => '18446744073709551615',
				'decimal' => '12.3400',
				'boolean' => 'true',
				'empty_object' => '{}',
				'empty_array' => '[]',
				'complex_document' => $complex_document,
				'large_document' => $large_document
			];

			$ids = [];

			$physical_statement = $pdo->prepare(
				'SELECT `payload`, ' .
					'HEX(`payload`) AS payload_hex ' .
					'FROM `orm_contract_json_records` ' .
					'WHERE `id` = :id'
			);

			foreach ($documents as $name => $document) {
				$record = $class_name::create([
					'payload' => $document
				]);

				self::assertTrue($record->save(), "Could not save JSON document '{$name}'.");

				self::assertIsInt($record->id);
				self::assertGreaterThan(0, $record->id);

				$ids[$name] = $record->id;

				self::assertSame($document, $record->payload);

				self::assertSame($document, $record->get('payload'));

				self::assertTrue(
					$physical_statement->execute([
						'id' => $record->id
					])
				);

				$physical = $physical_statement->fetch(PDO::FETCH_ASSOC);

				$physical_statement->closeCursor();

				self::assertIsArray($physical);

				self::assertSame($document, $physical['payload']);

				self::assertSame(
					$document === null ? null : strtoupper(bin2hex($document)),
					$physical['payload_hex']
				);

				$found = $class_name::findOneFresh([
					'id' => $record->id
				]);

				self::assertInstanceOf(OModel::class, $found);

				self::assertSame($document, $found->payload);

				self::assertSame($document, $found->toArray()['payload']);

				$serialized = json_decode($found->toJSON(), true, 512, JSON_THROW_ON_ERROR);

				self::assertSame($document, $serialized['payload']);

				self::assertSame('null', $found->json_null_value);

				self::assertSame($unicode_default, $found->unicode_value);

				self::assertSame($escaped_default, $found->escaped_value);
			}

			/*
			 * Verify exact binary equality through all condition-based
			 * read paths, including SQL NULL.
			 */
			foreach ($documents as $name => $document) {
				$conditions = [
					'payload' => $document
				];

				$matches = $class_name::where($conditions);

				self::assertCount(1, $matches, "Unexpected matches for document '{$name}'.");

				self::assertSame($ids[$name], $matches[0]->id);

				self::assertSame($document, $matches[0]->payload);

				self::assertSame($ids[$name], $class_name::findOne($conditions)?->id);

				self::assertSame($ids[$name], $class_name::findOneFresh($conditions)?->id);

				self::assertSame(1, $class_name::count($conditions));
			}

			self::assertCount(count($documents), $class_name::all());

			self::assertSame(count($documents), $class_name::count());

			/*
			 * Verify the equivalent physical JSON representations
			 * and the remaining ordinary LONGTEXT fields.
			 */
			$record = $class_name::findOneFresh([
				'id' => $ids['complex_document']
			]);

			self::assertInstanceOf(OModel::class, $record);

			$record->column_checked_value = '{"value":1}';
			$record->table_checked_value = '{"value":1} ';
			$record->plain_value = 'Not a JSON document';
			$record->binary_value = 'Not a JSON document';
			$record->compound_value = '{"valid":true}';
			$record->nonbinary_checked_value = 'true';

			self::assertTrue($record->save());

			$found = $class_name::findOneFresh([
				'id' => $record->id
			]);

			self::assertInstanceOf(OModel::class, $found);

			self::assertSame('{"value":1}', $found->column_checked_value);

			self::assertSame('{"value":1} ', $found->table_checked_value);

			self::assertSame('Not a JSON document', $found->plain_value);

			self::assertSame('Not a JSON document', $found->binary_value);

			self::assertSame('{"valid":true}', $found->compound_value);

			self::assertSame('true', $found->nonbinary_checked_value);

			/*
			 * Ordinary textual comparisons must follow their physical MariaDB
			 * column collations without applying JSON binary equality.
			 */
			self::assertSame(
				1,
				$class_name::count([
					'plain_value' => 'Not a JSON document'
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'plain_value' => 'not a json document'
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'binary_value' => 'Not a JSON document'
				])
			);

			self::assertSame(
				0,
				$class_name::count([
					'binary_value' => 'not a json document'
				])
			);

			$plain_matches = $class_name::where([
				'plain_value' => 'not a json document'
			]);

			self::assertCount(1, $plain_matches);

			self::assertSame($record->id, $plain_matches[0]->id);

			self::assertSame('Not a JSON document', $plain_matches[0]->plain_value);

			self::assertCount(
				0,
				$class_name::where([
					'binary_value' => 'not a json document'
				])
			);

			$plain_match = $class_name::findOneFresh([
				'plain_value' => 'not a json document'
			]);

			self::assertInstanceOf(OModel::class, $plain_match);

			self::assertSame($record->id, $plain_match->id);

			self::assertSame('Not a JSON document', $plain_match->plain_value);

			self::assertNull(
				$class_name::findOneFresh([
					'binary_value' => 'not a json document'
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'column_checked_value' => '{"value":1}'
				])
			);

			self::assertSame(
				0,
				$class_name::count([
					'column_checked_value' => '{"value":1} '
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'table_checked_value' => '{"value":1} '
				])
			);

			self::assertSame(
				0,
				$class_name::count([
					'table_checked_value' => '{"value":1}'
				])
			);

			/*
			 * Invalid documents must be rejected during construction,
			 * hydration, query normalization and persistence.
			 */
			$invalid_id = $ids['compact_object'];

			$invalid_values = ['', '{invalid}', '" ' . "\xC3\x28" . '"'];

			foreach ($invalid_values as $invalid_value) {
				$invalid_record = $class_name::findOneFresh([
					'id' => $invalid_id
				]);

				self::assertInstanceOf(OModel::class, $invalid_record);

				$invalid_record->payload = $invalid_value;

				$operations = [
					static fn(): OModel => $class_name::create([
						'payload' => $invalid_value
					]),

					static fn(): OModel => $class_name::from([
						'id' => $invalid_id,
						'payload' => $invalid_value
					]),

					static fn(): array => $class_name::where([
						'payload' => $invalid_value
					]),

					static fn(): int => $class_name::count([
						'payload' => $invalid_value
					]),

					static fn(): bool => $invalid_record->save()
				];

				foreach ($operations as $operation) {
					try {
						$operation();

						self::fail('An invalid JSON document was accepted.');
					} catch (UnexpectedValueException $exception) {
						self::assertStringContainsString('payload', $exception->getMessage());
					}
				}

				self::assertSame(
					'{"a":1}',
					$class_name::findOneFresh([
						'id' => $invalid_id
					])?->payload
				);
			}

			/*
			 * Verify MariaDB's JSON_VALID constraint independently
			 * of ORM-side validation.
			 */
			$invalid_statement = $pdo->prepare(
				'UPDATE `orm_contract_json_records` ' . 'SET `payload` = :payload ' . 'WHERE `id` = :id'
			);

			try {
				$invalid_statement->execute([
					'payload' => '{invalid}',
					'id' => $invalid_id
				]);

				self::fail('MariaDB accepted an invalid JSON document.');
			} catch (\PDOException $exception) {
				self::assertSame(4025, (int) ($exception->errorInfo[1] ?? 0), $exception->getMessage());
			}

			self::assertSame(
				'{"a":1}',
				$class_name::findOneFresh([
					'id' => $invalid_id
				])?->payload
			);

			/*
			 * A change affecting only trailing whitespace must
			 * be persisted as a real document change.
			 */
			$updated = $class_name::findOneFresh([
				'id' => $invalid_id
			]);

			self::assertInstanceOf(OModel::class, $updated);

			$created_at = $updated->created_at;

			$updated->payload = '{"a":1}  ';

			self::assertTrue($updated->save());

			self::assertSame(
				0,
				$class_name::count([
					'payload' => '{"a":1}'
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'payload' => '{"a":1} '
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'payload' => '{"a":1}  '
				])
			);

			$stored = $class_name::findOneFresh([
				'id' => $invalid_id
			]);

			self::assertInstanceOf(OModel::class, $stored);

			self::assertSame('{"a":1}  ', $stored->payload);

			self::assertSame($created_at, $stored->created_at);

			/*
			 * Transactional reads must observe direct PDO updates
			 * even when result caching is requested.
			 */
			self::assertTrue($pdo->inTransaction());

			self::assertSame(
				'{"a":1}  ',
				$class_name::findOne([
					'id' => $invalid_id
				])?->payload
			);

			$native_statement = $pdo->prepare(
				'UPDATE `orm_contract_json_records` ' . 'SET `payload` = :payload ' . 'WHERE `id` = :id'
			);

			self::assertTrue(
				$native_statement->execute([
					'payload' => '{"native":true}',
					'id' => $invalid_id
				])
			);

			$matches = $class_name::where(['id' => $invalid_id], ['cache' => true]);

			self::assertCount(1, $matches);

			self::assertSame('{"native":true}', $matches[0]->payload);

			/*
			 * SQL NULL must remain distinct from JSON null
			 * after an update.
			 */
			$updated = $matches[0];

			$updated->payload = null;

			self::assertTrue($updated->save());

			self::assertSame(
				2,
				$class_name::count([
					'payload' => null
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'payload' => 'null'
				])
			);

			self::assertTrue($updated->delete());

			self::assertNull(
				$class_name::findOneFresh([
					'id' => $invalid_id
				])
			);

			self::assertSame(
				1,
				$class_name::count([
					'payload' => null
				])
			);

			self::assertSame(count($documents) - 1, $class_name::count());

			/*
			 * The remaining records are rolled back and the
			 * dedicated schema is verified by the test harness.
			 */
		});
	}

	/**
	 * Verify native result cache separation for exact JSON documents.
	 *
	 * This test requires explicit authorization for committed fixtures.
	 * All fixture records are removed by their known primary keys.
	 */
	public function testNativeJsonResultCacheSeparation(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertFalse($pdo->inTransaction());

			self::assertSame(1, (int) $pdo->query('SELECT @@autocommit')->fetchColumn());

			$class_name = self::loadNativeJsonModel();

			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			self::assertTrue($config->getOrmResultsCacheEnabled());

			/*
			 * Use explicit primary keys so fixture cleanup never
			 * depends on recovering generated identities.
			 *
			 * The authorized harness has already verified that
			 * the dedicated table is empty.
			 */
			$documents = [
				1 => '{"a":1}',
				2 => '{"a":1} ',
				3 => '{"A":1}',
				4 => 'null',
				5 => null
			];

			try {
				$insert = $pdo->prepare(
					'INSERT INTO `orm_contract_json_records` ' .
						'(`id`, `payload`, `plain_value`, ' .
						'`created_at`, `updated_at`) ' .
						'VALUES (:id, :payload, :plain_value, ' .
						':created_at, :updated_at)'
				);

				foreach ($documents as $id => $document) {
					self::assertTrue(
						$insert->execute([
							'id' => $id,
							'payload' => $document,
							'plain_value' => 'Before native update',
							'created_at' => '2026-01-01 00:00:00.000',
							'updated_at' => '2026-01-01 00:00:00.000'
						])
					);

					self::assertSame(1, $insert->rowCount());
				}

				OModel::invalidateResultsCache();

				/*
				 * Populate independent cache entries for
				 * each exact JSON representation.
				 */
				foreach ($documents as $id => $document) {
					$record = $class_name::findOne([
						'payload' => $document
					]);

					self::assertInstanceOf(OModel::class, $record);

					self::assertSame($id, $record->id);

					self::assertSame($document, $record->payload);

					self::assertSame('Before native update', $record->plain_value);

					/*
					 * Mutating a hydrated model must not
					 * modify the cached raw database row.
					 */
					$record->plain_value = 'In-memory mutation';
				}

				/*
				 * Change the physical rows without notifying
				 * the ORM result cache.
				 */
				$update = $pdo->prepare(
					'UPDATE `orm_contract_json_records` ' .
						'SET `plain_value` = :plain_value ' .
						'WHERE `id` = :id'
				);

				foreach ($documents as $id => $document) {
					self::assertTrue(
						$update->execute([
							'id' => $id,
							'plain_value' => 'After native update'
						])
					);

					self::assertSame(1, $update->rowCount());
				}

				/*
				 * Every document must retain its independent
				 * cached result, including SQL NULL.
				 */
				foreach ($documents as $id => $document) {
					$cached = $class_name::findOne([
						'payload' => $document
					]);

					self::assertInstanceOf(OModel::class, $cached);

					self::assertSame($id, $cached->id);

					self::assertSame($document, $cached->payload);

					self::assertSame('Before native update', $cached->plain_value);
				}

				/*
				 * Fresh reads must observe physical changes.
				 */
				foreach ($documents as $id => $document) {
					$fresh = $class_name::findOneFresh([
						'payload' => $document
					]);

					self::assertInstanceOf(OModel::class, $fresh);

					self::assertSame($id, $fresh->id);

					self::assertSame($document, $fresh->payload);

					self::assertSame('After native update', $fresh->plain_value);
				}

				/*
				 * Warm the cache again and verify normal
				 * ORM write invalidation.
				 */
				$record = $class_name::findOne([
					'payload' => '{"a":1}'
				]);

				self::assertInstanceOf(OModel::class, $record);

				self::assertSame(1, $record->id);

				$record->payload = '{"a":2}';

				self::assertTrue($record->save());

				self::assertNull(
					$class_name::findOne([
						'payload' => '{"a":1}'
					])
				);

				$updated = $class_name::findOne([
					'payload' => '{"a":2}'
				]);

				self::assertInstanceOf(OModel::class, $updated);

				self::assertSame(1, $updated->id);

				self::assertSame('{"a":2}', $updated->payload);

				self::assertSame(
					2,
					$class_name::findOne([
						'payload' => '{"a":1} '
					])?->id
				);

				self::assertTrue($updated->delete());

				self::assertNull(
					$class_name::findOne([
						'payload' => '{"a":2}'
					])
				);
			} finally {
				try {
					if ($pdo->inTransaction()) {
						self::assertTrue($pdo->rollBack());
					}

					$delete = $pdo->prepare('DELETE FROM `orm_contract_json_records` ' . 'WHERE `id` = :id');

					$verification = $pdo->prepare(
						'SELECT COUNT(*) ' . 'FROM `orm_contract_json_records` ' . 'WHERE `id` = :id'
					);

					foreach (array_keys($documents) as $id) {
						self::assertTrue(
							$delete->execute([
								'id' => $id
							])
						);

						self::assertTrue(
							$verification->execute([
								'id' => $id
							])
						);

						self::assertSame(0, (int) $verification->fetchColumn());

						$verification->closeCursor();
					}
				} finally {
					OModel::invalidateResultsCache();
				}
			}
		}, rollback_only: false);
	}

	public function testNativePrimaryIndexIntrospection(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_columns = new ReflectionMethod($task, 'getColumns');
			$get_pk = new ReflectionMethod($task, 'getPK');
			$get_indexes = new ReflectionMethod($task, 'getIndexes');

			$tables = [
				'orm_contract_records' => ['id'],
				'orm_contract_memberships' => ['tenant_id', 'code']
			];

			foreach ($tables as $table_name => $expected_primary) {
				$fields = $get_columns->invoke($task, $table_name);

				self::assertIsArray($fields);

				$definition = $get_pk->invoke($task, [
					'name' => $table_name,
					'fields' => $fields
				]);

				self::assertIsArray($definition);

				$primary = [];

				foreach ($definition['fields'] as $field) {
					if ($field['decorator'] === 'OPK') {
						$primary[] = $field['name'];
					}
				}

				self::assertSame($expected_primary, $primary);

				$with_indexes = $get_indexes->invoke($task, $definition);

				self::assertIsArray($with_indexes);
				self::assertSame([], $with_indexes['indexes']);

				self::assertSame($definition['fields'], $with_indexes['fields']);
			}

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Generate the native contract models and load the constraint fixtures.
	 *
	 * The task writes PHP files only inside the temporary test project.
	 *
	 * @param PDO $pdo Active authorized rollback-only connection.
	 *
	 * @return array{
	 *     customers: OModel,
	 *     orders: OModel,
	 *     regions: OModel
	 * }
	 */
	private static function loadNativeConstraintModels(PDO $pdo): array {
		self::assertTrue($pdo->inTransaction());

		/*
		 * Provide a physical row for supplementary Unicode
		 * default recovery during full database introspection.
		 *
		 * The stored values intentionally differ from the
		 * actual column defaults.
		 */
		$statement = $pdo->prepare(
			'INSERT INTO `orm_contract_text_records` ' .
				'(`code`, `fixed_value`, `varchar_value`, ' .
				'`created_at`, `updated_at`) ' .
				'VALUES (:code, :fixed_value, :varchar_value, ' .
				':created_at, :updated_at)'
		);

		self::assertTrue(
			$statement->execute([
				'code' => 'C17S',
				'fixed_value' => 'data',
				'varchar_value' => 'diff',
				'created_at' => '2026-01-01 00:00:00.000',
				'updated_at' => '2026-01-01 00:00:00.000'
			])
		);
		$config = $GLOBALS['core']->config;

		self::assertInstanceOf(OConfig::class, $config);

		$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

		$translate = new OTranslate();

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

		$GLOBALS['core']->translate = $translate;

		$task = new GenerateModelFromDBTask();

		$buffer_level = ob_get_level();

		self::assertTrue(ob_start());

		try {
			$task->run();

			$output = ob_get_contents();

			self::assertIsString($output);
		} finally {
			while (ob_get_level() > $buffer_level) {
				ob_end_clean();
			}
		}

		$model_path = $config->getDir('app_model');

		$files = glob($model_path . '*.php');

		self::assertIsArray($files);

		self::assertCount(self::EXPECTED_TABLE_COUNT, $files, $output);

		$class_names = [
			'customers' => 'OrmContractConstraintCustomers',
			'orders' => 'OrmContractConstraintOrders',
			'regions' => 'OrmContractConstraintRegions'
		];

		$models = [];

		foreach ($class_names as $key => $short_class_name) {
			$path = $model_path . $short_class_name . '.php';

			self::assertFileExists($path);

			self::assertStringContainsString("Generated {$short_class_name}", $output);

			$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

			if (!class_exists($class_name, false)) {
				require_once $path;
			}

			$model = new $class_name();

			self::assertInstanceOf(OModel::class, $model);

			$models[$key] = $model;
		}

		return $models;
	}

	/**
	 * Verify native constraint introspection and generated model metadata.
	 *
	 * No schema DDL is executed by this test.
	 *
	 * @return void
	 */
	public function testNativeConstraintMetadataRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$models = self::loadNativeConstraintModels($pdo);

			$customers = $models['customers'];
			$orders = $models['orders'];
			$regions = $models['regions'];

			$customers_schema = $customers->getModel();
			$orders_schema = $orders->getModel();
			$regions_schema = $regions->getModel();

			// Physical table identity.

			self::assertSame('orm_contract_constraint_customers', $customers_schema['table_name']);

			self::assertSame('orm_contract_constraint_orders', $orders_schema['table_name']);

			self::assertSame('orm_contract_constraint_regions', $regions_schema['table_name']);

			// Primary key metadata.

			self::assertSame(['tenant_id', 'code'], $customers_schema['primary_key']);

			self::assertSame(['id'], $orders_schema['primary_key']);

			self::assertSame(['id'], $regions_schema['primary_key']);

			self::assertFalse($customers_schema['fields']['tenant_id']['auto_increment']);

			self::assertFalse($customers_schema['fields']['code']['auto_increment']);

			self::assertTrue($orders_schema['fields']['id']['auto_increment']);

			self::assertTrue($regions_schema['fields']['id']['auto_increment']);

			// Explicit index metadata.

			self::assertSame([], $customers_schema['table_indexes']);

			self::assertSame([], $regions_schema['table_indexes']);

			self::assertSame(
				[
					[
						'name' => 'idx_c17_customer',
						'columns' => ['tenant_id', 'customer_code', 'created_at'],
						'unique' => false
					],
					[
						'name' => 'idx_c17_region',
						'columns' => ['region_id'],
						'unique' => false
					],
					[
						'name' => 'uq_c17_order_code',
						'columns' => ['tenant_id', 'order_code'],
						'unique' => true
					]
				],
				$orders_schema['table_indexes']
			);

			// Explicit foreign key metadata.

			self::assertSame([], $customers_schema['table_foreign_keys']);

			self::assertSame([], $regions_schema['table_foreign_keys']);

			self::assertSame(
				[
					[
						'name' => 'fk_c17_customer',
						'columns' => ['tenant_id', 'customer_code'],
						'referenced_table' => 'orm_contract_constraint_customers',
						'referenced_columns' => ['tenant_id', 'code'],
						'on_delete' => 'RESTRICT',
						'on_update' => 'CASCADE'
					],
					[
						'name' => 'fk_c17_region',
						'columns' => ['region_id'],
						'referenced_table' => 'orm_contract_constraint_regions',
						'referenced_columns' => ['id'],
						'on_delete' => 'SET NULL',
						'on_update' => 'RESTRICT'
					]
				],
				$orders_schema['table_foreign_keys']
			);

			// Verify that explicit foreign keys do not become legacy refs.

			foreach ($models as $model) {
				$schema = $model->getModel();

				foreach ($schema['fields'] as $field) {
					self::assertEmpty($field['ref']);
				}

				self::assertSame('utf8mb4_unicode_ci', $schema['table_collation']);

				self::assertSame(3, $schema['fields']['created_at']['timestamp_precision']);

				self::assertSame(3, $schema['fields']['updated_at']['timestamp_precision']);
			}

			// Verify local foreign key column metadata.

			self::assertSame(OField::VARCHAR, $orders_schema['fields']['customer_code']['type']);

			self::assertSame(30, $orders_schema['fields']['customer_code']['max']);

			self::assertFalse($orders_schema['fields']['tenant_id']['nullable']);

			self::assertTrue($orders_schema['fields']['customer_code']['nullable']);

			self::assertTrue($orders_schema['fields']['region_id']['nullable']);

			self::assertSame(
				$customers_schema['fields']['code']['collation'],
				$orders_schema['fields']['customer_code']['collation']
			);

			// Verify generated inverse relationship helpers.

			self::assertFalse(method_exists($customers, 'getOrmContractConstraintOrderss'));

			self::assertTrue(method_exists($regions, 'getOrmContractConstraintOrderss'));

			self::assertTrue(method_exists($regions, 'setOrmContractConstraintOrderss'));

			// Verify the generated SQL for all three models.

			$expected_customers_sql =
				"CREATE TABLE `orm_contract_constraint_customers` (\n" .
				"  `tenant_id` INT NOT NULL,\n" .
				"  `code` VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
				"  `created_at` DATETIME(3),\n" .
				"  `updated_at` DATETIME(3),\n" .
				"  PRIMARY KEY (`tenant_id`, `code`)\n" .
				') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ' .
				'COLLATE=utf8mb4_unicode_ci;';

			$expected_regions_sql =
				"CREATE TABLE `orm_contract_constraint_regions` (\n" .
				"  `id` INT NOT NULL AUTO_INCREMENT,\n" .
				"  `created_at` DATETIME(3),\n" .
				"  `updated_at` DATETIME(3),\n" .
				"  PRIMARY KEY (`id`)\n" .
				') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ' .
				'COLLATE=utf8mb4_unicode_ci;';

			$expected_orders_sql =
				"CREATE TABLE `orm_contract_constraint_orders` (\n" .
				"  `id` INT NOT NULL AUTO_INCREMENT,\n" .
				"  `tenant_id` INT NOT NULL,\n" .
				"  `customer_code` VARCHAR(30) COLLATE utf8mb4_unicode_ci,\n" .
				"  `region_id` INT,\n" .
				"  `order_code` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL,\n" .
				"  `created_at` DATETIME(3),\n" .
				"  `updated_at` DATETIME(3),\n" .
				"  PRIMARY KEY (`id`),\n" .
				'  KEY `idx_c17_customer` USING BTREE ' .
				"(`tenant_id`, `customer_code`, `created_at`),\n" .
				"  KEY `idx_c17_region` USING BTREE (`region_id`),\n" .
				'  UNIQUE KEY `uq_c17_order_code` USING BTREE ' .
				"(`tenant_id`, `order_code`)\n" .
				') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ' .
				"COLLATE=utf8mb4_unicode_ci;\n\n" .
				"ALTER TABLE `orm_contract_constraint_orders`\n" .
				'  ADD CONSTRAINT `fk_c17_customer` ' .
				'FOREIGN KEY (`tenant_id`, `customer_code`) ' .
				'REFERENCES `orm_contract_constraint_customers` ' .
				'(`tenant_id`, `code`) ' .
				"ON DELETE RESTRICT ON UPDATE CASCADE,\n" .
				'  ADD CONSTRAINT `fk_c17_region` ' .
				'FOREIGN KEY (`region_id`) ' .
				'REFERENCES `orm_contract_constraint_regions` (`id`) ' .
				'ON DELETE SET NULL ON UPDATE RESTRICT;';

			self::assertSame($expected_customers_sql, $customers->toSQL());

			self::assertSame($expected_regions_sql, $regions->toSQL());

			self::assertSame($expected_orders_sql, $orders->toSQL());

			/*
			 * Ensure that the administrative replay script contains
			 * the exact DDL generated by the ORM.
			 */
			$replay_script = file_get_contents(
				dirname(__DIR__, 2) .
					'/Fixtures/ORM/sql/' .
					'c17c6c_mariadb_contract_constraints_replay.sql'
			);

			self::assertIsString($replay_script);

			// Normalize repository line endings between Windows and Debian.
			$replay_script = str_replace("\r\n", "\n", $replay_script);

			self::assertSame(
				1,
				preg_match_all(
					'/^-- BEGIN GENERATED DDL\n(.*?)\n-- END GENERATED DDL$/ms',
					$replay_script,
					$matches
				)
			);

			$generated_sql = implode("\n\n", [$customers->toSQL(), $regions->toSQL(), $orders->toSQL()]);

			self::assertSame($generated_sql, $matches[1][0]);

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify persistence and inverse relationships using models
	 * generated from the native MariaDB schema.
	 *
	 * All writes are rolled back by the authorized database wrapper.
	 *
	 * @return void
	 */
	public function testNativeGeneratedConstraintRelationships(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$models = self::loadNativeConstraintModels($pdo);

			$customers_class = $models['customers']::class;
			$orders_class = $models['orders']::class;
			$regions_class = $models['regions']::class;

			// Create both referenced records.

			$customer = $customers_class::create([
				'tenant_id' => 17,
				'code' => 'C17'
			]);

			self::assertTrue($customer->save());

			$region = $regions_class::create();

			self::assertTrue($region->save());

			self::assertIsInt($region->id);

			self::assertGreaterThan(0, $region->id);

			// Create an order referencing both records.

			$order = $orders_class::create([
				'tenant_id' => 17,
				'customer_code' => 'C17',
				'region_id' => $region->id,
				'order_code' => 'ORDER-001'
			]);

			self::assertTrue($order->save());

			self::assertIsInt($order->id);

			// Create another order without a region.

			$unassigned_order = $orders_class::create([
				'tenant_id' => 17,
				'customer_code' => 'C17',
				'region_id' => null,
				'order_code' => 'ORDER-002'
			]);

			self::assertTrue($unassigned_order->save());

			self::assertIsInt($unassigned_order->id);

			// Verify that the generated composite primary key is usable.

			$fresh_customer = $customers_class::findOneFresh([
				'tenant_id' => 17,
				'code' => 'C17'
			]);

			self::assertInstanceOf($customers_class, $fresh_customer);

			self::assertSame(17, $fresh_customer->tenant_id);

			self::assertSame('C17', $fresh_customer->code);

			// Verify the generated inverse relationship.

			$related_orders = $region->getOrmContractConstraintOrderss();

			self::assertCount(1, $related_orders);

			self::assertInstanceOf($orders_class, $related_orders[0]);

			self::assertSame($order->id, $related_orders[0]->id);

			self::assertSame($region->id, $related_orders[0]->region_id);

			self::assertSame('ORDER-001', $related_orders[0]->order_code);

			// An unsaved region must not load orders with NULL region_id.

			$unsaved_region = $regions_class::create();

			self::assertNull($unsaved_region->id);

			self::assertSame([], $unsaved_region->getOrmContractConstraintOrderss());

			// Verify the original physical database contents.

			self::assertSame(
				1,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_constraint_customers`')->fetchColumn()
			);

			self::assertSame(
				1,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_constraint_regions`')->fetchColumn()
			);

			self::assertSame(
				2,
				(int) $pdo->query('SELECT COUNT(*) FROM `orm_contract_constraint_orders`')->fetchColumn()
			);

			self::assertTrue($pdo->inTransaction());
		});
	}

	/**
	 * Verify native schema comment introspection, model generation,
	 * physical table identity, generated DDL and ORM persistence.
	 *
	 * No DDL is executed by this test.
	 * All fixture writes remain inside the authorized transaction.
	 *
	 * @return void
	 */
	public function testNativeSchemaMetadataRoundTrip(): void {
		$this->withAuthorizedDatabase(static function (PDO $pdo): void {
			self::assertTrue($pdo->inTransaction());

			$table_name = self::SCHEMA_METADATA_TABLE;

			self::assertSame(
				'utf8mb4',
				$pdo->query('SELECT @@SESSION.character_set_results')->fetchColumn()
			);

			$original_sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();

			self::assertIsString($original_sql_mode);

			$mode_flags = array_values(
				array_diff(explode(',', $original_sql_mode), ['', 'NO_BACKSLASH_ESCAPES'])
			);

			$sql_modes = [
				implode(',', $mode_flags),
				implode(',', [...$mode_flags, 'NO_BACKSLASH_ESCAPES'])
			];

			$task = new GenerateModelFromDBTask();

			$db_name = new ReflectionProperty($task, 'db_name');

			$db_name->setValue($task, self::DATABASE);

			$get_tables = new ReflectionMethod($task, 'getTables');

			$get_columns = new ReflectionMethod($task, 'getColumns');

			$get_pk = new ReflectionMethod($task, 'getPK');

			$get_indexes = new ReflectionMethod($task, 'getIndexes');

			$set_mode = $pdo->prepare('SET SESSION sql_mode = :sql_mode');

			$definition = null;

			/*
			 * Verify metadata recovery under both SQL modes and
			 * independently of the connection result character set.
			 */
			try {
				foreach ($sql_modes as $sql_mode) {
					self::assertTrue(
						$set_mode->execute([
							'sql_mode' => $sql_mode
						])
					);

					foreach (['utf8mb4', 'latin1'] as $results_charset) {
						self::assertNotFalse(
							$pdo->exec('SET SESSION character_set_results = ' . $results_charset)
						);

						self::assertSame(
							$results_charset,
							$pdo->query('SELECT @@SESSION.character_set_results')->fetchColumn()
						);

						$tables = $get_tables->invoke($task);

						self::assertIsArray($tables);
						self::assertCount(self::EXPECTED_TABLE_COUNT, $tables);

						$tables_by_name = array_column($tables, null, 'table_name');

						self::assertArrayHasKey($table_name, $tables_by_name);

						self::assertSame(
							self::SCHEMA_METADATA_TABLE_COLLATION,
							$tables_by_name[$table_name]['table_collation']
						);

						self::assertArrayHasKey('orm_contract_generated_records', $tables_by_name);

						self::assertSame(
							'utf8mb4_bin',
							$tables_by_name['orm_contract_generated_records']['table_collation']
						);

						$table = $tables_by_name[$table_name];

						self::assertSame($table_name, $table['table_name']);

						self::assertSame(
							self::SCHEMA_METADATA_COMMENT,
							$table['table_comment'],
							"Table comment changed under {$results_charset} " . "and SQL mode '{$sql_mode}'."
						);

						$columns = $get_columns->invoke($task, $table_name);

						self::assertIsArray($columns);
						self::assertCount(5, $columns);

						self::assertSame(
							self::SCHEMA_METADATA_COLUMN_COMMENTS,
							array_column($columns, 'comment', 'name')
						);

						self::assertSame(
							['label' => self::SCHEMA_METADATA_LABEL_COLLATION],
							array_column($columns, 'collation', 'name')
						);

						$model = $get_pk->invoke($task, [
							'name' => $table_name,
							'comment' => $table['table_comment'],
							'collation' => $table['table_collation'],
							'fields' => $columns
						]);

						self::assertIsArray($model);

						$model = $get_indexes->invoke($task, $model);

						self::assertIsArray($model);
						self::assertSame(self::SCHEMA_METADATA_TABLE_COLLATION, $model['collation']);

						if ($definition === null) {
							$definition = $model;
						} else {
							self::assertSame($definition, $model);
						}
					}
				}
			} finally {
				try {
					self::assertTrue(
						$set_mode->execute([
							'sql_mode' => $original_sql_mode
						])
					);
				} finally {
					self::assertNotFalse($pdo->exec('SET SESSION character_set_results = utf8mb4'));
				}
			}

			self::assertIsArray($definition);

			/*
			 * Generate the PHP model using the actual database
			 * generator and the introspected metadata.
			 */
			$config = $GLOBALS['core']->config;

			self::assertInstanceOf(OConfig::class, $config);

			$config->setDir('ofw_template', dirname(__DIR__, 3) . '/src/Assets/template/');

			$translate = new OTranslate();

			$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

			$GLOBALS['core']->translate = $translate;

			$model_path = $config->getDir('app_model');

			if (!is_dir($model_path) && !mkdir($model_path, 0755, true)) {
				throw new RuntimeException('Could not create temporary model directory.');
			}

			$generate_table = new ReflectionMethod($task, 'generateTable');

			$buffer_level = ob_get_level();

			self::assertTrue(ob_start());

			try {
				$generate_table->invoke($task, $definition);
			} finally {
				while (ob_get_level() > $buffer_level) {
					ob_end_clean();
				}
			}

			$short_class_name = 'OrmContractSchemaRecords';

			$path = $model_path . $short_class_name . '.php';

			self::assertFileExists($path);

			$source = file_get_contents($path);

			self::assertIsString($source);

			self::assertStringContainsString('#[OTable(', $source);

			self::assertStringContainsString("name: '{$table_name}'", $source);

			self::assertStringContainsString("collation: 'utf8mb4_bin'", $source);

			self::assertStringContainsString("collation: 'utf8mb4_unicode_ci'", $source);

			self::assertStringContainsString('{{fields}}', $source);

			self::assertStringContainsString('{{table_attribute}}', $source);

			$class_name = 'Osumi\\OsumiFramework\\App\\Model\\' . $short_class_name;

			if (!class_exists($class_name, false)) {
				require_once $path;
			}

			$prototype = new $class_name();

			self::assertInstanceOf(OModel::class, $prototype);

			/*
			 * Verify that loading the generated PHP model
			 * preserves the native schema metadata.
			 */
			$schema = $prototype->getModel();

			self::assertSame($table_name, $schema['table_name']);

			self::assertSame(self::SCHEMA_METADATA_COMMENT, $schema['table_comment']);

			self::assertSame(self::SCHEMA_METADATA_TABLE_COLLATION, $schema['table_collation']);

			self::assertSame(
				self::SCHEMA_METADATA_LABEL_COLLATION,
				$schema['fields']['label']['collation']
			);

			self::assertNotSame($schema['table_collation'], $schema['fields']['label']['collation']);

			self::assertSame(
				self::SCHEMA_METADATA_COLUMN_COMMENTS,
				array_column($schema['fields'], 'comment', 'name')
			);

			self::assertSame(['id'], $schema['primary_key']);

			self::assertTrue($schema['fields']['id']['auto_increment']);

			self::assertSame(3, $schema['fields']['created_at']['timestamp_precision']);

			self::assertSame(6, $schema['fields']['updated_at']['timestamp_precision']);

			/*
			 * Verify the complete generated CREATE TABLE statement.
			 * The actual replay belongs to the administrative
			 * validation phase and is never executed by PHPUnit.
			 */
			$expected_sql =
				"CREATE TABLE `orm_contract_schema__Records` (\n" .
				"  `id` INT NOT NULL COMMENT '0' AUTO_INCREMENT,\n" .
				'  `label` VARCHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL ' .
				"COMMENT 'O''Brien — Euskara 雪 {{table_attribute}}',\n" .
				"  `created_at` DATETIME(3) COMMENT 'Creation timestamp',\n" .
				"  `updated_at` DATETIME(6) COMMENT 'Update timestamp',\n" .
				"  `deleted_at` DATETIME(3),\n" .
				"  PRIMARY KEY (`id`)\n" .
				') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ' .
				'COLLATE=utf8mb4_bin ' .
				"COMMENT='Iñigo''s table — 雪 {{fields}} ?';";

			self::assertSame($expected_sql, $prototype->toSQL());

			/*
			 * Prove that ordinary ORM operations use the original
			 * physical table name instead of the inferred class name.
			 */
			$model = $class_name::create([
				'label' => 'Answer 42'
			]);

			self::assertTrue($model->save());

			self::assertIsInt($model->id);
			self::assertGreaterThan(0, $model->id);

			$id = $model->id;

			$read = $pdo->prepare('SELECT label FROM `orm_contract_schema__Records` ' . 'WHERE id = :id');

			self::assertTrue($read->execute(['id' => $id]));

			self::assertSame('Answer 42', $read->fetchColumn());

			$fresh = $class_name::findOneFresh([
				'id' => $id
			]);

			self::assertInstanceOf($class_name, $fresh);

			self::assertSame('Answer 42', $fresh->label);

			/*
			 * The explicitly declared column collation, rather than
			 * the binary table default, governs label comparisons.
			 */
			$case_insensitive = $class_name::findOneFresh([
				'label' => 'answer 42'
			]);

			self::assertInstanceOf($class_name, $case_insensitive);

			self::assertSame($id, $case_insensitive->id);

			self::assertSame('Answer 42', $case_insensitive->label);

			self::assertSame(
				1,
				$class_name::count([
					'label' => 'ANSWER 42'
				])
			);

			$fresh->label = 'Life, the Universe and Everything';

			self::assertTrue($fresh->save());

			self::assertTrue($read->execute(['id' => $id]));

			self::assertSame('Life, the Universe and Everything', $read->fetchColumn());

			self::assertTrue($pdo->inTransaction());
		});
	}
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelDatabaseManagedPersistenceTest extends TestCase {
	private TemporaryProject $project;
	private SqlContractPDO $pdo;
	private SqlContractConnectionContainer $container;
	private bool $had_core;
	private mixed $previous_core;
	private string $previous_timezone;

	protected function setUp(): void {
		parent::setUp();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;
		$this->previous_timezone = date_default_timezone_get();

		$this->project = new TemporaryProject();

		$config = new OConfig($this->project->getBasePath());

		$config->setOrmTimestampPrecision(0);
		$config->setOrmResultsCacheEnabled(true);

		$this->pdo = new SqlContractPDO();
		$this->container = new SqlContractConnectionContainer($this->pdo);

		$GLOBALS['core'] = (object) [
			'config' => $config,
			'db_container' => $this->container
		];

		date_default_timezone_set('UTC');

		OModel::invalidateResultsCache();
	}

	protected function tearDown(): void {
		OModel::invalidateResultsCache();

		if ($this->had_core) {
			$GLOBALS['core'] = $this->previous_core;
		} else {
			unset($GLOBALS['core']);
		}

		date_default_timezone_set($this->previous_timezone);

		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Create a synthetic persisted database row.
	 *
	 * @return array<string, string|int|null>
	 */
	private function row(): array {
		return [
			'id' => 7,
			'label' => 'original',
			'computed_amount' => '12.50',
			'computed_number' => '18446744073709551615',
			'managed_payload' => '{ "value": 1 }',
			'created_at' => '2026-01-01 10:00:00',
			'updated_at' => '2026-01-01 10:00:00'
		];
	}

	/**
	 * Create a synthetic managed-field refresh result.
	 *
	 * @return array<string, string>
	 */
	private function managedRow(): array {
		return [
			'computed_amount' => '0025.5',
			'computed_number' => '18446744073709551614',
			'managed_payload' => ' { "value": 2.5000 } '
		];
	}

	/**
	 * Configure the SELECT immediately following the next write.
	 *
	 * @param list<array<string, mixed>>|null $rows Refresh result rows.
	 * @param bool $prepare_result Whether preparing the SELECT succeeds.
	 * @param bool $execute_result Whether executing the SELECT succeeds.
	 */
	private function scheduleRefresh(
		?array $rows = null,
		bool $prepare_result = true,
		bool $execute_result = true
	): void {
		$this->pdo->setResponseForQuery(
			count($this->pdo->queries) + 1,
			$rows ?? [$this->managedRow()],
			$prepare_result,
			$execute_result
		);
	}

	/**
	 * Read a synthetic record through the normal results cache.
	 */
	private function readModel(): DatabaseManagedWriteModel {
		$model = DatabaseManagedWriteModel::findOne([
			'id' => 7
		]);

		self::assertInstanceOf(DatabaseManagedWriteModel::class, $model);

		return $model;
	}

	/**
	 * Verify that a write excludes all managed fields.
	 *
	 * @param int $index Query and statement index.
	 */
	private function assertManagedFieldsExcluded(int $index): void {
		$sql = $this->pdo->queries[$index];
		$statement = $this->pdo->statements[$index];

		foreach (['computed_amount', 'computed_number', 'managed_payload'] as $field_name) {
			self::assertStringNotContainsString("`{$field_name}`", $sql);

			self::assertArrayNotHasKey(":{$field_name}", $statement->bound);
		}
	}

	/**
	 * Verify an automatic refresh using a simple primary key.
	 *
	 * @param int $index Query and statement index.
	 * @param string $table_name Expected physical table.
	 * @param int $id Expected persisted identity.
	 */
	private function assertRefreshQuery(int $index, string $table_name, int $id): void {
		self::assertSame(
			'SELECT `computed_amount`,`computed_number`,`managed_payload` ' .
				"FROM `{$table_name}` WHERE `id` = :id LIMIT 2",
			$this->pdo->queries[$index]
		);

		self::assertSame([':id' => $id], $this->pdo->statements[$index]->bound);

		self::assertSame(PDO::PARAM_INT, $this->pdo->statements[$index]->bound_types[':id']);
	}

	private function assertManagedValuesReset(DatabaseManagedWriteModel $model): void {
		self::assertNull($model->computed_amount);
		self::assertNull($model->computed_number);
		self::assertNull($model->managed_payload);
	}

	private function assertManagedValuesPreserved(DatabaseManagedWriteModel $model): void {
		self::assertSame('12.50', $model->computed_amount);

		self::assertSame('18446744073709551615', $model->computed_number);

		self::assertSame('{ "value": 1 }', $model->managed_payload);
	}

	private function assertManagedValuesRefreshed(DatabaseManagedWriteModel $model): void {
		self::assertSame('25.50', $model->computed_amount);

		self::assertSame('18446744073709551614', $model->computed_number);

		self::assertSame(' { "value": 2.5000 } ', $model->managed_payload);
	}

	public function testInsertExcludesAndRefreshesManagedFields(): void {
		$model = DatabaseManagedWriteModel::create([
			'label' => 'new record'
		]);

		$this->scheduleRefresh();

		self::assertTrue($model->save());

		self::assertCount(2, $this->pdo->queries);

		self::assertSame(
			'INSERT INTO `database_managed_write_records` ' .
				'(`label`,`created_at`,`updated_at`) ' .
				'VALUES (:label,:created_at,:updated_at)',
			$this->pdo->queries[0]
		);

		$this->assertManagedFieldsExcluded(0);
		$this->assertRefreshQuery(1, 'database_managed_write_records', 7);

		$statement = $this->pdo->statements[0];

		self::assertSame('new record', $statement->bound[':label']);
		self::assertArrayNotHasKey(':id', $statement->bound);

		self::assertSame(7, $model->id);
		self::assertSame(1, $this->pdo->last_insert_id_calls);
		self::assertSame(1, $this->container->connection_requests);

		self::assertFalse($model->isNewForTest());

		self::assertNotNull($model->created_at);
		self::assertNotNull($model->updated_at);

		self::assertSame($model->created_at, $statement->bound[':created_at']);

		self::assertSame($model->updated_at, $statement->bound[':updated_at']);

		$this->assertManagedValuesRefreshed($model);

		self::assertTrue($model->save());
		self::assertCount(2, $this->pdo->queries);
	}

	public function testFailedInsertPreservesNewRecordState(): void {
		$model = DatabaseManagedWriteModel::create([
			'label' => 'new record'
		]);

		$this->pdo->next_execute_result = false;

		self::assertFalse($model->save());

		$this->assertManagedFieldsExcluded(0);

		self::assertTrue($model->isNewForTest());
		self::assertNull($model->id);
		self::assertNull($model->created_at);
		self::assertNull($model->updated_at);

		self::assertSame(0, $this->pdo->last_insert_id_calls);
		self::assertCount(1, $this->pdo->queries);

		$this->assertManagedValuesReset($model);

		$this->scheduleRefresh();

		self::assertTrue($model->save());

		self::assertSame(7, $model->id);
		self::assertCount(3, $this->pdo->queries);

		$this->assertManagedValuesRefreshed($model);
	}

	public function testUpdateExcludesAndRefreshesManagedFields(): void {
		$this->pdo->next_rows = [$this->row()];

		$model = $this->readModel();

		$this->assertManagedValuesPreserved($model);

		self::assertSame('original', $this->readModel()->label);
		self::assertCount(1, $this->pdo->queries);

		$model->label = 'updated';

		$previous_requests = $this->container->connection_requests;

		$this->scheduleRefresh();

		self::assertTrue($model->save());

		self::assertSame(
			'UPDATE `database_managed_write_records` SET ' .
				'`label` = :label,`updated_at` = :updated_at ' .
				'WHERE `id` = :id',
			$this->pdo->queries[1]
		);

		$this->assertManagedFieldsExcluded(1);
		$this->assertRefreshQuery(2, 'database_managed_write_records', 7);

		$statement = $this->pdo->statements[1];

		self::assertSame('updated', $statement->bound[':label']);
		self::assertSame(7, $statement->bound[':id']);
		self::assertSame(PDO::PARAM_INT, $statement->bound_types[':id']);

		self::assertSame($model->updated_at, $statement->bound[':updated_at']);

		self::assertSame('2026-01-01 10:00:00', $model->created_at);

		self::assertSame($previous_requests + 1, $this->container->connection_requests);

		$this->assertManagedValuesRefreshed($model);

		self::assertCount(3, $this->pdo->queries);

		$this->pdo->next_rows = [
			array_replace($this->row(), [
				'label' => 'updated',
				'computed_amount' => '30.00'
			])
		];

		$reloaded = $this->readModel();

		self::assertSame('updated', $reloaded->label);
		self::assertSame('30.00', $reloaded->computed_amount);

		self::assertCount(4, $this->pdo->queries);

		self::assertTrue($model->save());
		self::assertCount(4, $this->pdo->queries);
	}

	public function testNoOpSavePreservesManagedValuesAndCache(): void {
		$this->pdo->next_rows = [$this->row()];

		$model = $this->readModel();

		$model->computed_amount = '12.50';

		self::assertTrue($model->save());

		$this->assertManagedValuesPreserved($model);

		self::assertSame('2026-01-01 10:00:00', $model->updated_at);

		$this->assertManagedValuesPreserved($this->readModel());

		self::assertCount(1, $this->pdo->queries);
	}

	public function testFailedUpdatePreservesManagedValuesAndCache(): void {
		$this->pdo->next_rows = [$this->row()];

		$model = $this->readModel();

		$model->label = 'pending';

		$this->pdo->next_execute_result = false;

		self::assertFalse($model->save());

		$this->assertManagedFieldsExcluded(1);
		$this->assertManagedValuesPreserved($model);

		self::assertSame('pending', $model->label);

		self::assertSame('2026-01-01 10:00:00', $model->updated_at);

		self::assertCount(2, $this->pdo->queries);

		$cached = $this->readModel();

		self::assertSame('original', $cached->label);

		$this->assertManagedValuesPreserved($cached);

		self::assertCount(2, $this->pdo->queries);

		$this->scheduleRefresh();

		self::assertTrue($model->save());

		$this->assertManagedValuesRefreshed($model);

		self::assertCount(4, $this->pdo->queries);
	}

	/**
	 * @return array<string, array{bool, bool}>
	 */
	public static function deletionScenarios(): array {
		return [
			'hard delete' => [false, true],
			'failed hard delete' => [false, false],
			'soft delete' => [true, true],
			'failed soft delete' => [true, false]
		];
	}

	#[DataProvider('deletionScenarios')]
	public function testDeletionExcludesManagedFields(bool $soft_delete, bool $success): void {
		$model = $soft_delete
			? DatabaseManagedSoftDeleteWriteModel::from($this->row() + ['deleted_at' => null])
			: DatabaseManagedWriteModel::from($this->row());

		$this->pdo->next_execute_result = $success;

		if ($soft_delete && $success) {
			$this->scheduleRefresh();
		}

		self::assertSame($success, $model->delete());

		self::assertCount($soft_delete && $success ? 2 : 1, $this->pdo->queries);

		self::assertSame(1, $this->container->connection_requests);

		$this->assertManagedFieldsExcluded(0);

		if ($soft_delete) {
			self::assertSame(
				'UPDATE `database_managed_soft_delete_records` SET ' .
					'`deleted_at` = :deleted_at WHERE `id` = :id',
				$this->pdo->queries[0]
			);

			self::assertInstanceOf(DatabaseManagedSoftDeleteWriteModel::class, $model);

			if ($success) {
				self::assertNotNull($model->deleted_at);

				self::assertSame($model->deleted_at, $this->pdo->statements[0]->bound[':deleted_at']);

				$this->assertRefreshQuery(1, 'database_managed_soft_delete_records', 7);
			} else {
				self::assertNull($model->deleted_at);
			}
		} else {
			self::assertSame(
				'DELETE FROM `database_managed_write_records` ' . 'WHERE `id` = :id',
				$this->pdo->queries[0]
			);
		}

		self::assertSame(7, $this->pdo->statements[0]->bound[':id']);

		self::assertSame($success && !$soft_delete, $model->isNewForTest());

		if (!$success) {
			$this->assertManagedValuesPreserved($model);
		} elseif ($soft_delete) {
			$this->assertManagedValuesRefreshed($model);
		} else {
			$this->assertManagedValuesReset($model);
		}
	}

	public function testHardDeletedModelCanBeInsertedAgain(): void {
		$model = DatabaseManagedWriteModel::from($this->row());

		self::assertTrue($model->delete());
		self::assertTrue($model->isNewForTest());

		$this->assertManagedValuesReset($model);

		$this->pdo->last_insert_id_result = '8';

		$this->scheduleRefresh();

		self::assertTrue($model->save());

		$this->assertManagedFieldsExcluded(1);

		$this->assertRefreshQuery(2, 'database_managed_write_records', 8);

		self::assertSame(8, $model->id);
		self::assertFalse($model->isNewForTest());

		$this->assertManagedValuesRefreshed($model);

		self::assertCount(3, $this->pdo->queries);
		self::assertSame(1, $this->pdo->last_insert_id_calls);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function protectedOperations(): array {
		return [
			'insert' => ['insert'],
			'update' => ['update'],
			'delete' => ['delete']
		];
	}

	#[DataProvider('protectedOperations')]
	public function testModifiedManagedValuesDoNotReachPdo(string $operation): void {
		$model =
			$operation === 'insert'
			? DatabaseManagedWriteModel::create([
				'label' => 'new record'
			])
			: DatabaseManagedWriteModel::from($this->row());

		$model->computed_amount = '100.00';

		try {
			if ($operation === 'delete') {
				$model->delete();
			} else {
				$model->save();
			}

			self::fail('A modified database-managed value was accepted.');
		} catch (LogicException $exception) {
			self::assertSame(
				"Database-managed field 'computed_amount' cannot be modified.",
				$exception->getMessage()
			);
		}

		self::assertCount(0, $this->pdo->queries);
	}

	public function testCompositePrimaryKeyPersistence(): void {
		$model = DatabaseManagedCompositeWriteModel::create([
			'tenant_id' => '18446744073709551615',
			'record_code' => 'alpha',
			'label' => 'new record'
		]);

		$this->scheduleRefresh([['computed_amount' => '30.00']]);

		self::assertTrue($model->save());

		self::assertStringContainsString('CAST(:tenant_id AS UNSIGNED)', $this->pdo->queries[0]);

		self::assertStringNotContainsString('`computed_amount`', $this->pdo->queries[0]);

		self::assertArrayNotHasKey(':computed_amount', $this->pdo->statements[0]->bound);

		self::assertSame('18446744073709551615', $this->pdo->statements[0]->bound[':tenant_id']);

		self::assertSame(PDO::PARAM_STR, $this->pdo->statements[0]->bound_types[':tenant_id']);

		self::assertSame('alpha', $this->pdo->statements[0]->bound[':record_code']);

		$refresh_sql =
			'SELECT `computed_amount` ' .
			'FROM `database_managed_composite_records` ' .
			'WHERE `tenant_id` = CAST(:tenant_id AS UNSIGNED) ' .
			'AND `record_code` = :record_code LIMIT 2';

		$identity = [
			':tenant_id' => '18446744073709551615',
			':record_code' => 'alpha'
		];

		self::assertSame($refresh_sql, $this->pdo->queries[1]);

		self::assertSame($identity, $this->pdo->statements[1]->bound);

		self::assertSame(PDO::PARAM_STR, $this->pdo->statements[1]->bound_types[':tenant_id']);

		self::assertSame('30.00', $model->computed_amount);
		self::assertSame(0, $this->pdo->last_insert_id_calls);

		$model->label = 'updated';

		$this->scheduleRefresh([['computed_amount' => '45.00']]);

		self::assertTrue($model->save());

		self::assertSame(
			'UPDATE `database_managed_composite_records` SET ' .
				'`label` = :label,`updated_at` = :updated_at ' .
				'WHERE `tenant_id` = CAST(:tenant_id AS UNSIGNED) ' .
				'AND `record_code` = :record_code',
			$this->pdo->queries[2]
		);

		self::assertArrayNotHasKey(':computed_amount', $this->pdo->statements[2]->bound);

		self::assertSame('18446744073709551615', $this->pdo->statements[2]->bound[':tenant_id']);

		self::assertSame('alpha', $this->pdo->statements[2]->bound[':record_code']);

		self::assertSame($refresh_sql, $this->pdo->queries[3]);

		self::assertSame($identity, $this->pdo->statements[3]->bound);

		self::assertSame('45.00', $model->computed_amount);

		self::assertCount(4, $this->pdo->queries);
		self::assertSame(0, $this->pdo->last_insert_id_calls);
	}

	/**
	 * Provide failures after each supported write operation.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function refreshFailureScenarios(): array {
		$scenarios = [];

		foreach (['insert', 'update', 'soft delete'] as $operation) {
			foreach (['prepare', 'execute', 'missing row', 'invalid value'] as $failure) {
				$scenarios["{$operation}: {$failure}"] = [$operation, $failure];
			}
		}

		return $scenarios;
	}

	#[DataProvider('refreshFailureScenarios')]
	public function testSuccessfulWriteWithFailedRefresh(string $operation, string $failure): void {
		$this->pdo->next_rows = [$this->row()];

		$cached = $this->readModel();

		self::assertSame('original', $cached->label);
		self::assertCount(1, $this->pdo->queries);

		$model = match ($operation) {
			'insert' => DatabaseManagedWriteModel::create([
				'label' => 'new record'
			]),
			'soft delete' => DatabaseManagedSoftDeleteWriteModel::from(
				$this->row() + ['deleted_at' => null]
			),
			default => DatabaseManagedWriteModel::from($this->row())
		};

		if ($operation === 'insert') {
			$this->pdo->last_insert_id_result = '8';
		} elseif ($operation === 'update') {
			$model->label = 'updated';
		}

		$row = $this->managedRow();

		switch ($failure) {
			case 'prepare':
				$this->scheduleRefresh([], false);
				break;

			case 'execute':
				$this->scheduleRefresh([], true, false);
				break;

			case 'missing row':
				$this->scheduleRefresh([]);
				break;

			case 'invalid value':
				$row['managed_payload'] = '{"value":}';

				$this->scheduleRefresh([$row]);
				break;
		}

		try {
			if ($operation === 'soft delete') {
				$model->delete();
			} else {
				$model->save();
			}

			self::fail('A failed automatic refresh was accepted.');
		} catch (ODatabaseManagedRefreshException $exception) {
			self::assertSame(
				'Database write executed successfully, but database-managed field refresh failed.',
				$exception->getMessage()
			);

			self::assertTrue($exception->wasWriteExecuted());

			self::assertNotNull($exception->getPrevious());
		}

		self::assertCount(3, $this->pdo->queries);

		$this->assertManagedFieldsExcluded(1);

		self::assertStringStartsWith(
			'SELECT `computed_amount`,`computed_number`,`managed_payload`',
			$this->pdo->queries[2]
		);

		self::assertFalse($model->isNewForTest());

		self::assertSame($operation === 'insert' ? 8 : 7, $model->id);

		self::assertSame($operation === 'insert' ? 1 : 0, $this->pdo->last_insert_id_calls);

		self::assertSame(
			match ($operation) {
				'insert' => 'new record',
				'update' => 'updated',
				default => 'original'
			},
			$model->label
		);

		self::assertNotNull($model->created_at);
		self::assertNotNull($model->updated_at);

		if ($operation === 'soft delete') {
			self::assertInstanceOf(DatabaseManagedSoftDeleteWriteModel::class, $model);

			self::assertNotNull($model->deleted_at);
		}

		$this->assertManagedValuesReset($model);

		/*
		 * The completed write must not be repeated.
		 */
		self::assertTrue($model->save());

		self::assertCount(3, $this->pdo->queries);

		/*
		 * The previous results cache must have been invalidated.
		 */
		$this->pdo->next_rows = [
			array_replace($this->row(), [
				'label' => 'after write'
			])
		];

		self::assertSame('after write', $this->readModel()->label);

		self::assertCount(4, $this->pdo->queries);

		/*
		 * Explicit refresh must recover the unavailable values
		 * without repeating the original write.
		 */
		$this->pdo->next_rows = [$this->managedRow()];

		$model->refreshDatabaseManagedFields();

		$this->assertManagedValuesRefreshed($model);

		self::assertCount(5, $this->pdo->queries);

		self::assertTrue($model->save());

		self::assertCount(5, $this->pdo->queries);
	}

	public function testSaveDoesNotCommitAnActiveTransaction(): void {
		self::assertTrue($this->pdo->beginTransaction());

		try {
			$model = DatabaseManagedWriteModel::from($this->row());

			$model->label = 'transactional';

			$this->scheduleRefresh();

			self::assertTrue($model->save());

			$this->assertManagedFieldsExcluded(0);
			$this->assertManagedValuesRefreshed($model);

			self::assertTrue($this->pdo->inTransaction());

			self::assertCount(2, $this->pdo->queries);
		} finally {
			if ($this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
		}

		self::assertFalse($this->pdo->inTransaction());
	}

	public function testFailedRefreshDoesNotEndActiveTransaction(): void {
		self::assertTrue($this->pdo->beginTransaction());

		try {
			$model = DatabaseManagedWriteModel::create([
				'label' => 'transactional'
			]);

			$this->scheduleRefresh([], true, false);

			try {
				$model->save();

				self::fail('A failed automatic refresh was accepted.');
			} catch (ODatabaseManagedRefreshException $exception) {
				self::assertTrue($exception->wasWriteExecuted());
			}

			self::assertTrue($this->pdo->inTransaction());

			self::assertFalse($model->isNewForTest());
			self::assertSame(7, $model->id);

			$this->assertManagedValuesReset($model);

			self::assertCount(2, $this->pdo->queries);
		} finally {
			if ($this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
		}

		self::assertFalse($this->pdo->inTransaction());
	}

	/**
	 * Provide managed automatic refresh failure scenarios.
	 *
	 * @return array<string, array{string}>
	 */
	public static function managedRefreshFailureModes(): array {
		return [
			'propagated failure' => ['propagated'],
			'caught nested failure' => ['nested-caught'],
			'caught owner failure' => ['owner-caught']
		];
	}

	/**
	 * Verify the interaction between automatic managed-field
	 * refresh failures and managed transaction ownership.
	 *
	 * @param string $mode Failure handling scenario.
	 *
	 * @return void
	 */
	#[DataProvider('managedRefreshFailureModes')]
	public function testManagedTransactionRefreshFailure(
		string $mode
	): void {
		$model = DatabaseManagedWriteModel::from(
			$this->row()
		);

		$model->label = 'transactional';

		/*
     * The UPDATE succeeds, but its subsequent automatic
     * managed-field SELECT fails during execution.
     */
		$this->scheduleRefresh([], true, false);

		$original = null;
		$failure = null;
		$result = null;

		$write = static function (PDO $pdo) use (
			$model,
			&$original
		): void {
			try {
				$model->save();

				self::fail(
					'A failed automatic refresh was accepted.'
				);
			} catch (ODatabaseManagedRefreshException $exception) {
				$original = $exception;

				self::assertTrue(
					$exception->wasWriteExecuted()
				);

				self::assertNotNull(
					$exception->getPrevious()
				);

				self::assertTrue(
					$pdo->inTransaction()
				);

				throw $exception;
			}
		};

		try {
			$result = ODB::transaction(
				static function (PDO $pdo) use (
					$mode,
					$write
				): int {
					if ($mode === 'propagated') {
						$write($pdo);
					} else {
						try {
							if ($mode === 'nested-caught') {
								ODB::transaction($write);
							} else {
								$write($pdo);
							}
						} catch (ODatabaseManagedRefreshException $exception) {
							self::assertTrue(
								$exception->wasWriteExecuted()
							);

							self::assertTrue(
								$pdo->inTransaction()
							);
						}
					}

					return 42;
				}
			);
		} catch (
			ODatabaseManagedRefreshException |
			OTransactionException $exception
		) {
			$failure = $exception;
		}

		self::assertInstanceOf(
			ODatabaseManagedRefreshException::class,
			$original
		);

		self::assertTrue(
			$original->wasWriteExecuted()
		);

		if ($mode === 'propagated') {
			self::assertSame($original, $failure);
			self::assertNull($result);
		} elseif ($mode === 'nested-caught') {
			self::assertInstanceOf(
				OTransactionException::class,
				$failure
			);

			self::assertStringContainsString(
				'marked rollback-only',
				$failure->getMessage()
			);

			self::assertSame(
				$original,
				$failure->getPrevious()
			);

			self::assertNull(
				$failure->getRollbackFailure()
			);

			self::assertNull($result);
		} else {
			self::assertNull($failure);

			self::assertSame(42, $result);
		}

		self::assertCount(2, $this->pdo->queries);

		$this->assertManagedFieldsExcluded(0);

		$this->assertRefreshQuery(
			1,
			'database_managed_write_records',
			7
		);

		$this->assertManagedValuesReset($model);

		self::assertFalse($model->isNewForTest());

		self::assertSame(7, $model->id);

		self::assertSame('transactional', $model->label);

		self::assertFalse($this->pdo->inTransaction());

		self::assertSame(
			1,
			$this->pdo->begin_transaction_calls
		);

		self::assertSame(
			$mode === 'owner-caught' ? 1 : 0,
			$this->pdo->commit_calls
		);

		self::assertSame(
			$mode === 'owner-caught' ? 0 : 1,
			$this->pdo->rollback_calls
		);
	}

	public function testOrdinaryModelWritesRequireNoRefresh(): void {
		$model = ExampleModel::create([
			'name' => 'ordinary',
			'active' => true
		]);

		self::assertTrue($model->save());
		self::assertCount(1, $this->pdo->queries);

		$model->name = 'updated';

		self::assertTrue($model->save());
		self::assertCount(2, $this->pdo->queries);

		self::assertTrue($model->delete());
		self::assertCount(3, $this->pdo->queries);

		self::assertStringStartsWith('INSERT INTO', $this->pdo->queries[0]);

		self::assertStringStartsWith('UPDATE', $this->pdo->queries[1]);

		self::assertStringStartsWith('UPDATE', $this->pdo->queries[2]);
	}
}

/**
 * Model covering all database-managed persistence modes.
 */
class DatabaseManagedWriteModel extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OField(type: OField::VARCHAR, max: 50, nullable: false)]
	public ?string $label = null;

	#[OField(
		type: OField::DECIMAL,
		nullable: false,
		precision: 12,
		scale: 2,
		generated: OField::VIRTUAL
	)]
	public ?string $computed_amount = null;

	#[OField(type: OField::BIGINT, unsigned: true, generated: OField::STORED)]
	public ?string $computed_number = null;

	#[OField(type: OField::JSON, database_managed: true)]
	public ?string $managed_payload = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	protected static function getTableName(): string {
		return 'database_managed_write_records';
	}

	public function isNewForTest(): bool {
		return $this->is_new_record;
	}
}

/**
 * Model covering soft deletion with database-managed fields.
 */
final class DatabaseManagedSoftDeleteWriteModel extends DatabaseManagedWriteModel {
	#[ODeletedAt]
	public ?string $deleted_at = null;

	protected static function getTableName(): string {
		return 'database_managed_soft_delete_records';
	}
}

/**
 * Model covering composite identities with database-managed fields.
 */
final class DatabaseManagedCompositeWriteModel extends OModel {
	#[OPK(type: OField::BIGINT, incr: false, unsigned: true)]
	public ?string $tenant_id = null;

	#[OPK(type: OField::VARCHAR, incr: false, max: 20)]
	public ?string $record_code = null;

	#[OField(type: OField::VARCHAR, max: 50)]
	public ?string $label = null;

	#[OField(type: OField::DECIMAL, precision: 12, scale: 2, generated: OField::STORED)]
	public ?string $computed_amount = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	protected static function getTableName(): string {
		return 'database_managed_composite_records';
	}
}

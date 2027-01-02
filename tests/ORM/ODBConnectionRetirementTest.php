<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use PDOException;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Generated\Record as GeneratedRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractFactoryConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ODBConnectionRetirementTest extends TestCase {
	private const array SETTINGS = [
		'driver' => 'mysql',
		'host' => 'localhost',
		'user' => 'test-user',
		'pass' => 'test-password',
		'name' => 'test-database',
		'charset' => 'UTF8'
	];

	private TemporaryProject $project;

	private SqlContractFactoryConnectionContainer $container;

	private SqlContractPDO $pdo;

	private string $index;

	private bool $had_core;

	private mixed $previous_core;

	private string $previous_timezone;

	/**
	 * Install an isolated framework context.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;
		$this->previous_timezone = date_default_timezone_get();

		$this->project = new TemporaryProject();

		$config = new OConfig($this->project->getBasePath());

		foreach (self::SETTINGS as $key => $value) {
			$config->setDB($key, $value);
		}

		$config->setOrmResultsCacheEnabled(true);

		$this->container = new SqlContractFactoryConnectionContainer();

		$GLOBALS['core'] = (object) [
			'config' => $config,
			'db_container' => $this->container
		];

		date_default_timezone_set('UTC');

		$connection = $this->container->getConnection(...array_values(self::SETTINGS));

		self::assertInstanceOf(SqlContractPDO::class, $connection['link']);

		$this->pdo = $connection['link'];
		$this->index = $connection['index'];

		OModel::invalidateResultsCache();
	}

	/**
	 * Restore the original framework context.
	 */
	protected function tearDown(): void {
		try {
			$this->pdo->in_transaction_exception = null;

			if ($this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}

			$this->container->closeAllConnections();
		} finally {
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
	}

	/**
	 * Execute an operation expected to fail.
	 *
	 * @param callable(): mixed $operation Tested operation.
	 *
	 * @return Throwable Captured failure.
	 */
	private static function captureFailure(callable $operation): Throwable {
		try {
			$operation();
		} catch (Throwable $failure) {
			return $failure;
		}

		self::fail('The operation was expected to fail.');
	}

	/**
	 * Create a synthetic ORM result row.
	 *
	 * @param string $label Record label.
	 *
	 * @return array<string, mixed> Database row.
	 */
	private static function databaseRow(string $label): array {
		return [
			'id' => 7,
			'label' => $label,
			'created_at' => '2026-12-23 10:34:12',
			'updated_at' => '2026-12-23 10:34:12'
		];
	}

	/**
	 * Verify that retirement requires the exact registered
	 * PDO and does not create replacement connections.
	 */
	public function testRetirementRequiresConnectionIdentity(): void {
		self::assertFalse($this->container->retireConnection('unknown-index', $this->pdo));

		self::assertFalse($this->container->retireConnection($this->index, new SqlContractPDO()));

		self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));

		self::assertNull($this->container->getConnectionByIndex($this->index));

		self::assertFalse($this->container->retireConnection($this->index, $this->pdo));

		self::assertSame(1, $this->container->connection_creations);

		$replacement = $this->container->getConnection(...array_values(self::SETTINGS));

		self::assertSame($this->index, $replacement['index']);

		self::assertNotSame($this->pdo, $replacement['link']);

		self::assertFalse($this->container->retireConnection($this->index, $this->pdo));

		self::assertSame($replacement, $this->container->getConnectionByIndex($this->index));

		self::assertSame(2, $this->container->connection_creations);

		self::assertSame([], $this->pdo->queries);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);
	}

	/**
	 * Verify that an externally owned transaction
	 * prevents connection retirement.
	 */
	public function testRetirementRejectsExternalTransaction(): void {
		self::assertTrue($this->pdo->beginTransaction());

		try {
			$failure = self::captureFailure(
				fn(): bool => $this->container->retireConnection($this->index, $this->pdo)
			);

			self::assertInstanceOf(LogicException::class, $failure);

			self::assertSame(
				'Cannot retire a connection with an active transaction.',
				$failure->getMessage()
			);

			self::assertTrue($this->pdo->inTransaction());

			self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

			self::assertSame(0, $this->pdo->commit_calls);
			self::assertSame(0, $this->pdo->rollback_calls);
			self::assertSame([], $this->pdo->queries);
		} finally {
			$this->pdo->rollBack();
		}

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that an unknown transaction state prevents
	 * retirement and preserves the original failure.
	 */
	public function testRetirementRejectsUnknownTransactionState(): void {
		$failure = new PDOException('Simulated transaction state failure.');

		$this->pdo->in_transaction_exception = $failure;

		try {
			$actual = self::captureFailure(
				fn(): bool => $this->container->retireConnection($this->index, $this->pdo)
			);

			self::assertSame($failure, $actual);

			self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

			self::assertSame(1, $this->container->connection_creations);

			self::assertSame([], $this->pdo->queries);
			self::assertSame(0, $this->pdo->commit_calls);
			self::assertSame(0, $this->pdo->rollback_calls);
		} finally {
			$this->pdo->in_transaction_exception = null;
		}
	}

	/**
	 * Verify that retirement cannot remove the owner
	 * of an active managed transaction.
	 */
	public function testRetirementRejectsManagedTransaction(): void {
		$result = ODB::transaction(function (PDO $pdo): int {
			$failure = self::captureFailure(
				fn(): bool => $this->container->retireConnection($this->index, $pdo)
			);

			self::assertInstanceOf(LogicException::class, $failure);

			self::assertSame('Cannot retire a managed transaction connection.', $failure->getMessage());

			self::assertTrue($pdo->inTransaction());

			self::assertSame($pdo, $this->container->getConnectionByIndex($this->index)['link']);

			return 42;
		});

		self::assertSame(42, $result);
		self::assertSame(1, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);

		self::assertSame(1, $this->container->connection_creations);

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));
	}

	/**
	 * Verify that logical ownership protects a connection
	 * even after its physical transaction has ended.
	 */
	public function testManagedOwnerRemainsProtectedAfterPhysicalEnd(): void {
		$failure = self::captureFailure(
			fn(): mixed => ODB::transaction(function (PDO $pdo): void {
				self::assertTrue($pdo->rollBack());
				self::assertFalse($pdo->inTransaction());

				$retirement_failure = self::captureFailure(
					fn(): bool => $this->container->retireConnection($this->index, $pdo)
				);

				self::assertInstanceOf(LogicException::class, $retirement_failure);

				self::assertSame(
					'Cannot retire a managed transaction connection.',
					$retirement_failure->getMessage()
				);

				self::assertSame($pdo, $this->container->getConnectionByIndex($this->index)['link']);
			})
		);

		self::assertInstanceOf(OTransactionException::class, $failure);

		self::assertSame('Managed database transaction ended before commit.', $failure->getMessage());

		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(1, $this->pdo->rollback_calls);

		self::assertSame(1, $this->container->connection_creations);

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));
	}

	/**
	 * Verify that existing ODB objects cannot use
	 * retired or replacement connections.
	 */
	public function testRetiredConnectionInvalidatesExistingOdbAccess(): void {
		$old = new ODB();

		$this->pdo->next_rows = [['value' => 1]];

		self::assertTrue($old->query('SELECT 1 AS value'));

		self::assertSame([['value' => 1]], $old->all());

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));

		$failure = self::captureFailure(fn(): bool => $old->query('SELECT 2 AS value'));

		self::assertInstanceOf(RuntimeException::class, $failure);

		self::assertStringContainsString('no longer registered', $failure->getMessage());

		self::assertSame([], $old->all());

		$new = new ODB();

		self::assertNotSame($old->link, $new->link);
		self::assertSame($this->pdo, $old->link);

		$failure = self::captureFailure(fn(): bool => $old->connect());

		self::assertInstanceOf(RuntimeException::class, $failure);

		self::assertStringContainsString('has been replaced', $failure->getMessage());

		self::assertSame(['SELECT 1 AS value'], $this->pdo->queries);

		self::assertInstanceOf(SqlContractPDO::class, $new->link);

		self::assertSame([], $new->link->queries);

		self::assertSame(2, $this->container->connection_creations);
	}

	/**
	 * Verify that retirement invalidates only cached
	 * result rows associated with the retired PDO.
	 */
	public function testRetirementInvalidatesAssociatedCache(): void {
		$settings = self::SETTINGS;
		$settings['name'] = 'another-database';

		$independent = $this->container->getConnection(...array_values($settings));

		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);

		$cache = new ReflectionProperty(OModel::class, 'results_cache');

		$schema_cache = new ReflectionProperty(OModel::class, 'schema_cache');

		$cached_rows = $cache->getValue();
		$cached_schemas = $schema_cache->getValue();

		self::assertCount(1, $cached_rows);

		self::assertFalse($this->container->retireConnection($this->index, $independent['link']));

		self::assertSame($cached_rows, $cache->getValue());

		self::assertTrue(
			$this->container->retireConnection($independent['index'], $independent['link'])
		);

		self::assertSame($cached_rows, $cache->getValue());

		self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);

		self::assertCount(1, $this->pdo->queries);

		self::assertTrue($this->container->retireConnection($this->index, $this->pdo));

		self::assertSame([], $cache->getValue());

		self::assertSame($cached_schemas, $schema_cache->getValue());

		self::assertSame(2, $this->container->connection_creations);

		$replacement = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $replacement);

		self::assertNotSame($this->pdo, $replacement);

		$replacement->next_rows = [self::databaseRow('Fresh value')];

		self::assertSame('Fresh value', Record::findOne(['id' => 7])?->label);

		self::assertCount(1, $replacement->queries);

		self::assertSame(3, $this->container->connection_creations);
	}

	/**
	 * Verify that connection loss reporting requires
	 * recognized diagnostics and the current PDO identity.
	 */
	public function testConnectionLossRegistration(): void {
		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2006, 'Connection lost.'];

		$ordinary_failure = new PDOException('Duplicate key.');

		$ordinary_failure->errorInfo = ['23000', 1062, 'Duplicate key.'];

		self::assertFalse(
			$this->container->reportConnectionFailure(
				'mysql',
				$this->index,
				$this->pdo,
				$ordinary_failure
			)
		);

		self::assertFalse(
			$this->container->reportConnectionFailure('mysql', 'unknown-index', $this->pdo, $failure)
		);

		self::assertFalse(
			$this->container->reportConnectionFailure(
				'mysql',
				$this->index,
				new SqlContractPDO(),
				$failure
			)
		);

		self::assertFalse($this->container->isConnectionMarkedLost($this->pdo));

		self::assertTrue(
			$this->container->reportConnectionFailure('mysql', $this->index, $this->pdo, $failure)
		);

		self::assertTrue(
			$this->container->reportConnectionFailure('mysql', $this->index, $this->pdo, $failure)
		);

		self::assertTrue($this->container->isConnectionMarkedLost($this->pdo));

		self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

		$blocked = self::captureFailure(
			fn(): array => $this->container->getConnection(...array_values(self::SETTINGS))
		);

		self::assertInstanceOf(RuntimeException::class, $blocked);

		self::assertSame('The database connection is marked as lost.', $blocked->getMessage());

		self::assertSame(1, $this->container->connection_creations);

		self::assertSame([], $this->pdo->queries);

		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);

		$replacement = ODB::reconnect();

		self::assertNotSame($this->pdo, $replacement);

		self::assertFalse($this->container->isConnectionMarkedLost($replacement));

		self::assertFalse(
			$this->container->reportConnectionFailure('mysql', $this->index, $this->pdo, $failure)
		);

		self::assertSame($replacement, ODB::getInstance());

		self::assertSame(2, $this->container->connection_creations);
	}

	/**
	 * Verify that failure markers do not keep retired
	 * PDO connections alive.
	 */
	public function testConnectionLossMarkerUsesWeakReferences(): void {
		$settings = self::SETTINGS;
		$settings['name'] = 'temporary-database';

		$connection = $this->container->getConnection(...array_values($settings));

		$pdo = $connection['link'];

		$reference = WeakReference::create($pdo);

		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2006, 'Connection lost.'];

		self::assertTrue(
			$this->container->reportConnectionFailure('mysql', $connection['index'], $pdo, $failure)
		);

		self::assertTrue($this->container->retireConnection($connection['index'], $pdo));

		unset($connection, $pdo);

		self::assertNull($reference->get());
	}

	/**
	 * Verify that connection loss invalidates cached ORM
	 * results before another connection is acquired.
	 */
	public function testConnectionLossInvalidatesCachedResults(): void {
		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);

		$cache = new ReflectionProperty(OModel::class, 'results_cache');

		$schema_cache = new ReflectionProperty(OModel::class, 'schema_cache');

		$cached_rows = $cache->getValue();
		$cached_schemas = $schema_cache->getValue();

		self::assertCount(1, $cached_rows);

		$settings = self::SETTINGS;
		$settings['name'] = 'independent-database';

		$independent = $this->container->getConnection(...array_values($settings));

		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2013, 'Connection lost.'];

		self::assertTrue(
			$this->container->reportConnectionFailure(
				'mysql',
				$independent['index'],
				$independent['link'],
				$failure
			)
		);

		self::assertSame($cached_rows, $cache->getValue());

		$odb = new ODB();

		$this->pdo->next_prepare_result = $failure;

		$actual = self::captureFailure(fn(): bool => $odb->query('SELECT 42'));

		self::assertSame($failure, $actual->getPrevious());

		self::assertSame([], $cache->getValue());

		self::assertSame($cached_schemas, $schema_cache->getValue());

		self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

		$operations = [
			fn(): bool => $odb->connect(),
			fn(): bool => $odb->query('SELECT 43'),
			static fn(): PDO => ODB::getInstance(),
			static fn(): ?Record => Record::findOne(['id' => 7])
		];

		foreach ($operations as $operation) {
			$blocked = self::captureFailure($operation);

			self::assertInstanceOf(RuntimeException::class, $blocked);

			self::assertSame('The database connection is marked as lost.', $blocked->getMessage());
		}

		self::assertCount(2, $this->pdo->queries);

		self::assertSame(2, $this->container->connection_creations);

		$replacement = ODB::reconnect();

		self::assertInstanceOf(SqlContractPDO::class, $replacement);

		$replacement->next_rows = [self::databaseRow('Fresh value')];

		self::assertSame('Fresh value', Record::findOne(['id' => 7])?->label);

		self::assertCount(1, $replacement->queries);

		self::assertSame(3, $this->container->connection_creations);
	}

	/**
	 * Provide ORM read operations and possible database
	 * failure stages.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function ormReadFailureProvider(): iterable {
		yield 'select preparation loss' => ['select', 'prepare', true];
		yield 'select execution loss' => ['select', 'execute', true];
		yield 'select fetching loss' => ['select', 'fetch', true];
		yield 'select transaction state loss' => ['select', 'transaction', true];

		yield 'count preparation loss' => ['count', 'prepare', true];
		yield 'count execution loss' => ['count', 'execute', true];
		yield 'count fetching loss' => ['count', 'fetch', true];
		yield 'count transaction state loss' => ['count', 'transaction', true];

		yield 'locking read transaction state loss' => ['locking', 'transaction', true];

		yield 'ordinary select failure' => ['select', 'execute', false];
		yield 'ordinary count failure' => ['count', 'execute', false];
	}

	/**
	 * Verify that ORM reads report connection losses without
	 * retrying operations or invalidating unrelated metadata.
	 */
	#[DataProvider('ormReadFailureProvider')]
	public function testOrmReadConnectionFailure(
		string $operation,
		string $stage,
		bool $connection_lost
	): void {
		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);

		$cache = new ReflectionProperty(OModel::class, 'results_cache');
		$schema_cache = new ReflectionProperty(OModel::class, 'schema_cache');

		$cached_rows = $cache->getValue();
		$cached_schemas = $schema_cache->getValue();

		self::assertCount(1, $cached_rows);
		self::assertCount(1, $this->pdo->queries);

		$failure = new PDOException('Simulated database failure.');

		$failure->errorInfo = $connection_lost
			? ['HY000', 2013, 'Connection lost.']
			: ['42000', 1064, 'Invalid SQL syntax.'];

		match ($stage) {
			'prepare' => ($this->pdo->next_prepare_result = $failure),
			'execute' => ($this->pdo->next_execute_result = $failure),
			'fetch' => $operation === 'count'
				? ($this->pdo->next_fetch_exception = $failure)
				: ($this->pdo->next_fetch_all_exception = $failure),
			'transaction' => ($this->pdo->in_transaction_exception = $failure),
			default => throw new LogicException('Unknown failure stage.')
		};

		try {
			$actual = self::captureFailure(
				static fn(): mixed => match ($operation) {
					'select' => Record::findOne(['id' => 8]),
					'count' => Record::count(),
					'locking' => Record::findOneForUpdate(['id' => 8]),
					default => throw new LogicException('Unknown ORM operation.')
				}
			);
		} finally {
			$this->pdo->in_transaction_exception = null;
		}

		self::assertSame($failure, $actual);

		self::assertSame($connection_lost, $this->container->isConnectionMarkedLost($this->pdo));

		self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

		self::assertSame($cached_schemas, $schema_cache->getValue());

		self::assertSame(1, $this->container->connection_creations);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);

		$expected_queries = $stage === 'transaction' ? 1 : 2;

		self::assertCount($expected_queries, $this->pdo->queries);

		if ($connection_lost) {
			self::assertSame([], $cache->getValue());

			$blocked = self::captureFailure(static fn(): ?Record => Record::findOne(['id' => 7]));

			self::assertInstanceOf(RuntimeException::class, $blocked);

			self::assertSame('The database connection is marked as lost.', $blocked->getMessage());
		} else {
			self::assertSame($cached_rows, $cache->getValue());

			self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);
		}

		self::assertCount($expected_queries, $this->pdo->queries);
		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that a caught ORM read connection loss still
	 * prevents a managed transaction from committing.
	 */
	public function testCaughtOrmReadConnectionLossPreventsCommit(): void {
		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2013, 'Connection lost.'];

		$actual = self::captureFailure(
			fn(): int => ODB::transaction(function (PDO $owner) use ($failure): int {
				self::assertSame($this->pdo, $owner);

				$this->pdo->next_execute_result = $failure;

				$caught = self::captureFailure(static fn(): ?Record => Record::findOne(['id' => 7]));

				self::assertSame($failure, $caught);

				self::assertTrue($this->container->isConnectionMarkedLost($owner));

				// The application deliberately handles the
				// database error and returns normally.
				return 42;
			})
		);

		self::assertInstanceOf(OTransactionException::class, $actual);

		self::assertSame(
			'Managed database transaction is marked rollback-only.',
			$actual->getMessage()
		);

		self::assertSame($failure, $actual->getPrevious());

		self::assertSame(1, $this->pdo->begin_transaction_calls);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(1, $this->pdo->rollback_calls);

		self::assertFalse($this->pdo->inTransaction());

		self::assertCount(1, $this->pdo->queries);
		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Create a persisted record containing database-managed values.
	 *
	 * @return array<string, mixed> Database row.
	 */
	private static function managedDatabaseRow(): array {
		return [
			'id' => 7,
			'quantity' => 2,
			'unit_price' => '2.5000',
			'label' => 'Original value',
			'managed_revision' => 1,
			'managed_at' => '2026-12-23 10:34:12.123456',
			'created_at' => '2026-12-23 10:34:12.123',
			'updated_at' => '2026-12-23 10:34:12.123',
			'deleted_at' => null,
			'virtual_quantity' => 2,
			'stored_amount' => '5.0000',
			'virtual_label' => 'Original value',
			'stored_deleted' => false
		];
	}

	/**
	 * Provide write operations and database failure stages.
	 *
	 * @return iterable<string, array{string, string, bool}>
	 */
	public static function ormWriteFailureProvider(): iterable {
		foreach (['insert', 'update', 'delete', 'soft-delete'] as $operation) {
			foreach (['prepare', 'execute', 'transaction'] as $stage) {
				yield "{$operation}: {$stage}" => [$operation, $stage, true];
			}
		}

		yield 'ordinary insert failure' => ['insert', 'execute', false];
		yield 'ordinary update failure' => ['update', 'execute', false];
	}

	/**
	 * Verify detection of database connection loss during
	 * ORM persistence operations.
	 */
	#[DataProvider('ormWriteFailureProvider')]
	public function testOrmWriteConnectionFailure(
		string $operation,
		string $stage,
		bool $connection_lost
	): void {
		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertSame('Cached value', Record::findOne(['id' => 7])?->label);

		$model = match ($operation) {
			'insert' => Record::create(['label' => 'New value']),
			'soft-delete' => GeneratedRecord::from(self::managedDatabaseRow()),
			default => Record::from(self::databaseRow('Original value'))
		};

		if ($operation === 'update') {
			$model->label = 'Updated value';
		}

		$before = $model->toArray();

		$cache = new ReflectionProperty(OModel::class, 'results_cache');
		$cached_rows = $cache->getValue();

		$is_new = new ReflectionProperty(OModel::class, 'is_new_record');

		self::assertCount(1, $cached_rows);

		$failure = new PDOException('Simulated database failure.');

		$failure->errorInfo = $connection_lost
			? ['HY000', 2013, 'Connection lost.']
			: ['23000', 1062, 'Duplicate key.'];

		match ($stage) {
			'prepare' => ($this->pdo->next_prepare_result = $failure),
			'execute' => ($this->pdo->next_execute_result = $failure),
			'transaction' => ($this->pdo->in_transaction_exception = $failure),
			default => throw new LogicException('Unknown failure stage.')
		};

		try {
			$actual = self::captureFailure(
				static fn(): bool => match ($operation) {
					'delete', 'soft-delete' => $model->delete(),
					default => $model->save()
				}
			);
		} finally {
			$this->pdo->in_transaction_exception = null;
		}

		self::assertSame($failure, $actual);

		self::assertSame($connection_lost, $this->container->isConnectionMarkedLost($this->pdo));

		self::assertSame($this->pdo, $this->container->getConnectionByIndex($this->index)['link']);

		self::assertSame($operation === 'insert', $is_new->getValue($model));

		if ($operation === 'insert') {
			self::assertNull($model->id);
		} else {
			self::assertSame($before, $model->toArray());
		}

		self::assertSame(0, $this->pdo->last_insert_id_calls);

		$expected_queries = $stage === 'transaction' ? 1 : 2;

		self::assertCount($expected_queries, $this->pdo->queries);
		self::assertSame(1, $this->container->connection_creations);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);

		if ($connection_lost) {
			self::assertSame([], $cache->getValue());

			$blocked = self::captureFailure(static fn(): PDO => ODB::getInstance());

			self::assertInstanceOf(RuntimeException::class, $blocked);
		} else {
			self::assertSame($cached_rows, $cache->getValue());
		}

		self::assertCount($expected_queries, $this->pdo->queries);
		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that a connection loss after a successful INSERT
	 * preserves the generated identity failure contract.
	 */
	public function testLostConnectionDuringIdentityRecovery(): void {
		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertNotNull(Record::findOne(['id' => 7]));

		$model = Record::create(['label' => 'New value']);

		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2013, 'Connection lost.'];

		$this->pdo->last_insert_id_exception = $failure;

		$actual = self::captureFailure(static fn(): bool => $model->save());

		self::assertInstanceOf(OInsertIdentityException::class, $actual);
		self::assertSame($failure, $actual->getPrevious());

		self::assertTrue($this->container->isConnectionMarkedLost($this->pdo));

		self::assertNull($model->id);

		$is_new = new ReflectionProperty(OModel::class, 'is_new_record');

		self::assertFalse($is_new->getValue($model));

		$cache = new ReflectionProperty(OModel::class, 'results_cache');

		self::assertSame([], $cache->getValue());

		self::assertCount(2, $this->pdo->queries);
		self::assertSame(1, $this->pdo->last_insert_id_calls);
		self::assertSame(1, $this->container->connection_creations);

		$replacement = ODB::reconnect();

		self::assertInstanceOf(SqlContractPDO::class, $replacement);
		self::assertNotSame($this->pdo, $replacement);

		$blocked_save = self::captureFailure(static fn(): bool => $model->save());

		$blocked_delete = self::captureFailure(static fn(): bool => $model->delete());

		self::assertInstanceOf(LogicException::class, $blocked_save);
		self::assertInstanceOf(LogicException::class, $blocked_delete);

		self::assertSame([], $replacement->queries);
		self::assertSame(2, $this->container->connection_creations);
	}

	/**
	 * Provide managed-field refresh failure scenarios.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function managedRefreshConnectionLossProvider(): iterable {
		foreach (['insert', 'update', 'soft-delete', 'explicit'] as $operation) {
			foreach (['prepare', 'execute'] as $stage) {
				yield "{$operation}: {$stage}" => [$operation, $stage];
			}
		}

		yield 'explicit: fetch' => ['explicit', 'fetch'];
	}

	/**
	 * Verify that managed-field refresh reports connection
	 * losses without changing its existing write contract.
	 */
	#[DataProvider('managedRefreshConnectionLossProvider')]
	public function testManagedRefreshConnectionLoss(string $operation, string $stage): void {
		$model =
			$operation === 'insert'
				? GeneratedRecord::create([
					'quantity' => 2,
					'unit_price' => '2.5000',
					'label' => 'New value'
				])
				: GeneratedRecord::from(self::managedDatabaseRow());

		if ($operation === 'update') {
			$model->label = 'Updated value';
		}

		$before = $model->toArray();

		$this->pdo->next_rows = [self::databaseRow('Cached value')];

		self::assertNotNull(Record::findOne(['id' => 7]));

		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2013, 'Connection lost.'];

		$refresh_index = $operation === 'explicit' ? 1 : 2;

		match ($stage) {
			'prepare' => $this->pdo->setResponseForQuery($refresh_index, [], $failure),
			'execute' => $this->pdo->setResponseForQuery($refresh_index, [], true, $failure),
			'fetch' => ($this->pdo->next_fetch_all_exception = $failure),
			default => throw new LogicException('Unknown failure stage.')
		};

		$actual = self::captureFailure(static function () use ($model, $operation): void {
			match ($operation) {
				'explicit' => $model->refreshDatabaseManagedFields(),
				'soft-delete' => $model->delete(),
				default => $model->save()
			};
		});

		self::assertInstanceOf(ODatabaseManagedRefreshException::class, $actual);

		self::assertSame($failure, $actual->getPrevious());

		self::assertSame($operation !== 'explicit', $actual->wasWriteExecuted());

		self::assertTrue($this->container->isConnectionMarkedLost($this->pdo));

		$cache = new ReflectionProperty(OModel::class, 'results_cache');

		self::assertSame([], $cache->getValue());

		if ($operation === 'explicit') {
			self::assertSame($before, $model->toArray());
		} else {
			$is_new = new ReflectionProperty(OModel::class, 'is_new_record');

			self::assertFalse($is_new->getValue($model));
			self::assertSame(7, $model->id);

			self::assertNull($model->managed_revision);
			self::assertNull($model->managed_at);
			self::assertNull($model->virtual_quantity);
			self::assertNull($model->stored_amount);

			if ($operation === 'soft-delete') {
				self::assertNotNull($model->deleted_at);
			}
		}

		self::assertSame($operation === 'insert' ? 1 : 0, $this->pdo->last_insert_id_calls);

		self::assertCount($refresh_index + 1, $this->pdo->queries);

		self::assertStringStartsWith('SELECT ', $this->pdo->queries[$refresh_index]);

		self::assertSame(1, $this->container->connection_creations);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(0, $this->pdo->rollback_calls);
	}

	/**
	 * Provide persistence failure points inside a managed transaction.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function transactionalWriteLossProvider(): iterable {
		yield 'write execution' => ['execute'];
		yield 'generated identity' => ['identity'];
		yield 'managed field refresh' => ['refresh'];
	}

	/**
	 * Verify that caught persistence failures caused by
	 * connection loss still prevent transaction commit.
	 */
	#[DataProvider('transactionalWriteLossProvider')]
	public function testCaughtOrmWriteConnectionLossPreventsCommit(string $stage): void {
		$model =
			$stage === 'refresh'
				? GeneratedRecord::create([
					'quantity' => 2,
					'unit_price' => '2.5000',
					'label' => 'New value'
				])
				: Record::create(['label' => 'New value']);

		$failure = new PDOException('Simulated connection loss.');

		$failure->errorInfo = ['HY000', 2013, 'Connection lost.'];

		$actual = self::captureFailure(
			fn(): int => ODB::transaction(function (PDO $owner) use ($model, $stage, $failure): int {
				self::assertSame($this->pdo, $owner);

				match ($stage) {
					'execute' => ($this->pdo->next_execute_result = $failure),
					'identity' => ($this->pdo->last_insert_id_exception = $failure),
					'refresh' => $this->pdo->setResponseForQuery(1, [], true, $failure),
					default => throw new LogicException('Unknown failure stage.')
				};

				$caught = self::captureFailure(static fn(): bool => $model->save());

				switch ($stage) {
					case 'execute':
						self::assertSame($failure, $caught);
						break;

					case 'identity':
						self::assertInstanceOf(OInsertIdentityException::class, $caught);

						self::assertSame($failure, $caught->getPrevious());
						break;

					case 'refresh':
						self::assertInstanceOf(ODatabaseManagedRefreshException::class, $caught);

						self::assertTrue($caught->wasWriteExecuted());

						self::assertSame($failure, $caught->getPrevious());
						break;
				}

				self::assertTrue($this->container->isConnectionMarkedLost($owner));

				return 42;
			})
		);

		self::assertInstanceOf(OTransactionException::class, $actual);

		self::assertSame(
			'Managed database transaction is marked rollback-only.',
			$actual->getMessage()
		);

		self::assertSame($failure, $actual->getPrevious());

		self::assertSame(1, $this->pdo->begin_transaction_calls);
		self::assertSame(0, $this->pdo->commit_calls);
		self::assertSame(1, $this->pdo->rollback_calls);

		self::assertFalse($this->pdo->inTransaction());

		self::assertCount($stage === 'refresh' ? 2 : 1, $this->pdo->queries);

		self::assertSame(1, $this->container->connection_creations);
	}
}

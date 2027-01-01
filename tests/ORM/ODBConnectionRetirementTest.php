<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use PDOException;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractFactoryConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;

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
}

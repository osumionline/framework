<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use RuntimeException;
use Exception;
use PDO;
use PDOException;
use WeakReference;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractFactoryConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class ODBTest extends TestCase {
	private TemporaryProject $project;
	private OConfig $config;
	private SqlContractFactoryConnectionContainer $container;
	private bool $had_core;
	private mixed $previous_core;

	/**
	 * Install an isolated framework context.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;

		$this->project = new TemporaryProject();

		$this->config = new OConfig($this->project->getBasePath());

		$this->config->setDB('driver', 'mysql');
		$this->config->setDB('host', 'database.example.invalid');
		$this->config->setDB('user', 'test-user');
		$this->config->setDB('pass', 'test-password');
		$this->config->setDB('name', 'test-database');
		$this->config->setDB('charset', 'utf8mb4');

		$this->container = new SqlContractFactoryConnectionContainer();

		$GLOBALS['core'] = (object) [
			'config' => $this->config,
			'db_container' => $this->container
		];
	}

	/**
	 * Restore the original framework context.
	 */
	protected function tearDown(): void {
		$this->container->closeAllConnections();

		if ($this->had_core) {
			$GLOBALS['core'] = $this->previous_core;
		} else {
			unset($GLOBALS['core']);
		}

		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Retrieve the connection configured in the supplied container.
	 *
	 * @return array{index: string, link: \PDO}
	 */
	private function getConfiguredConnection(
		SqlContractFactoryConnectionContainer $container
	): array {
		return $container->getConnection(
			$this->config->getDB('driver'),
			$this->config->getDB('host'),
			$this->config->getDB('user'),
			$this->config->getDB('pass'),
			$this->config->getDB('name'),
			$this->config->getDB('charset')
		);
	}

	/**
	 * Verify that different ODB objects share the same default PDO.
	 */
	public function testDefaultConnectionIsShared(): void {
		$first = new ODB();
		$second = new ODB();

		self::assertNotSame($first, $second);
		self::assertNotNull($first->link);

		self::assertSame($first->link, $second->link);
		self::assertSame($first->link, ODB::getInstance());

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that repeated connection acquisition preserves
	 * an active transaction and the original PDO.
	 */
	public function testRepeatedConnectPreservesActiveTransaction(): void {
		$odb = new ODB();

		$pdo = ODB::getInstance();

		self::assertSame($pdo, $odb->link);
		self::assertTrue($pdo->beginTransaction());

		try {
			self::assertTrue($odb->connect());
			self::assertSame($pdo, $odb->link);
			self::assertTrue($pdo->inTransaction());

			self::assertSame(1, $this->container->connection_creations);
		} finally {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	/**
	 * Verify that a missing registration does not cause
	 * reconnection or transaction finalization.
	 */
	public function testRemovedConnectionIsRejected(): void {
		$odb = new ODB();

		$connection = $this->getConfiguredConnection($this->container);

		$pdo = $connection['link'];

		self::assertTrue($pdo->beginTransaction());

		try {
			self::assertTrue($this->container->closeConnection($connection['index']));

			$this->expectException(RuntimeException::class);

			$this->expectExceptionMessage('The existing database connection is no longer registered');

			$odb->connect();
		} finally {
			self::assertSame($pdo, $odb->link);
			self::assertTrue($pdo->inTransaction());

			self::assertSame(1, $this->container->connection_creations);

			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	/**
	 * Verify that an identical index cannot silently replace
	 * the original PDO.
	 */
	public function testReplacementConnectionIsRejected(): void {
		$odb = new ODB();

		$first = $this->getConfiguredConnection($this->container);

		$pdo = $first['link'];

		self::assertTrue($pdo->beginTransaction());

		try {
			self::assertTrue($this->container->closeConnection($first['index']));

			$second = $this->getConfiguredConnection($this->container);

			self::assertSame($first['index'], $second['index']);
			self::assertNotSame($pdo, $second['link']);

			$this->expectException(RuntimeException::class);

			$this->expectExceptionMessage('The existing database connection has been replaced.');

			$odb->connect();
		} finally {
			self::assertSame($pdo, $odb->link);
			self::assertTrue($pdo->inTransaction());

			self::assertSame(2, $this->container->connection_creations);

			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	/**
	 * Verify that changing the active container cannot
	 * silently switch an existing ODB instance to another PDO.
	 */
	public function testChangingContainerIsRejected(): void {
		$odb = new ODB();

		$pdo = ODB::getInstance();

		$secondary_container = new SqlContractFactoryConnectionContainer();

		$secondary = $this->getConfiguredConnection($secondary_container);

		self::assertNotSame($pdo, $secondary['link']);

		self::assertTrue($pdo->beginTransaction());

		try {
			$GLOBALS['core']->db_container = $secondary_container;

			$this->expectException(RuntimeException::class);

			$this->expectExceptionMessage('The existing database connection has been replaced.');

			$odb->connect();
		} finally {
			$GLOBALS['core']->db_container = $this->container;

			$secondary_container->closeAllConnections();

			self::assertSame($pdo, $odb->link);
			self::assertTrue($pdo->inTransaction());

			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	/**
	 * Verify that a missing database container is reported
	 * explicitly instead of causing an invalid method call.
	 */
	public function testMissingContainerIsRejected(): void {
		$GLOBALS['core']->db_container = null;

		$this->expectException(RuntimeException::class);

		$this->expectExceptionMessage('Database connection container is unavailable.');

		ODB::getInstance();
	}

	/**
	 * Provide invalid connection contexts for existing ODB instances.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function invalidQueryContexts(): array {
		return [
			'removed connection' => [
				'removed',
				'The existing database connection is no longer registered'
			],
			'replaced connection' => ['replaced', 'The existing database connection has been replaced.'],
			'changed container' => ['container', 'The existing database connection has been replaced.'],
			'missing container' => ['missing', 'Database connection container is unavailable.'],
			'changed public link' => ['link', 'The existing database connection has been replaced.']
		];
	}

	/**
	 * Verify that invalid connection contexts are rejected
	 * before preparing SQL or creating another connection.
	 */
	#[DataProvider('invalidQueryContexts')]
	public function testQueryRejectsInvalidConnectionContext(
		string $change,
		string $expected_message
	): void {
		$odb = new ODB();

		$connection = $this->getConfiguredConnection($this->container);

		$pdo = $connection['link'];

		self::assertInstanceOf(SqlContractPDO::class, $pdo);
		self::assertSame($pdo, $odb->link);

		$pdo->next_rows = [['value' => 41]];

		self::assertTrue($odb->query('SELECT 41'));
		self::assertSame([['value' => 41]], $odb->all());

		$secondary_container = new SqlContractFactoryConnectionContainer();

		$replacement = null;

		try {
			switch ($change) {
				case 'removed':
					self::assertTrue($this->container->closeConnection($connection['index']));
					break;

				case 'replaced':
					self::assertTrue($this->container->closeConnection($connection['index']));

					$replacement_connection = $this->getConfiguredConnection($this->container);

					self::assertSame($connection['index'], $replacement_connection['index']);

					$replacement = $replacement_connection['link'];
					break;

				case 'container':
					$replacement_connection = $this->getConfiguredConnection($secondary_container);

					$replacement = $replacement_connection['link'];

					$GLOBALS['core']->db_container = $secondary_container;
					break;

				case 'missing':
					$GLOBALS['core']->db_container = null;
					break;

				case 'link':
					$replacement_connection = $this->getConfiguredConnection($secondary_container);

					$replacement = $replacement_connection['link'];

					$odb->link = $replacement;
					break;

				default:
					self::fail('Unknown connection context change.');
			}

			if ($replacement !== null) {
				self::assertInstanceOf(SqlContractPDO::class, $replacement);

				self::assertNotSame($pdo, $replacement);
			}

			$primary_creations = $this->container->connection_creations;

			$secondary_creations = $secondary_container->connection_creations;

			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage($expected_message);

			try {
				$odb->query('SELECT 42');
			} finally {
				self::assertSame(['SELECT 41'], $pdo->queries);

				self::assertSame([], $odb->all());
				self::assertSame(0, $odb->count());
				self::assertNull($odb->next());

				if ($replacement !== null) {
					self::assertSame([], $replacement->queries);
				}

				self::assertSame($primary_creations, $this->container->connection_creations);

				self::assertSame($secondary_creations, $secondary_container->connection_creations);
			}
		} finally {
			$GLOBALS['core']->db_container = $this->container;

			$secondary_container->closeAllConnections();
		}
	}

	/**
	 * Verify that repeated queries reuse the registered PDO,
	 * including during an externally owned transaction.
	 */
	public function testRepeatedQueriesPreserveRegisteredConnection(): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);
		self::assertSame($pdo, $odb->link);

		$pdo->next_rows = [['value' => 42]];

		self::assertTrue($odb->query('SELECT 42 AS value'));
		self::assertSame([['value' => 42]], $odb->all());

		self::assertTrue($pdo->beginTransaction());

		try {
			$pdo->next_rows = [['value' => 43]];

			self::assertTrue($odb->query('SELECT 43 AS value'));
			self::assertSame([['value' => 43]], $odb->all());

			self::assertSame($pdo, $odb->link);
			self::assertTrue($pdo->inTransaction());

			self::assertSame(['SELECT 42 AS value', 'SELECT 43 AS value'], $pdo->queries);

			self::assertSame(1, $this->container->connection_creations);
		} finally {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
	}

	/**
	 * Verify that connection failures preserve the original
	 * PDO exception without retrying the connection attempt.
	 */
	public function testConnectionFailurePreservesPdoException(): void {
		$original = new PDOException('Synthetic connection failure.');

		$original->errorInfo = ['HY000', 2002, 'Synthetic connection failure.'];

		$this->container->next_connection_exception = $original;

		try {
			ODB::getInstance();

			self::fail('Expected database connection failure.');
		} catch (Exception $failure) {
			self::assertSame(Exception::class, $failure::class);

			self::assertSame('Connection failed: Synthetic connection failure.', $failure->getMessage());

			self::assertSame(0, $failure->getCode());

			self::assertSame($original, $failure->getPrevious());
		}

		self::assertSame(1, $this->container->connection_creations);

		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		self::assertSame(2, $this->container->connection_creations);

		self::assertSame($pdo, ODB::getInstance());

		self::assertSame(2, $this->container->connection_creations);
	}

	/**
	 * Provide synthetic PDO failures at different query stages.
	 *
	 * @return array<string, array{string, string, int}>
	 */
	public static function queryPdoFailures(): array {
		return [
			'connection lost during prepare' => ['prepare', 'HY000', 2006],
			'connection lost during execute' => ['execute', 'HY000', 2013],
			'connection lost during fetch' => ['fetch', 'HY000', 2013],
			'duplicate key during execute' => ['execute', '23000', 1062],
			'connection lost during cursor release' => ['close', 'HY000', 2013]
		];
	}

	/**
	 * Verify that PDO exceptions from all query stages retain
	 * their original identity and diagnostic information,
	 * discard previous results and release available cursors.
	 */
	#[DataProvider('queryPdoFailures')]
	public function testQueryFailurePreservesPdoException(
		string $stage,
		string $sql_state,
		int $driver_code
	): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$pdo->next_rows = [['value' => 41]];

		self::assertTrue($odb->query('SELECT 41'));
		self::assertSame([['value' => 41]], $odb->all());

		$original = new PDOException('Synthetic query failure.');

		$original->errorInfo = [$sql_state, $driver_code, 'Synthetic query failure.'];

		$pdo->next_rows = [['value' => 42]];

		switch ($stage) {
			case 'prepare':
				$pdo->next_prepare_result = $original;
				break;

			case 'execute':
				$pdo->next_execute_result = $original;
				break;

			case 'fetch':
				$pdo->next_fetch_all_exception = $original;
				break;

			case 'close':
				$pdo->next_close_cursor_result = $original;
				break;

			default:
				self::fail('Unknown query failure stage.');
		}

		try {
			$odb->query('SELECT 42');

			self::fail('Expected database query failure.');
		} catch (Exception $failure) {
			self::assertSame(Exception::class, $failure::class);

			self::assertSame('Query error: Synthetic query failure.', $failure->getMessage());

			self::assertSame(0, $failure->getCode());

			$previous = $failure->getPrevious();

			self::assertInstanceOf(PDOException::class, $previous);

			self::assertSame($original, $previous);

			self::assertSame(
				[$sql_state, $driver_code, 'Synthetic query failure.'],
				$previous->errorInfo
			);
		}

		self::assertSame(['SELECT 41', 'SELECT 42'], $pdo->queries);

		self::assertSame([], $odb->all());
		self::assertSame(0, $odb->count());
		self::assertNull($odb->next());

		self::assertSame($stage === 'prepare' ? 1 : 2, count($pdo->statements));

		foreach ($pdo->statements as $statement) {
			self::assertSame(1, $statement->close_cursor_calls);
		}

		self::assertSame($pdo, $odb->link);

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that a wrapped PDO query failure triggers
	 * managed transaction rollback and preserves its cause.
	 */
	public function testManagedTransactionPreservesQueryFailure(): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$original = new PDOException('Synthetic query failure.');

		$original->errorInfo = ['HY000', 2013, 'Synthetic query failure.'];

		$pdo->next_execute_result = $original;

		try {
			ODB::transaction(static function (PDO $connection) use ($odb, $pdo): void {
				self::assertSame($pdo, $connection);

				$odb->query('SELECT 42');
			});

			self::fail('Expected managed transaction failure.');
		} catch (Exception $failure) {
			self::assertSame('Query error: Synthetic query failure.', $failure->getMessage());

			self::assertSame($original, $failure->getPrevious());
		}

		self::assertSame(1, $pdo->begin_transaction_calls);
		self::assertSame(0, $pdo->commit_calls);
		self::assertSame(1, $pdo->rollback_calls);

		self::assertFalse($pdo->inTransaction());

		self::assertSame(['SELECT 42'], $pdo->queries);

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that completed statements are not retained by ODB
	 * and that results can be explicitly discarded.
	 */
	public function testQueryReleasesStatementAndResults(): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$pdo->next_rows = [['value' => 42], ['value' => 43]];

		self::assertTrue($odb->query('SELECT value FROM test_records'));

		self::assertSame(2, $odb->count());
		self::assertSame(['value' => 42], $odb->next());

		self::assertCount(1, $pdo->statements);

		self::assertSame(1, $pdo->statements[0]->close_cursor_calls);

		$statement_reference = WeakReference::create($pdo->statements[0]);

		$pdo->statements = [];

		self::assertNull($statement_reference->get());

		self::assertSame(['value' => 43], $odb->next());
		self::assertNull($odb->next());

		$odb->clearResults();

		self::assertSame([], $odb->all());
		self::assertSame(0, $odb->count());
		self::assertNull($odb->next());

		$odb->clearResults();

		$pdo->next_rows = [['value' => 44]];

		self::assertTrue($odb->query('SELECT 44'));

		self::assertSame(1, $odb->count());
		self::assertSame(['value' => 44], $odb->next());

		self::assertSame($pdo, $odb->link);

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Provide unsuccessful PDO operations without exceptions.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function unsuccessfulQueryStages(): array {
		return [
			'prepare returns false' => ['prepare', 'Query error: Statement preparation failed.'],
			'execute returns false' => ['execute', 'Query error: Statement execution failed.'],
			'closeCursor returns false' => ['close', 'Query error: Cursor release failed.']
		];
	}

	/**
	 * Verify that unsuccessful PDO return values cannot be
	 * reported as successful queries or publish result rows.
	 */
	#[DataProvider('unsuccessfulQueryStages')]
	public function testUnsuccessfulQueryIsRejected(string $stage, string $expected_message): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$pdo->next_rows = [['value' => 41]];

		self::assertTrue($odb->query('SELECT 41'));

		$pdo->next_rows = [['value' => 42]];

		switch ($stage) {
			case 'prepare':
				$pdo->next_prepare_result = false;
				break;

			case 'execute':
				$pdo->next_execute_result = false;
				break;

			case 'close':
				$pdo->next_close_cursor_result = false;
				break;

			default:
				self::fail('Unknown query failure stage.');
		}

		try {
			$odb->query('SELECT 42');

			self::fail('Expected unsuccessful query to be rejected.');
		} catch (Exception $failure) {
			self::assertSame($expected_message, $failure->getMessage());
		}

		self::assertSame([], $odb->all());
		self::assertSame(0, $odb->count());
		self::assertNull($odb->next());

		self::assertSame(['SELECT 41', 'SELECT 42'], $pdo->queries);

		if ($stage === 'prepare') {
			self::assertCount(1, $pdo->statements);
		} else {
			self::assertCount(2, $pdo->statements);

			$statement = $pdo->statements[1];

			self::assertSame(1, $statement->execute_calls);
			self::assertSame(1, $statement->close_cursor_calls);

			self::assertSame($stage === 'execute' ? 0 : 1, $statement->fetch_all_calls);
		}

		self::assertSame(1, $this->container->connection_creations);
	}

	/**
	 * Verify that a secondary cursor release failure does not
	 * replace the original query failure.
	 */
	public function testCursorReleaseFailurePreservesOriginalError(): void {
		$odb = new ODB();
		$pdo = ODB::getInstance();

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$original = new PDOException('Original execution failure.');

		$cleanup_failure = new PDOException('Cursor release failure.');

		$pdo->next_execute_result = $original;
		$pdo->next_close_cursor_result = $cleanup_failure;

		try {
			$odb->query('SELECT 42');

			self::fail('Expected database query failure.');
		} catch (Exception $failure) {
			self::assertSame('Query error: Original execution failure.', $failure->getMessage());

			self::assertSame($original, $failure->getPrevious());
		}

		self::assertSame([], $odb->all());
		self::assertSame(0, $odb->count());
		self::assertNull($odb->next());

		self::assertCount(1, $pdo->statements);

		self::assertSame(1, $pdo->statements[0]->close_cursor_calls);

		self::assertSame(['SELECT 42'], $pdo->queries);

		self::assertSame(1, $this->container->connection_creations);
	}
}

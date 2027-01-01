<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use RuntimeException;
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
				self::assertSame([], $pdo->queries);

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
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractFactoryConnectionContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ODBContainerTest extends TestCase {
	/**
	 * @var list<string>
	 */
	private const array PARAMETERS = [
		'mysql',
		'database.example.invalid',
		'test-user',
		'test-password',
		'test-database',
		'utf8mb4'
	];

	/**
	 * Verify that identical configurations reuse the same PDO.
	 */
	public function testIdenticalConfigurationsReuseConnection(): void {
		$container = new SqlContractFactoryConnectionContainer();

		$first = $container->getConnection(...self::PARAMETERS);
		$second = $container->getConnection(...self::PARAMETERS);

		self::assertSame($first['index'], $second['index']);
		self::assertSame($first['link'], $second['link']);
		self::assertSame(1, $container->connection_creations);

		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first['index']);
	}

	/**
	 * Provide changes to every connection identity parameter.
	 *
	 * @return array<string, array{int, string}>
	 */
	public static function changedParameters(): array {
		return [
			'driver' => [0, 'pgsql'],
			'host' => [1, 'other.example.invalid'],
			'user' => [2, 'other-user'],
			'password' => [3, 'other-password'],
			'database' => [4, 'other-database'],
			'charset' => [5, 'utf8']
		];
	}

	/**
	 * Verify that every configuration parameter contributes
	 * to connection identity.
	 */
	#[DataProvider('changedParameters')]
	public function testDifferentConfigurationsUseIndependentConnections(
		int $position,
		string $value
	): void {
		$container = new SqlContractFactoryConnectionContainer();

		$parameters = self::PARAMETERS;
		$parameters[$position] = $value;

		$first = $container->getConnection(...self::PARAMETERS);
		$second = $container->getConnection(...$parameters);

		self::assertNotSame($first['index'], $second['index']);
		self::assertNotSame($first['link'], $second['link']);
		self::assertSame(2, $container->connection_creations);

		self::assertSame($first, $container->getConnectionByIndex($first['index']));

		self::assertSame($second, $container->getConnectionByIndex($second['index']));
	}

	/**
	 * Verify that connection registries are independent.
	 */
	public function testDifferentContainersUseIndependentConnections(): void {
		$first_container = new SqlContractFactoryConnectionContainer();
		$second_container = new SqlContractFactoryConnectionContainer();

		$first = $first_container->getConnection(...self::PARAMETERS);
		$second = $second_container->getConnection(...self::PARAMETERS);

		self::assertSame($first['index'], $second['index']);
		self::assertNotSame($first['link'], $second['link']);

		self::assertSame(1, $first_container->connection_creations);
		self::assertSame(1, $second_container->connection_creations);
	}

	/**
	 * Verify that indexed lookup never creates a connection.
	 */
	public function testLookupDoesNotCreateConnections(): void {
		$container = new SqlContractFactoryConnectionContainer();

		self::assertNull($container->getConnectionByIndex('unknown-index'));

		self::assertSame(0, $container->connection_creations);

		$connection = $container->getConnection(...self::PARAMETERS);

		self::assertSame($connection, $container->getConnectionByIndex($connection['index']));

		self::assertSame(1, $container->connection_creations);
	}

	/**
	 * Verify that removing a registration does not make
	 * indexed lookup recreate it.
	 */
	public function testRemovedConnectionIsNotAutomaticallyRecreated(): void {
		$container = new SqlContractFactoryConnectionContainer();

		$first = $container->getConnection(...self::PARAMETERS);

		self::assertTrue($container->closeConnection($first['index']));

		self::assertNull($container->getConnectionByIndex($first['index']));

		self::assertFalse($container->closeConnection($first['index']));

		self::assertSame(1, $container->connection_creations);

		$second = $container->getConnection(...self::PARAMETERS);

		self::assertSame($first['index'], $second['index']);
		self::assertNotSame($first['link'], $second['link']);
		self::assertSame(2, $container->connection_creations);
	}

	/**
	 * Verify that closing all registered connections removes
	 * every index without creating replacement connections.
	 */
	public function testCloseAllRemovesAllRegisteredConnections(): void {
		$container = new SqlContractFactoryConnectionContainer();

		$parameters = self::PARAMETERS;
		$parameters[4] = 'other-database';

		$first = $container->getConnection(...self::PARAMETERS);
		$second = $container->getConnection(...$parameters);

		$container->closeAllConnections();

		self::assertNull($container->getConnectionByIndex($first['index']));

		self::assertNull($container->getConnectionByIndex($second['index']));

		self::assertSame(2, $container->connection_creations);
	}

	public function testFindConnectionDoesNotCreateConnections(): void {
		$container = new SqlContractFactoryConnectionContainer();

		self::assertNull($container->findConnection(...self::PARAMETERS));

		self::assertSame(0, $container->connection_creations);

		$connection = $container->getConnection(...self::PARAMETERS);

		self::assertSame($connection, $container->findConnection(...self::PARAMETERS));

		self::assertSame(1, $container->connection_creations);

		self::assertTrue($container->closeConnection($connection['index']));

		self::assertNull($container->findConnection(...self::PARAMETERS));

		self::assertSame(1, $container->connection_creations);
	}

	#[DataProvider('changedParameters')]
	public function testFindConnectionUsesCompleteConnectionIdentity(
		int $position,
		string $value
	): void {
		$container = new SqlContractFactoryConnectionContainer();

		$parameters = self::PARAMETERS;
		$parameters[$position] = $value;

		$connection = $container->getConnection(...self::PARAMETERS);

		self::assertNull($container->findConnection(...$parameters));

		self::assertSame($connection, $container->findConnection(...self::PARAMETERS));

		self::assertSame(1, $container->connection_creations);
	}

	public function testHealthCheckDoesNotCreateConnections(): void {
		$container = new SqlContractFactoryConnectionContainer();

		self::assertFalse($container->checkConnection('unknown-index'));

		self::assertSame(0, $container->connection_creations);

		$connection = $container->getConnection(...self::PARAMETERS);

		self::assertTrue($container->closeConnection($connection['index']));

		self::assertFalse($container->checkConnection($connection['index']));

		self::assertSame(1, $container->connection_creations);
	}

	/**
	 * @return array<string, array{int|string}>
	 */
	public static function healthCheckValues(): array {
		return [
			'integer' => [1],
			'string' => ['1']
		];
	}

	#[DataProvider('healthCheckValues')]
	public function testSuccessfulHealthCheckPreservesConnection(int|string $value): void {
		$container = new SqlContractFactoryConnectionContainer();

		$connection = $container->getConnection(...self::PARAMETERS);

		$pdo = $connection['link'];

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$pdo->next_rows = [['ofw_connection_health' => $value]];

		self::assertTrue($container->checkConnection($connection['index']));

		self::assertSame(['SELECT 1 AS ofw_connection_health'], $pdo->queries);

		self::assertCount(1, $pdo->statements);

		$statement = $pdo->statements[0];

		self::assertSame(1, $statement->execute_calls);
		self::assertSame(1, $statement->fetch_all_calls);
		self::assertSame(1, $statement->close_cursor_calls);

		self::assertSame($connection, $container->getConnectionByIndex($connection['index']));

		self::assertSame(1, $container->connection_creations);
		self::assertSame(0, $pdo->begin_transaction_calls);
		self::assertSame(0, $pdo->commit_calls);
		self::assertSame(0, $pdo->rollback_calls);
	}

	public function testHealthCheckRejectsActiveTransaction(): void {
		$container = new SqlContractFactoryConnectionContainer();

		$connection = $container->getConnection(...self::PARAMETERS);

		$pdo = $connection['link'];

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		self::assertTrue($pdo->beginTransaction());

		try {
			try {
				$container->checkConnection($connection['index']);

				self::fail('Health check should reject an active transaction.');
			} catch (\LogicException $exception) {
				self::assertSame(
					'Cannot check connection health during an active transaction.',
					$exception->getMessage()
				);
			}

			self::assertTrue($pdo->inTransaction());
			self::assertSame([], $pdo->queries);

			self::assertSame(0, $pdo->commit_calls);
			self::assertSame(0, $pdo->rollback_calls);

			self::assertSame($connection, $container->getConnectionByIndex($connection['index']));

			self::assertSame(1, $container->connection_creations);
		} finally {
			$pdo->rollBack();
		}
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function healthCheckExceptionStages(): array {
		return [
			'prepare' => ['prepare', false],
			'execute' => ['execute', false],
			'fetch' => ['fetch', false],
			'close cursor' => ['close', false],
			'execute and cleanup' => ['execute', true]
		];
	}

	#[DataProvider('healthCheckExceptionStages')]
	public function testHealthCheckPreservesOriginalException(
		string $stage,
		bool $cleanup_fails
	): void {
		$container = new SqlContractFactoryConnectionContainer();

		$connection = $container->getConnection(...self::PARAMETERS);

		$pdo = $connection['link'];

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$failure = new \PDOException('Simulated database operation failure.');

		$pdo->next_rows = [['ofw_connection_health' => 1]];

		switch ($stage) {
			case 'prepare':
				$pdo->next_prepare_result = $failure;
				break;

			case 'execute':
				$pdo->next_execute_result = $failure;
				break;

			case 'fetch':
				$pdo->next_fetch_all_exception = $failure;
				break;

			case 'close':
				$pdo->next_close_cursor_result = $failure;
				break;
		}

		if ($cleanup_fails) {
			$pdo->next_close_cursor_result = new \PDOException('Simulated secondary cleanup failure.');
		}

		try {
			$container->checkConnection($connection['index']);

			self::fail('Health check should propagate the failure.');
		} catch (\PDOException $exception) {
			self::assertSame($failure, $exception);
		}

		self::assertSame($connection, $container->getConnectionByIndex($connection['index']));

		self::assertSame(1, $container->connection_creations);
		self::assertCount(1, $pdo->queries);

		if ($stage === 'prepare') {
			self::assertCount(0, $pdo->statements);
		} else {
			self::assertCount(1, $pdo->statements);
			self::assertSame(1, $pdo->statements[0]->close_cursor_calls);
		}
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function unsuccessfulHealthChecks(): array {
		return [
			'prepare false' => ['prepare', 'Connection health check preparation failed.'],
			'execute false' => ['execute', 'Connection health check execution failed.'],
			'close cursor false' => ['close', 'Connection health check cursor release failed.'],
			'empty result' => ['empty', 'Unexpected connection health check result.'],
			'invalid result' => ['invalid', 'Unexpected connection health check result.']
		];
	}

	#[DataProvider('unsuccessfulHealthChecks')]
	public function testUnsuccessfulHealthCheckPreservesConnection(
		string $stage,
		string $expected_message
	): void {
		$container = new SqlContractFactoryConnectionContainer();

		$connection = $container->getConnection(...self::PARAMETERS);

		$pdo = $connection['link'];

		self::assertInstanceOf(SqlContractPDO::class, $pdo);

		$pdo->next_rows = [['ofw_connection_health' => 1]];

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

			case 'empty':
				$pdo->next_rows = [];
				break;

			case 'invalid':
				$pdo->next_rows = [['ofw_connection_health' => 0]];
				break;
		}

		try {
			$container->checkConnection($connection['index']);

			self::fail('Health check should fail.');
		} catch (\RuntimeException $exception) {
			self::assertSame($expected_message, $exception->getMessage());
		}

		self::assertSame($connection, $container->getConnectionByIndex($connection['index']));

		self::assertSame(1, $container->connection_creations);
		self::assertCount(1, $pdo->queries);

		if ($stage === 'prepare') {
			self::assertCount(0, $pdo->statements);
		} else {
			self::assertCount(1, $pdo->statements);

			self::assertSame(1, $pdo->statements[0]->close_cursor_calls);
		}
	}
}

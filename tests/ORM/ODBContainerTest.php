<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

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
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use PDO;
use PDOException;
use Exception;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\Core\OConfig;

class ODB {
	private string $driver = 'mysql';
	private ?string $host = null;
	private ?string $user = null;
	private ?string $pass = null;
	private ?string $name = null;
	private ?string $charset = 'UTF8';
	private ?string $connection_index = null;
	public ?PDO $link = null;
	/**
	 * @var array<int, array<string, mixed>>
	 */
	private array $result = [];
	private int $result_index = 0;

	/**
	 * ODB constructor. If no parameters are present, gets connection data from $core
	 *
	 * @param string $user Database username
	 *
	 * @param string $pass Database password
	 *
	 * @param string $host Database hostname
	 *
	 * @param string $name Database name
	 */
	public function __construct(
		string $user = '',
		string $pass = '',
		string $host = '',
		string $name = ''
	) {
		global $core;

		OTransaction::assertContext();

		if (empty($user) || empty($pass) || empty($host) || empty($name)) {
			$this->driver = $core->config->getDB('driver');
			$this->host = $core->config->getDB('host');
			$this->user = $core->config->getDB('user');
			$this->pass = $core->config->getDB('pass');
			$this->name = $core->config->getDB('name');
			$this->charset = $core->config->getDB('charset');
		} else {
			$this->host = $host;
			$this->user = $user;
			$this->pass = $pass;
			$this->name = $name;
		}

		$this->connect();
	}

	/**
	 * Retrieve the default database connection.
	 *
	 * Within a managed transaction, always return its verified
	 * owner connection without establishing a new connection.
	 *
	 * @return PDO Database link.
	 */
	public static function getInstance(): PDO {
		return self::getInstanceContext()['link'];
	}

	/**
	 * Retrieve the default database connection and its
	 * registration context.
	 *
	 * The returned context identifies the exact connection
	 * used by an ORM operation, allowing failures to be
	 * reported without resolving the connection again.
	 *
	 * @internal
	 *
	 * @return array{
	 *     container: ODBContainer,
	 *     driver: string,
	 *     index: string,
	 *     link: PDO
	 * } Active connection context.
	 */
	public static function getInstanceContext(): array {
		$managed = OTransaction::getManagedConnection();

		$container = self::getActiveContainer();

		if ($managed !== null) {
			return [
				'container' => $container,
				'driver' => $GLOBALS['core']->config->getDB('driver'),
				'index' => $managed['index'],
				'link' => $managed['link']
			];
		}

		$odb = new ODB();

		if ($odb->link !== null && $odb->connection_index !== null) {
			return [
				'container' => $container,
				'driver' => $odb->driver,
				'index' => $odb->connection_index,
				'link' => $odb->link
			];
		}

		throw new Exception('Database connection could not be established.');
	}

	/**
	 * Check the health of the current default database connection.
	 *
	 * Recognized connection failures are registered without
	 * removing or replacing the existing connection.
	 *
	 * @return bool True if operational, false if not registered.
	 *
	 * @throws \LogicException If a transaction prevents the check.
	 * @throws \RuntimeException If the framework context or
	 *                           connection is unavailable.
	 * @throws PDOException If a database operation fails.
	 */
	public static function checkConnection(): bool {
		self::assertConnectionMaintenanceAllowed();

		$container = self::getActiveContainer();

		$settings = self::getDefaultConnectionSettings();

		$connection = $container->findConnection(...$settings);

		if ($connection === null) {
			return false;
		}

		try {
			return $container->checkConnection($connection['index']);
		} catch (PDOException $failure) {
			$container->reportConnectionFailure(
				$settings[0],
				$connection['index'],
				$connection['link'],
				$failure
			);

			throw $failure;
		}
	}

	/**
	 * Explicitly establish a new default database connection.
	 *
	 * An existing connection is safely retired before the
	 * replacement is established.
	 *
	 * This operation is independent of the automatic
	 * reconnection policy.
	 *
	 * No previous SQL operations are retried and existing
	 * ODB instances are not rebound to the new connection.
	 *
	 * @return PDO Newly established database connection.
	 *
	 * @throws \LogicException If a transaction prevents reconnection.
	 * @throws \RuntimeException If the context is invalid or
	 *                           the existing connection cannot
	 *                           be retired.
	 * @throws Exception If the replacement cannot be established.
	 */
	public static function reconnect(): PDO {
		self::assertConnectionMaintenanceAllowed();

		$container = self::getActiveContainer();

		$settings = self::getDefaultConnectionSettings();

		$connection = $container->findConnection(...$settings);

		if (
			$connection !== null &&
			!$container->retireConnection($connection['index'], $connection['link'])
		) {
			throw new \RuntimeException('The existing database connection could not be retired.');
		}

		try {
			$replacement = $container->getConnection(...$settings);

			$container->assertConnectionUsable($replacement['link']);

			return $replacement['link'];
		} catch (PDOException $failure) {
			throw new Exception('Connection failed: ' . $failure->getMessage(), 0, $failure);
		}
	}

	/**
	 * Determine whether the default database connection has
	 * an active transaction.
	 *
	 * @return bool Whether a transaction is active.
	 */
	public static function inTransaction(): bool {
		return self::getInstance()->inTransaction();
	}

	/**
	 * Execute a callback within a transaction using the
	 * default database connection.
	 *
	 * Nested calls participate in the same managed transaction.
	 * Only the outermost call commits or rolls back its changes.
	 *
	 * @template T
	 *
	 * @param callable(PDO): T $callback Transaction callback.
	 *
	 * @return T Callback result.
	 *
	 * @throws \LogicException If an external transaction is active or
	 *                        a nested call uses a different connection.
	 * @throws OTransactionException If transaction coordination fails.
	 * @throws \Throwable If the callback fails.
	 */
	public static function transaction(callable $callback): mixed {
		$managed = OTransaction::getManagedConnection();

		if ($managed !== null) {
			return OTransaction::run($managed['link'], $managed['index'], $callback);
		}

		$odb = new ODB();

		if ($odb->link === null || $odb->connection_index === null) {
			throw new Exception('Database connection could not be established.');
		}

		return OTransaction::run($odb->link, $odb->connection_index, $callback);
	}

	/**
	 * Prevent connection maintenance during a managed
	 * transaction scope.
	 *
	 * @return void
	 *
	 * @throws \LogicException If a managed transaction
	 *                         scope exists.
	 */
	private static function assertConnectionMaintenanceAllowed(): void {
		if (!OTransaction::hasManagedScope()) {
			return;
		}

		OTransaction::assertContext();

		throw new \LogicException(
			'Database connection maintenance is not permitted during a managed transaction.'
		);
	}

	/**
	 * Retrieve the configuration identifying the default
	 * database connection.
	 *
	 * @return array{string, string, string, string, string, string}
	 *         Driver, host, user, password, database and charset.
	 *
	 * @throws \RuntimeException If the framework configuration
	 *                           is unavailable.
	 */
	private static function getDefaultConnectionSettings(): array {
		$config = $GLOBALS['core']->config ?? null;

		if (!($config instanceof OConfig)) {
			throw new \RuntimeException('Framework database configuration is unavailable.');
		}

		return [
			$config->getDB('driver'),
			$config->getDB('host'),
			$config->getDB('user'),
			$config->getDB('pass'),
			$config->getDB('name'),
			$config->getDB('charset')
		];
	}

	/**
	 * Retrieve the active database connection container.
	 *
	 * @return ODBContainer Active connection container.
	 *
	 * @throws \RuntimeException If the connection container is unavailable.
	 */
	private static function getActiveContainer(): ODBContainer {
		global $core;

		$container = $core->db_container ?? null;

		if (!($container instanceof ODBContainer)) {
			throw new \RuntimeException('Database connection container is unavailable.');
		}

		return $container;
	}

	/**
	 * Verify that the originally acquired PDO remains
	 * registered and is available for ordinary operations.
	 *
	 * This method never creates or replaces a connection.
	 *
	 * @param ODBContainer $container Active connection container.
	 *
	 * @return array{index: string, link: PDO} Verified connection.
	 *
	 * @throws \RuntimeException If the connection is unavailable,
	 *                           unregistered, replaced or lost.
	 */
	private function assertRegisteredConnection(ODBContainer $container): array {
		if ($this->connection_index === null) {
			throw new \RuntimeException('No database connection has been acquired.');
		}

		$connection = $container->getConnectionByIndex($this->connection_index);

		if ($connection === null) {
			throw new \RuntimeException(
				'The existing database connection is no longer registered in the active container.'
			);
		}

		if ($connection['link'] !== $this->link) {
			throw new \RuntimeException('The existing database connection has been replaced.');
		}

		$container->assertConnectionUsable($connection['link']);

		return $connection;
	}

	/**
	 * Acquire the configured database connection or retrieve the
	 * previously acquired connection from the active container.
	 *
	 * An existing ODB instance must not silently switch to another
	 * PDO connection, even if its connection index is identical.
	 *
	 * @return bool Whether the connection is available.
	 *
	 * @throws \RuntimeException If the connection container or the
	 *                           previously acquired connection is unavailable.
	 * @throws Exception If a new connection cannot be established.
	 */
	public function connect(): bool {
		$managed = OTransaction::getManagedConnection([
			$this->driver,
			$this->host,
			$this->user,
			$this->pass,
			$this->name,
			$this->charset
		]);

		if ($managed !== null) {
			if ($this->connection_index !== null) {
				OTransaction::assertConnection($this->link, $this->connection_index);

				return true;
			}

			$this->connection_index = $managed['index'];
			$this->link = $managed['link'];

			return true;
		}

		$container = self::getActiveContainer();

		if ($this->connection_index !== null) {
			$this->assertRegisteredConnection($container);

			return true;
		}

		try {
			$connection = $container->getConnection(
				$this->driver,
				$this->host,
				$this->user,
				$this->pass,
				$this->name,
				$this->charset
			);

			$container->assertConnectionUsable($connection['link']);

			$this->connection_index = $connection['index'];
			$this->link = $connection['link'];
		} catch (PDOException $e) {
			throw new Exception('Connection failed: ' . $e->getMessage(), 0, $e);
		}

		return true;
	}

	/**
	 * Discard previously retrieved query results.
	 *
	 * This does not close the database connection, modify any
	 * transaction or invalidate the ORM result cache.
	 *
	 * @return void
	 */
	public function clearResults(): void {
		$this->result = [];
		$this->result_index = 0;
	}

	/**
	 * Run a SQL command against the database.
	 *
	 * Previous results are discarded before starting the operation.
	 * New results are published only after successful execution,
	 * retrieval and cursor release.
	 *
	 * Recognized connection failures are registered without
	 * retrying the failed operation.
	 *
	 * @param string $sql SQL command to execute.
	 * @param array<array-key, mixed> $params Parameters bound to the SQL command.
	 *
	 * @return bool True when the operation completes successfully.
	 *
	 * @throws Exception If the query cannot be completed.
	 */
	public function query(string $sql, array $params = []): bool {
		$this->clearResults();

		OTransaction::assertConnection($this->link, $this->connection_index);

		$container = self::getActiveContainer();

		$connection = $this->assertRegisteredConnection($container);

		$pdo = $connection['link'];
		$index = $connection['index'];

		try {
			$stmt = $pdo->prepare($sql);

			if ($stmt === false) {
				throw new Exception('Query error: Statement preparation failed.');
			}

			try {
				if (!$stmt->execute($params)) {
					throw new Exception('Query error: Statement execution failed.');
				}

				$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			} catch (\Throwable $failure) {
				$container->reportConnectionFailure($this->driver, $index, $pdo, $failure);

				try {
					$stmt->closeCursor();
				} catch (\Throwable $cleanup_failure) {
					$container->reportConnectionFailure($this->driver, $index, $pdo, $cleanup_failure);

					// Preserve the original query failure.
				}

				throw $failure;
			}

			if (!$stmt->closeCursor()) {
				throw new Exception('Query error: Cursor release failed.');
			}

			$this->result = $rows;

			return true;
		} catch (PDOException $failure) {
			$container->reportConnectionFailure($this->driver, $index, $pdo, $failure);

			throw new Exception('Query error: ' . $failure->getMessage(), 0, $failure);
		}
	}

	/**
	 * Method to obtain the number of results
	 *
	 * @return int Number of results
	 */
	public function count(): int {
		return count($this->result);
	}

	/**
	 * Get the next result row.
	 *
	 * @return array<string, mixed>|null Next result row or null when exhausted.
	 */
	public function next(): ?array {
		if ($this->result_index < count($this->result)) {
			return $this->result[$this->result_index++];
		}
		return null;
	}

	/**
	 * Get all result rows.
	 *
	 * @return array<int, array<string, mixed>> Result rows.
	 */
	public function all(): array {
		return $this->result;
	}

	/**
	 * Return database information safe for debugging.
	 *
	 * @return array Database information with sensitive values hidden.
	 */
	public function __debugInfo(): array {
		$info = get_object_vars($this);

		if (isset($info['pass'])) {
			$info['pass'] = '[HIDDEN]';
		}

		if (isset($info['connection_index'])) {
			$info['connection_index'] = '[HIDDEN]';
		}

		return $info;
	}
}

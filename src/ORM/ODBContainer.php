<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use PDO;
use PDOException;
use Throwable;
use WeakMap;

/**
 * ODBContainer - Class to store all the opened connections to the databases and methods to create new connections or close existing ones
 */
class ODBContainer {
	private array $connections = [];

	/**
	 * Database connections with a confirmed connection loss.
	 *
	 * Weak keys prevent retired connections from being
	 * retained solely by their failure markers.
	 *
	 * @var WeakMap<PDO, true>|null
	 */
	private ?WeakMap $lost_connections = null;

	/**
	 * Get a previously established connection or create a new one and store it.
	 *
	 * @param string $driver Driver used to connect to the database (eg mysql, postgresql, sqlite...).
	 * @param string $host Host name where the database is.
	 * @param string $user Username to connect to the database.
	 * @param string $pass Password to connect to the database.
	 * @param string $name Name of the database to connect to.
	 * @param string $charset Charset used in the database connection.
	 *
	 * @return array{index: string, link: PDO} Connection data.
	 */
	public function getConnection(
		string $driver,
		string $host,
		string $user,
		string $pass,
		string $name,
		string $charset
	): array {
		$index = $this->getConnectionIndex($driver, $host, $user, $pass, $name, $charset);

		if (!array_key_exists($index, $this->connections)) {
			$conn = $this->createConnection(
				$driver . ':host=' . $host . ';dbname=' . $name . ';charset=' . $charset,
				$user,
				$pass
			);

			$this->connections[$index] = $conn;
		}

		$link = $this->connections[$index];

		$this->assertConnectionUsable($link);

		return [
			'index' => $index,
			'link' => $link
		];
	}

	/**
	 * Create a physical PDO connection.
	 *
	 * @param string $dsn PDO data source name.
	 * @param string $user Database username.
	 * @param string $pass Database password.
	 *
	 * @return PDO Established database connection.
	 */
	protected function createConnection(string $dsn, string $user, string $pass): PDO {
		return new PDO($dsn, $user, $pass, [
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_STRINGIFY_FETCHES => false
		]);
	}

	/**
	 * Retrieve an existing connection without creating a new one.
	 *
	 * @param string $index Opaque connection index.
	 *
	 * @return array{index: string, link: PDO}|null Registered connection or null.
	 */
	public function getConnectionByIndex(string $index): ?array {
		$link = $this->connections[$index] ?? null;

		if ($link === null) {
			return null;
		}

		return [
			'index' => $index,
			'link' => $link
		];
	}

	/**
	 * Find an existing connection using its configuration.
	 *
	 * This method never establishes a new database connection.
	 *
	 * @param string $driver Database driver.
	 * @param string $host Database hostname.
	 * @param string $user Database username.
	 * @param string $pass Database password.
	 * @param string $name Database name.
	 * @param string $charset Database connection charset.
	 *
	 * @return array{index: string, link: PDO}|null Registered connection.
	 */
	public function findConnection(
		string $driver,
		string $host,
		string $user,
		string $pass,
		string $name,
		string $charset
	): ?array {
		$index = $this->getConnectionIndex($driver, $host, $user, $pass, $name, $charset);

		return $this->getConnectionByIndex($index);
	}

	/**
	 * Check whether an existing database connection is operational.
	 *
	 * This method never creates, replaces or removes a connection.
	 * Database exceptions are propagated without modification.
	 *
	 * @param string $index Opaque connection index.
	 *
	 * @return bool True if operational, false if not registered.
	 *
	 * @throws \LogicException If a transaction is active.
	 * @throws \RuntimeException If the health check cannot complete.
	 * @throws \PDOException If a database operation fails.
	 */
	public function checkConnection(string $index): bool {
		$connection = $this->getConnectionByIndex($index);

		if ($connection === null) {
			return false;
		}

		$pdo = $connection['link'];

		$this->assertConnectionUsable($pdo);

		if ($pdo->inTransaction()) {
			throw new \LogicException('Cannot check connection health during an active transaction.');
		}

		$stmt = $pdo->prepare('SELECT 1 AS ofw_connection_health');

		if ($stmt === false) {
			throw new \RuntimeException('Connection health check preparation failed.');
		}

		try {
			if (!$stmt->execute()) {
				throw new \RuntimeException('Connection health check execution failed.');
			}

			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (\Throwable $failure) {
			try {
				$stmt->closeCursor();
			} catch (\Throwable) {
				// Preserve the original health check failure.
			}

			throw $failure;
		}

		if (!$stmt->closeCursor()) {
			throw new \RuntimeException('Connection health check cursor release failed.');
		}

		if (
			count($rows) !== 1 ||
			!in_array($rows[0]['ofw_connection_health'] ?? null, [1, '1'], true)
		) {
			throw new \RuntimeException('Unexpected connection health check result.');
		}

		return true;
	}

	/**
	 * Determine whether a PDO operation reports the loss
	 * of an existing database connection.
	 *
	 * Only explicitly recognized SQLSTATE and driver-specific
	 * error codes are considered connection loss.
	 *
	 * A negative result does not guarantee that the connection
	 * is still operational.
	 *
	 * This method does not inspect exception messages, modify
	 * connections, recover transactions or retry operations.
	 *
	 * @internal
	 *
	 * @param string $driver PDO driver name.
	 * @param PDOException $failure Original database exception.
	 *
	 * @return bool Whether a recognized connection loss occurred.
	 */
	public static function isConnectionLost(string $driver, PDOException $failure): bool {
		$sqlstate = $failure->errorInfo[0] ?? $failure->getCode();

		if (in_array($sqlstate, ['08003', '08006'], true)) {
			return true;
		}

		if ($driver !== 'mysql') {
			return false;
		}

		$native_code = $failure->errorInfo[1] ?? null;

		if (!is_int($native_code) && !is_string($native_code)) {
			return false;
		}

		return match ($sqlstate) {
			'HY000', '08S01' => in_array((string) $native_code, ['2006', '2013', '2055'], true),
			'70100' => (string) $native_code === '1927',
			default => false
		};
	}

	/**
	 * Register a recognized loss of a currently registered
	 * database connection.
	 *
	 * Reporting a failure does not remove the connection,
	 * establish a replacement or finalize a transaction.
	 *
	 * @internal
	 *
	 * @param string $driver PDO driver name.
	 * @param string $index Opaque connection index.
	 * @param PDO $expected Connection that experienced the failure.
	 * @param Throwable $failure Original operation failure.
	 *
	 * @return bool Whether a connection loss was registered.
	 */
	public function reportConnectionFailure(
		string $driver,
		string $index,
		PDO $expected,
		Throwable $failure
	): bool {
		if (!($failure instanceof PDOException) || !self::isConnectionLost($driver, $failure)) {
			return false;
		}

		$connection = $this->getConnectionByIndex($index);

		if ($connection === null || $connection['link'] !== $expected) {
			return false;
		}

		$this->lost_connections ??= new WeakMap();

		$this->lost_connections[$expected] = true;

		OModel::invalidateResultsCacheForConnection($expected);

		OTransaction::markConnectionLost($expected, $failure);

		return true;
	}

	/**
	 * Determine whether a PDO has been marked as lost.
	 *
	 * This method does not perform database operations.
	 *
	 * @internal
	 *
	 * @param PDO $pdo Database connection.
	 *
	 * @return bool Whether a connection loss was registered.
	 */
	public function isConnectionMarkedLost(PDO $pdo): bool {
		return $this->lost_connections !== null && isset($this->lost_connections[$pdo]);
	}

	/**
	 * Reject ordinary operations on a known lost connection.
	 *
	 * @internal
	 *
	 * @param PDO $pdo Database connection.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the connection is marked as lost.
	 */
	public function assertConnectionUsable(PDO $pdo): void {
		if ($this->isConnectionMarkedLost($pdo)) {
			throw new \RuntimeException('The database connection is marked as lost.');
		}
	}

	/**
	 * Generate an opaque and deterministic index for a database connection.
	 *
	 * @param string $driver Driver used to connect to the database.
	 * @param string $host Host name where the database is located.
	 * @param string $user Username used to connect to the database.
	 * @param string $pass Password used to connect to the database.
	 * @param string $name Database name.
	 * @param string $charset Database connection charset.
	 *
	 * @return string Hashed connection index.
	 */
	private function getConnectionIndex(
		string $driver,
		string $host,
		string $user,
		string $pass,
		string $name,
		string $charset
	): string {
		$values = [$driver, $host, $user, $pass, $name, $charset];

		$index_source = '';

		foreach ($values as $value) {
			$index_source .= strlen($value) . ':' . $value . ';';
		}

		return hash('sha256', $index_source);
	}

	/**
	 * Retire a specific registered database connection.
	 *
	 * The expected PDO identity must match the current
	 * registration. Active transactions and connections
	 * owned by a managed transaction cannot be retired.
	 *
	 * This method does not establish a replacement connection,
	 * retry SQL operations or finalize transactions.
	 *
	 * @param string $index Opaque connection index.
	 * @param PDO $expected Expected registered connection.
	 *
	 * @return bool Whether the connection was retired.
	 *
	 * @throws \LogicException If the connection belongs to an
	 *                         active or managed transaction.
	 * @throws \PDOException If the transaction state cannot
	 *                       be determined.
	 */
	public function retireConnection(string $index, PDO $expected): bool {
		$connection = $this->getConnectionByIndex($index);

		if ($connection === null || $connection['link'] !== $expected) {
			return false;
		}

		if (OTransaction::ownsConnection($expected)) {
			throw new \LogicException('Cannot retire a managed transaction connection.');
		}

		if ($expected->inTransaction()) {
			throw new \LogicException('Cannot retire a connection with an active transaction.');
		}

		$connection = $this->getConnectionByIndex($index);

		if ($connection === null || $connection['link'] !== $expected) {
			return false;
		}

		if (!$this->closeConnection($index)) {
			return false;
		}

		OModel::invalidateResultsCacheForConnection($expected);

		return true;
	}

	/**
	 * Close a connection to the database
	 *
	 * @param string $index Hashed index of the connection
	 *
	 * @return bool Returns connection was closed or not
	 */
	public function closeConnection(string $index): bool {
		if (array_key_exists($index, $this->connections)) {
			$this->connections[$index] = null;
			unset($this->connections[$index]);
			return true;
		}

		return false;
	}

	/**
	 * Close all stored connections to the databases
	 *
	 * @return void
	 */
	public function closeAllConnections(): void {
		foreach ($this->connections as $index => $link) {
			$this->connections[$index] = null;
			unset($this->connections[$index]);
		}
	}
}

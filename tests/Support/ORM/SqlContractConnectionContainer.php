<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use Osumi\OsumiFramework\ORM\ODBContainer;

/**
 * Inject the same SQL-spy PDO instance through OFW's existing ODBContainer.
 */
final class SqlContractConnectionContainer extends ODBContainer {
	public int $connection_requests = 0;
	private bool $registered = false;

	/**
	 * Create a container for the supplied spy connection.
	 *
	 * @param SqlContractPDO $connection SQL-spy connection.
	 */
	public function __construct(private SqlContractPDO $connection) {
	}

	/**
	 * Provide the existing spy connection regardless of test credentials.
	 *
	 * @param string $driver PDO driver.
	 * @param string $host Database hostname.
	 * @param string $user Database username.
	 * @param string $pass Database password.
	 * @param string $name Database name.
	 * @param string $charset Connection charset.
	 *
	 * @return array{index: string, link: PDO} Connection record.
	 */
	public function getConnection(
		string $driver,
		string $host,
		string $user,
		string $pass,
		string $name,
		string $charset
	): array {
		$this->connection_requests++;
		$this->registered = true;

		return ['index' => 'sql-spy', 'link' => $this->connection];
	}

	/**
	 * Retrieve the registered spy connection without creating it.
	 *
	 * @param string $index Connection index.
	 * @return array{index: string, link: PDO}|null Registered connection.
	 */
	public function getConnectionByIndex(string $index): ?array {
		if (!$this->registered || $index !== 'sql-spy') {
			return null;
		}

		return [
			'index' => 'sql-spy',
			'link' => $this->connection
		];
	}

	/**
	 * Remove the registered spy connection.
	 *
	 * @param string $index Connection index.
	 * @return bool Whether a connection was removed.
	 */
	public function closeConnection(string $index): bool {
		if (!$this->registered || $index !== 'sql-spy') {
			return false;
		}

		$this->registered = false;

		return true;
	}

	/**
	 * Remove all registered spy connections.
	 *
	 * @return void
	 */
	public function closeAllConnections(): void {
		$this->registered = false;
	}
}

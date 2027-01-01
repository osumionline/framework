<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use PDOException;
use Osumi\OsumiFramework\ORM\ODBContainer;

/**
 * Exercise the real connection registry without opening native
 * database connections.
 */
final class SqlContractFactoryConnectionContainer extends ODBContainer {
	public int $connection_creations = 0;

	public ?PDOException $next_connection_exception = null;

	/**
	 * Create an independent SQL-spy connection.
	 *
	 * @param string $dsn PDO data source name.
	 * @param string $user Database username.
	 * @param string $pass Database password.
	 *
	 * @return PDO Detached spy connection.
	 *
	 * @throws PDOException If a connection failure is configured.
	 */
	protected function createConnection(string $dsn, string $user, string $pass): PDO {
		$this->connection_creations++;

		if ($this->next_connection_exception !== null) {
			$exception = $this->next_connection_exception;

			$this->next_connection_exception = null;

			throw $exception;
		}

		return new SqlContractPDO();
	}
}

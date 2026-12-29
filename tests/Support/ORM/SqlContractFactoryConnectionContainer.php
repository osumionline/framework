<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use Osumi\OsumiFramework\ORM\ODBContainer;

/**
 * Exercise the real connection registry without opening native
 * database connections.
 */
final class SqlContractFactoryConnectionContainer extends ODBContainer {
	public int $connection_creations = 0;

	/**
	 * Create an independent SQL-spy connection.
	 *
	 * @param string $dsn PDO data source name.
	 * @param string $user Database username.
	 * @param string $pass Database password.
	 *
	 * @return PDO Detached spy connection.
	 */
	protected function createConnection(string $dsn, string $user, string $pass): PDO {
		$this->connection_creations++;

		return new SqlContractPDO();
	}
}

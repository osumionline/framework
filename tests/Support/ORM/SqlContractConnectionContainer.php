<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use Osumi\OsumiFramework\ORM\ODBContainer;

/**
 * Inject the same SQL-spy PDO instance through OFW's existing ODBContainer.
 */
final class SqlContractConnectionContainer extends ODBContainer {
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
        return ['index' => 'sql-spy', 'link' => $this->connection];
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use PDOStatement;

/**
 * PDO spy that records SQL and binds without opening a network connection.
 */
final class SqlContractPDO extends PDO {
    /** @var list<string> */
    public array $queries = [];

    /** @var list<SqlContractStatement> */
    public array $statements = [];

    public bool $next_execute_result = true;

    /** @var list<array<string, mixed>> */
    public array $next_rows = [];

    /**
     * Do not connect to a real database.
     *
     * @return void
     */
    public function __construct() {
    }

    /**
     * Record SQL and return a detached statement.
     *
     * @param string $query SQL query.
     * @param array<mixed> $options Driver-specific statement options.
     *
     * @return PDOStatement Detached spy statement.
     */
    public function prepare(
        string $query,
        array $options = []
    ): PDOStatement|false {
        $statement = new SqlContractStatement(
            $this->next_execute_result,
            $this->next_rows
        );

        $this->next_execute_result = true;
        $this->next_rows = [];

        $this->queries[] = $query;
        $this->statements[] = $statement;

        return $statement;
    }

    /**
     * Simulate a generated auto-increment primary key.
     *
     * @param string|null $name Sequence name, if any.
     *
     * @return string Generated primary key.
     */
    public function lastInsertId(?string $name = null): string|false {
        return '7';
    }

    /**
     * Return the last SQL statement that was prepared.
     *
     * @return string SQL text, or empty string when no statement was prepared.
     */
    public function lastSql(): string {
        return $this->queries[array_key_last($this->queries)] ?? '';
    }
}

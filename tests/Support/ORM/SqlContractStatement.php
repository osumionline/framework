<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support\ORM;

use PDO;
use PDOStatement;

/**
 * A PDOStatement that captures bindings without accessing a database.
 */
final class SqlContractStatement extends PDOStatement {
    /** @var array<string, mixed> */
    public array $bound = [];
    
    /** @var array<string, int> */
    public array $bound_types = [];

    /**
     * Construct a detached PDO statement for SQL inspection.
     *
     * @param bool $execute_result Simulated execution result.
     * @param list<array<string, mixed>> $rows Simulated database rows.
     */
    public function __construct(
        private bool $execute_result = true,
        private array $rows = []
    ) {
    }


    /**
     * Capture a bound parameter and accept it.
     *
     * @param string|int $param Named or positional placeholder.
     * @param mixed $value Bound value.
     * @param int $type PDO parameter type.
     *
     * @return bool Whether the binding was accepted.
     */
    public function bindValue(
        string|int $param,
        mixed $value,
        int $type = PDO::PARAM_STR
    ): bool {
        $this->bound[(string) $param] = $value;
        $this->bound_types[(string) $param] = $type;
        return true;
    }

    /**
     * Simulate statement execution.
     *
     * @param array<mixed>|null $params Execution parameters, if any.
     *
     * @return bool Configured execution result.
     */
    public function execute(?array $params = null): bool {
        return $this->execute_result;
    }

    /**
     * Return the configured synthetic database rows.
     *
     * @param int $mode Fetch mode.
     * @param mixed ...$args Additional fetch options.
     *
     * @return array<array-key, mixed> Configured result set.
     */
    public function fetchAll(
        int $mode = PDO::FETCH_DEFAULT,
        mixed ...$args
    ): array {
        return $this->rows;
    }

    /**
     * Return a deterministic COUNT result.
     *
     * @param int $mode Fetch mode.
     * @param int $orientation Fetch direction.
     * @param int $offset Fetch offset.
     *
     * @return array<string, int> Count result.
     */
    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $orientation = PDO::FETCH_ORI_NEXT,
        int $offset = 0
    ): mixed {
        return ['num' => 0];
    }
}

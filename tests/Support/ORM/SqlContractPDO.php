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

	public bool|\PDOException $next_execute_result = true;

	/** @var list<array<string, mixed>> */
	public array $next_rows = [];

	private bool $transaction_active = false;

	public int $begin_transaction_calls = 0;
	public ?\PDOException $in_transaction_exception = null;
	public int $commit_calls = 0;
	public int $rollback_calls = 0;

	public bool|\Throwable $begin_transaction_result = true;
	public bool|\Throwable $commit_result = true;
	public bool|\Throwable $rollback_result = true;

	public bool|\PDOException $next_prepare_result = true;

	public ?\PDOException $next_fetch_all_exception = null;

	public ?\PDOException $next_fetch_exception = null;

	public bool|\PDOException $next_close_cursor_result = true;

	public string|false $last_insert_id_result = '7';

	public ?\PDOException $last_insert_id_exception = null;

	public int $last_insert_id_calls = 0;

	/**
	 * @var array<int, array{
	 *     rows: list<array<string, mixed>>,
	 *     prepare_result: bool|\PDOException,
	 *     execute_result: bool|\PDOException
	 * }>
	 */
	private array $query_responses = [];

	/**
	 * Do not connect to a real database.
	 *
	 * @return void
	 */
	public function __construct() {}

	/**
	 * Configure a response for a specific future query.
	 *
	 * Query indexes are zero-based and correspond to the queries array.
	 * Scheduled responses take precedence over the next-query configuration.
	 *
	 * @param int $query_index Future query index.
	 * @param list<array<string, mixed>> $rows Simulated result rows.
	 * @param bool|\PDOException $prepare_result Simulated preparation result.
	 * @param bool|\PDOException $execute_result Simulated execution result.
	 *
	 * @return void
	 *
	 * @throws \LogicException If the query already has a response or was executed.
	 */
	public function setResponseForQuery(
		int $query_index,
		array $rows = [],
		bool|\PDOException $prepare_result = true,
		bool|\PDOException $execute_result = true
	): void {
		if (
			$query_index < count($this->queries) ||
			array_key_exists($query_index, $this->query_responses)
		) {
			throw new \LogicException("Cannot configure a response for query index {$query_index}.");
		}

		$this->query_responses[$query_index] = [
			'rows' => $rows,
			'prepare_result' => $prepare_result,
			'execute_result' => $execute_result
		];
	}

	/**
	 * Record SQL and return a detached statement.
	 *
	 * @param string $query SQL query.
	 * @param array<mixed> $options Driver-specific statement options.
	 *
	 * @return PDOStatement|false Detached spy statement or failure.
	 * @throws \PDOException If a preparation failure is configured.
	 */
	public function prepare(string $query, array $options = []): PDOStatement|false {
		$query_index = count($this->queries);

		$this->queries[] = $query;

		if (array_key_exists($query_index, $this->query_responses)) {
			$response = $this->query_responses[$query_index];

			unset($this->query_responses[$query_index]);

			$this->next_rows = $response['rows'];
			$this->next_prepare_result = $response['prepare_result'];
			$this->next_execute_result = $response['execute_result'];
		}

		$prepare_result = $this->next_prepare_result;
		$execute_result = $this->next_execute_result;
		$rows = $this->next_rows;
		$fetch_all_exception = $this->next_fetch_all_exception;
		$fetch_exception = $this->next_fetch_exception;
		$close_cursor_result = $this->next_close_cursor_result;

		$this->next_prepare_result = true;
		$this->next_execute_result = true;
		$this->next_rows = [];
		$this->next_fetch_all_exception = null;
		$this->next_fetch_exception = null;
		$this->next_close_cursor_result = true;

		if ($prepare_result instanceof \PDOException) {
			throw $prepare_result;
		}

		if (!$prepare_result) {
			return false;
		}

		$statement = new SqlContractStatement(
			$execute_result,
			$rows,
			$fetch_all_exception,
			$close_cursor_result,
			$fetch_exception
		);

		$this->statements[] = $statement;

		return $statement;
	}

	/**
	 * Simulate recovery of a generated auto-increment primary key.
	 *
	 * @param string|null $name Sequence name, if any.
	 *
	 * @return string|false Configured identity recovery result.
	 *
	 * @throws \PDOException If identity recovery is configured to fail
	 *                       with a database exception.
	 */
	public function lastInsertId(?string $name = null): string|false {
		$this->last_insert_id_calls++;

		if ($this->last_insert_id_exception !== null) {
			throw $this->last_insert_id_exception;
		}

		return $this->last_insert_id_result;
	}

	/**
	 * Return the last SQL statement that was prepared.
	 *
	 * @return string SQL text, or empty string when no statement was prepared.
	 */
	public function lastSql(): string {
		return $this->queries[array_key_last($this->queries)] ?? '';
	}

	/**
	 * Simulate the beginning of a database transaction.
	 *
	 * @return bool Whether the transaction was started.
	 *
	 * @throws \Throwable If the operation is invalid or configured to fail.
	 */
	public function beginTransaction(): bool {
		$this->begin_transaction_calls++;

		if ($this->transaction_active) {
			throw new \PDOException('A transaction is already active.');
		}

		if ($this->begin_transaction_result instanceof \Throwable) {
			throw $this->begin_transaction_result;
		}

		if (!$this->begin_transaction_result) {
			return false;
		}

		$this->transaction_active = true;

		return true;
	}

	/**
	 * Simulate committing an active transaction.
	 *
	 * @return bool Whether the transaction was committed.
	 *
	 * @throws \Throwable If the operation is invalid or configured to fail.
	 */
	public function commit(): bool {
		$this->commit_calls++;

		if (!$this->transaction_active) {
			throw new \PDOException('No active transaction.');
		}

		if ($this->commit_result instanceof \Throwable) {
			throw $this->commit_result;
		}

		if (!$this->commit_result) {
			return false;
		}

		$this->transaction_active = false;

		return true;
	}

	/**
	 * Simulate rolling back an active transaction.
	 *
	 * @return bool Whether the transaction was rolled back.
	 *
	 * @throws \Throwable If the operation is invalid or configured to fail.
	 */
	public function rollBack(): bool {
		$this->rollback_calls++;

		if (!$this->transaction_active) {
			throw new \PDOException('No active transaction.');
		}

		if ($this->rollback_result instanceof \Throwable) {
			throw $this->rollback_result;
		}

		if (!$this->rollback_result) {
			return false;
		}

		$this->transaction_active = false;

		return true;
	}

	/**
	 * Report the simulated transaction state.
	 *
	 * @return bool Whether a transaction is active.
	 *
	 * @throws \PDOException If transaction state verification
	 *                       is configured to fail.
	 */
	public function inTransaction(): bool {
		if ($this->in_transaction_exception !== null) {
			throw $this->in_transaction_exception;
		}

		return $this->transaction_active;
	}
}

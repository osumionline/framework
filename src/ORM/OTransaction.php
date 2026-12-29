<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use LogicException;
use PDO;
use RuntimeException;
use Throwable;
use Osumi\OsumiFramework\Exceptions\OTransactionException;

/**
 * Coordinate the lifecycle of framework-managed database
 * transactions.
 *
 * @internal
 */
final class OTransaction {
	/**
	 * PDO connection owned by the outermost managed transaction.
	 */
	private static ?PDO $owner_connection = null;

	/**
	 * First failure that marked the managed transaction as rollback-only.
	 */
	private static ?Throwable $rollback_reason = null;

	/**
	 * Execute a callback within a managed database transaction.
	 *
	 * Nested calls on the same connection participate in the
	 * outermost transaction without independently committing
	 * or rolling back its changes.
	 *
	 * The callback must not manually finalize the transaction
	 * or replace its database connection.
	 *
	 * @template T
	 *
	 * @param PDO $pdo Transaction connection.
	 * @param callable(PDO): T $callback Transaction callback.
	 *
	 * @return T Callback result.
	 *
	 * @throws LogicException If an external transaction is active or
	 *                        a nested call uses a different connection.
	 * @throws OTransactionException If transaction coordination fails.
	 * @throws Throwable If the callback fails.
	 */
	public static function run(
		PDO $pdo,
		callable $callback
	): mixed {
		if (self::$owner_connection !== null) {
			return self::participate($pdo, $callback);
		}

		if ($pdo->inTransaction()) {
			throw new LogicException(
				'Cannot start a managed transaction while a transaction is already active.'
			);
		}

		OModel::invalidateResultsCache();

		try {
			self::begin($pdo);

			self::$owner_connection = $pdo;
			self::$rollback_reason = null;

			$result = $callback($pdo);

			self::assertNotRollbackOnly();

			self::commit($pdo);

			return $result;
		} catch (Throwable $failure) {
			self::rollBackAfterFailure($pdo, $failure);

			throw $failure;
		} finally {
			self::$owner_connection = null;
			self::$rollback_reason = null;

			OModel::invalidateResultsCache();
		}
	}

	/**
	 * Participate in an existing framework-managed transaction.
	 *
	 * Nested callbacks never finalize the physical transaction.
	 * Any failure marks the outermost transaction as rollback-only.
	 *
	 * @template T
	 *
	 * @param PDO $pdo Requested transaction connection.
	 * @param callable(PDO): T $callback Nested transaction callback.
	 *
	 * @return T Callback result.
	 *
	 * @throws LogicException If the requested connection differs
	 *                        from the transaction owner.
	 * @throws OTransactionException If the transaction is no longer
	 *                               active or is marked rollback-only.
	 * @throws Throwable If the callback fails.
	 */
	private static function participate(
		PDO $pdo,
		callable $callback
	): mixed {
		try {
			if ($pdo !== self::$owner_connection) {
				throw new LogicException(
					'A nested managed transaction cannot use a different database connection.'
				);
			}

			self::assertNotRollbackOnly();

			if (!$pdo->inTransaction()) {
				throw new OTransactionException(
					'Managed database transaction ended before nested callback.'
				);
			}

			$result = $callback($pdo);

			if (!$pdo->inTransaction()) {
				throw new OTransactionException(
					'Managed database transaction ended during nested callback.'
				);
			}

			self::assertNotRollbackOnly();

			return $result;
		} catch (Throwable $failure) {
			self::$rollback_reason ??= $failure;

			throw $failure;
		}
	}

	/**
	 * Reject further managed transaction participation or commit
	 * after a nested transaction has failed.
	 *
	 * @return void
	 *
	 * @throws OTransactionException If the transaction is rollback-only.
	 */
	private static function assertNotRollbackOnly(): void {
		if (self::$rollback_reason !== null) {
			throw new OTransactionException(
				'Managed database transaction is marked rollback-only.',
				self::$rollback_reason
			);
		}
	}

	/**
	 * Start a transaction and verify that it is active.
	 *
	 * @param PDO $pdo Transaction connection.
	 *
	 * @return void
	 *
	 * @throws OTransactionException If the transaction cannot be started.
	 */
	private static function begin(PDO $pdo): void {
		try {
			$started = $pdo->beginTransaction();
			$active = $pdo->inTransaction();
		} catch (Throwable $exception) {
			throw new OTransactionException(
				'Database transaction could not be started or verified.',
				$exception
			);
		}

		if (!$started || !$active) {
			throw new OTransactionException('Database transaction could not be started or verified.');
		}
	}

	/**
	 * Commit the transaction and verify its completion.
	 *
	 * @param PDO $pdo Transaction connection.
	 *
	 * @return void
	 *
	 * @throws OTransactionException If the transaction cannot be committed.
	 */
	private static function commit(PDO $pdo): void {
		try {
			$active = $pdo->inTransaction();
		} catch (Throwable $exception) {
			throw new OTransactionException(
				'Database transaction state could not be verified before commit.',
				$exception
			);
		}

		if (!$active) {
			throw new OTransactionException('Managed database transaction ended before commit.');
		}

		try {
			$committed = $pdo->commit();
			$active = $pdo->inTransaction();
		} catch (Throwable $exception) {
			throw new OTransactionException(
				'Database transaction commit failed or could not be verified.',
				$exception
			);
		}

		if (!$committed || $active) {
			throw new OTransactionException(
				'Database transaction commit failed or could not be verified.'
			);
		}
	}

	/**
	 * Attempt to roll back an active transaction after a failure.
	 *
	 * If cleanup also fails, preserve both the original failure
	 * and the additional rollback failure.
	 *
	 * @param PDO $pdo Transaction connection.
	 * @param Throwable $failure Original transaction failure.
	 *
	 * @return void
	 *
	 * @throws OTransactionException If rollback fails or cannot be verified.
	 */
	private static function rollBackAfterFailure(PDO $pdo, Throwable $failure): void {
		try {
			if (!$pdo->inTransaction()) {
				return;
			}

			if (!$pdo->rollBack() || $pdo->inTransaction()) {
				throw new RuntimeException(
					'Database transaction rollback failed or could not be verified.'
				);
			}
		} catch (Throwable $rollback_failure) {
			throw new OTransactionException(
				'Database transaction failed and rollback could not be completed or verified.',
				$failure,
				$rollback_failure
			);
		}
	}
}

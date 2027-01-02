<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\Core\OConfig;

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
	 * Framework context owned by the outermost managed transaction.
	 *
	 * @var array{
	 *     core: object,
	 *     config: OConfig,
	 *     container: ODBContainer,
	 *     index: string,
	 *     settings: list<string>
	 * }|null
	 */
	private static ?array $owner_context = null;

	/**
	 * Execute a callback within a managed database transaction.
	 *
	 * Nested calls on the same connection participate in the
	 * outermost transaction without independently committing
	 * or rolling back its changes.
	 *
	 * The callback must not manually finalize the transaction
	 * or modify its database connection context.
	 *
	 * @template T
	 *
	 * @param PDO $pdo Transaction connection.
	 * @param string $index Registered connection index.
	 * @param callable(PDO): T $callback Transaction callback.
	 *
	 * @return T Callback result.
	 *
	 * @throws LogicException If the transaction context is invalid.
	 * @throws OTransactionException If transaction coordination fails.
	 * @throws Throwable If the callback fails.
	 */
	public static function run(PDO $pdo, string $index, callable $callback): mixed {
		if (self::$owner_connection !== null) {
			return self::participate($pdo, $index, $callback);
		}

		if ($pdo->inTransaction()) {
			throw new LogicException(
				'Cannot start a managed transaction while a transaction is already active.'
			);
		}

		OModel::invalidateResultsCache();

		self::captureContext($pdo, $index);

		try {
			self::begin($pdo);

			self::$owner_connection = $pdo;
			self::$rollback_reason = null;

			$result = $callback($pdo);

			self::assertNotRollbackOnly();
			self::assertContext();

			self::commit($pdo);

			return $result;
		} catch (Throwable $failure) {
			self::rollBackAfterFailure($pdo, $failure);

			throw $failure;
		} finally {
			self::$owner_connection = null;
			self::$rollback_reason = null;
			self::$owner_context = null;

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
	 * @param string $index Registered connection index.
	 * @param callable(PDO): T $callback Nested transaction callback.
	 *
	 * @return T Callback result.
	 *
	 * @throws LogicException If the transaction context is invalid.
	 * @throws OTransactionException If the transaction is no longer
	 *                               active or is marked rollback-only.
	 * @throws Throwable If the callback fails.
	 */
	private static function participate(PDO $pdo, string $index, callable $callback): mixed {
		try {
			self::assertContext();

			if ($pdo !== self::$owner_connection || $index !== self::$owner_context['index']) {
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
			self::assertContext();

			return $result;
		} catch (Throwable $failure) {
			self::$rollback_reason ??= $failure;

			throw $failure;
		}
	}

	/**
	 * Read the configuration values that identify a database connection.
	 *
	 * @param OConfig $config Framework configuration.
	 * @return list<string> Connection settings.
	 */
	private static function readConnectionSettings(OConfig $config): array {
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
	 * Capture the framework context before starting the transaction.
	 *
	 * @param PDO $pdo Transaction connection.
	 * @param string $index Registered connection index.
	 * @return void
	 *
	 * @throws LogicException If the connection context is invalid.
	 */
	private static function captureContext(PDO $pdo, string $index): void {
		$core = $GLOBALS['core'] ?? null;
		$config = $core->config ?? null;
		$container = $core->db_container ?? null;

		if (
			!is_object($core) ||
			!($config instanceof OConfig) ||
			!($container instanceof ODBContainer)
		) {
			throw new LogicException('Cannot capture the managed database transaction context.');
		}

		$connection = $container->getConnectionByIndex($index);

		if ($connection === null || $connection['link'] !== $pdo) {
			throw new LogicException('The managed database transaction connection is not registered.');
		}

		self::$owner_context = [
			'core' => $core,
			'config' => $config,
			'container' => $container,
			'index' => $index,
			'settings' => self::readConnectionSettings($config)
		];
	}

	/**
	 * Verify that the managed transaction still belongs to the
	 * original framework and database connection context.
	 *
	 * @return void
	 *
	 * @throws LogicException If the transaction context has changed.
	 * @throws Throwable If the context cannot be verified.
	 */
	public static function assertContext(): void {
		if (self::$owner_connection === null) {
			return;
		}

		try {
			$context = self::$owner_context;

			if ($context === null) {
				throw new LogicException('Managed database transaction context is unavailable.');
			}

			$core = $GLOBALS['core'] ?? null;
			$config = $core->config ?? null;
			$container = $core->db_container ?? null;

			if (
				$core !== $context['core'] ||
				$config !== $context['config'] ||
				$container !== $context['container'] ||
				!($config instanceof OConfig) ||
				!($container instanceof ODBContainer)
			) {
				throw new LogicException(
					'Framework context changed during a managed database transaction.'
				);
			}

			if (self::readConnectionSettings($config) !== $context['settings']) {
				throw new LogicException(
					'Database connection settings changed during a managed transaction.'
				);
			}

			$connection = $container->getConnectionByIndex($context['index']);

			if ($connection === null || $connection['link'] !== self::$owner_connection) {
				throw new LogicException(
					'The managed database transaction connection was removed or replaced.'
				);
			}
		} catch (Throwable $failure) {
			self::$rollback_reason ??= $failure;

			throw $failure;
		}
	}

	/**
	 * Retrieve the connection owned by the current managed transaction.
	 *
	 * No new database connection is created by this method.
	 *
	 * @param list<string|null>|null $settings Requested connection settings.
	 * @return array{index: string, link: PDO}|null Managed connection,
	 *                                               or null outside its scope.
	 *
	 * @throws LogicException If a different connection is requested.
	 * @throws OTransactionException If the transaction is no longer active.
	 * @throws Throwable If the context cannot be verified.
	 */
	public static function getManagedConnection(?array $settings = null): ?array {
		if (self::$owner_connection === null) {
			return null;
		}

		try {
			self::assertContext();

			$context = self::$owner_context;

			if ($context === null) {
				throw new LogicException('Managed database transaction context is unavailable.');
			}

			if ($settings !== null && $settings !== $context['settings']) {
				throw new LogicException(
					'A managed database transaction cannot use different connection settings.'
				);
			}

			$context['container']->assertConnectionUsable(self::$owner_connection);

			if (!self::$owner_connection->inTransaction()) {
				throw new OTransactionException(
					'Managed database transaction ended before database access.'
				);
			}

			return [
				'index' => $context['index'],
				'link' => self::$owner_connection
			];
		} catch (Throwable $failure) {
			self::$rollback_reason ??= $failure;

			throw $failure;
		}
	}

	/**
	 * Determine whether a PDO connection is owned by the
	 * current managed transaction scope.
	 *
	 * Ownership is independent of the physical transaction
	 * state reported by PDO.
	 *
	 * This method does not perform database operations or
	 * validate the transaction context.
	 *
	 * @param PDO $pdo Database connection.
	 *
	 * @return bool Whether the connection is currently owned.
	 */
	public static function ownsConnection(PDO $pdo): bool {
		return self::$owner_connection === $pdo;
	}

	/**
	 * Mark a managed transaction as rollback-only when
	 * its owner connection is reported as lost.
	 *
	 * The original PDO remains available for transaction
	 * cleanup.
	 *
	 * @param PDO $pdo Failed database connection.
	 * @param PDOException $failure Original connection failure.
	 *
	 * @return void
	 */
	public static function markConnectionLost(PDO $pdo, PDOException $failure): void {
		if (self::$owner_connection === $pdo) {
			self::$rollback_reason ??= $failure;
		}
	}

	/**
	 * Determine whether a managed transaction scope exists.
	 *
	 * The scope remains active during transaction startup,
	 * callback execution, commit and rollback cleanup.
	 *
	 * This method does not inspect the physical transaction
	 * state or perform database operations.
	 *
	 * @return bool Whether a managed transaction scope exists.
	 */
	public static function hasManagedScope(): bool {
		return self::$owner_context !== null;
	}

	/**
	 * Verify that an existing ODB instance can participate in
	 * the current managed transaction.
	 *
	 * @param PDO|null $pdo Existing database connection.
	 * @param string|null $index Existing connection index.
	 * @return void
	 *
	 * @throws LogicException If the connection differs from the owner.
	 * @throws OTransactionException If the transaction is no longer active.
	 */
	public static function assertConnection(?PDO $pdo, ?string $index): void {
		try {
			$connection = self::getManagedConnection();

			if ($connection === null) {
				return;
			}

			if ($connection['link'] !== $pdo || $connection['index'] !== $index) {
				throw new LogicException(
					'An existing database connection cannot participate in this managed transaction.'
				);
			}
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

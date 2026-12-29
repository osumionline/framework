<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\ORM;

use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Coordinate the lifecycle of framework-managed database
 * transactions.
 *
 * @internal
 */
final class OTransaction {
    /**
     * Execute a callback within a managed database transaction.
     *
     * The callback must not manually finalize the transaction
     * or replace its database connection.
     *
     * @template T
     *
     * @param PDO $pdo Transaction connection.
     * @param callable(PDO): T $callback Transaction callback.
     *
     * @return T Callback result after a successful commit.
     *
     * @throws LogicException If a transaction is already active.
     * @throws OTransactionException If transaction coordination fails.
     * @throws Throwable If the callback fails.
     */
    public static function run(
        PDO $pdo,
        callable $callback
    ): mixed {
        if ($pdo->inTransaction()) {
            throw new LogicException(
                'Cannot start a managed transaction while a transaction is already active.'
            );
        }

        OModel::invalidateResultsCache();

        try {
            self::begin($pdo);

            $result = $callback($pdo);

            self::commit($pdo);

            return $result;
        } catch (Throwable $failure) {
            self::rollBackAfterFailure($pdo, $failure);

            throw $failure;
        } finally {
            OModel::invalidateResultsCache();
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
            throw new OTransactionException(
                'Database transaction could not be started or verified.'
            );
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
            throw new OTransactionException(
                'Managed database transaction ended before commit.'
            );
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
    private static function rollBackAfterFailure(
        PDO $pdo,
        Throwable $failure
    ): void {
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

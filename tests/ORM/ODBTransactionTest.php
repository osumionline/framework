<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Error;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OTransactionException;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ODBTransactionTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    /**
     * Install an isolated framework context.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $this->project = new TemporaryProject();
        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => new OConfig(
                $this->project->getBasePath()
            ),
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        OModel::invalidateResultsCache();
    }

    /**
     * Restore the original framework context and clean up
     * any transaction left active by a simulated failure.
     */
    protected function tearDown(): void {
        try {
            $this->pdo->rollback_result = true;

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } finally {
            OModel::invalidateResultsCache();

            if ($this->had_core) {
                $GLOBALS['core'] = $this->previous_core;
            } else {
                unset($GLOBALS['core']);
            }

            $this->project->remove();

            parent::tearDown();
        }
    }

    /**
     * Execute an operation expected to throw.
     *
     * @param callable(): mixed $operation Tested operation.
     *
     * @return Throwable Captured failure.
     */
    private static function captureFailure(
        callable $operation
    ): Throwable {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The operation was expected to fail.');
    }

    /**
     * Provide valid callback return values.
     *
     * @return array<string, array{mixed}>
     */
    public static function callbackResults(): array {
        return [
            'integer' => [42],
            'string' => ['success'],
            'array' => [['id' => 42]],
            'true' => [true],
            'false' => [false],
            'null' => [null]
        ];
    }

    /**
     * Verify that the callback receives the shared PDO,
     * executes exactly once and returns its result after commit.
     */
    #[DataProvider('callbackResults')]
    public function testSuccessfulTransaction(
        mixed $expected
    ): void {
        self::assertFalse(ODB::inTransaction());

        $callback_calls = 0;

        $result = ODB::transaction(
            function (PDO $pdo) use (
                $expected,
                &$callback_calls
            ): mixed {
                $callback_calls++;

                self::assertSame($this->pdo, $pdo);
                self::assertSame($pdo, ODB::getInstance());

                self::assertTrue($pdo->inTransaction());
                self::assertTrue(ODB::inTransaction());

                self::assertSame(1, $pdo->begin_transaction_calls);
                self::assertSame(0, $pdo->commit_calls);
                self::assertSame(0, $pdo->rollback_calls);

                return $expected;
            }
        );

        self::assertSame($expected, $result);
        self::assertSame(1, $callback_calls);

        self::assertFalse(ODB::inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(1, $this->pdo->commit_calls);
        self::assertSame(0, $this->pdo->rollback_calls);
    }

    /**
     * Provide different types of callback failures.
     *
     * @return array<string, array{bool}>
     */
    public static function callbackFailureTypes(): array {
        return [
            'exception' => [false],
            'error' => [true]
        ];
    }

    /**
     * Verify that both exceptions and errors trigger rollback
     * and are propagated without losing their identity.
     */
    #[DataProvider('callbackFailureTypes')]
    public function testCallbackFailureTriggersRollback(
        bool $error
    ): void {
        $original = $error
            ? new Error('Callback error.')
            : new RuntimeException('Callback exception.');

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $original
                ): never {
                    self::assertTrue($pdo->inTransaction());

                    throw $original;
                }
            )
        );

        self::assertSame($original, $failure);

        self::assertFalse(ODB::inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(0, $this->pdo->commit_calls);
        self::assertSame(1, $this->pdo->rollback_calls);
    }

    /**
     * Verify that an existing application-owned transaction
     * is not acquired or finalized by the coordinator.
     */
    public function testExistingTransactionIsRejected(): void {
        self::assertTrue($this->pdo->beginTransaction());
        self::assertTrue(ODB::inTransaction());

        $callback_calls = 0;

        $failure = self::captureFailure(
            static function () use (
                &$callback_calls
            ): mixed {
                return ODB::transaction(
                    static function (PDO $pdo) use (
                        &$callback_calls
                    ): void {
                        $callback_calls++;
                    }
                );
            }
        );

        self::assertInstanceOf(
            LogicException::class,
            $failure
        );

        self::assertSame(0, $callback_calls);

        self::assertTrue($this->pdo->inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(0, $this->pdo->commit_calls);
        self::assertSame(0, $this->pdo->rollback_calls);
    }

    /**
     * Provide PDO operation failure modes.
     *
     * @return array<string, array{bool}>
     */
    public static function pdoFailureModes(): array {
        return [
            'false result' => [false],
            'exception' => [true]
        ];
    }

    /**
     * Verify that a failed BEGIN never executes the callback.
     */
    #[DataProvider('pdoFailureModes')]
    public function testBeginFailurePreventsCallback(
        bool $throws_exception
    ): void {
        $original = $throws_exception
            ? new PDOException('BEGIN failed.')
            : null;

        $this->pdo->begin_transaction_result =
            $original ?? false;

        $callback_calls = 0;

        $failure = self::captureFailure(
            static function () use (
                &$callback_calls
            ): mixed {
                return ODB::transaction(
                    static function (PDO $pdo) use (
                        &$callback_calls
                    ): void {
                        $callback_calls++;
                    }
                );
            }
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertSame($original, $failure->getPrevious());
        self::assertNull($failure->getRollbackFailure());

        self::assertSame(0, $callback_calls);

        self::assertFalse($this->pdo->inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(0, $this->pdo->commit_calls);
        self::assertSame(0, $this->pdo->rollback_calls);
    }

    /**
     * Verify that a failed commit attempts to roll back
     * the transaction when it remains active.
     */
    #[DataProvider('pdoFailureModes')]
    public function testCommitFailureTriggersRollback(
        bool $throws_exception
    ): void {
        $original = $throws_exception
            ? new PDOException('COMMIT failed.')
            : null;

        $this->pdo->commit_result = $original ?? false;

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static fn(PDO $pdo): string => 'success'
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertSame($original, $failure->getPrevious());
        self::assertNull($failure->getRollbackFailure());

        self::assertStringContainsString(
            'commit failed',
            $failure->getMessage()
        );

        self::assertFalse($this->pdo->inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(1, $this->pdo->commit_calls);
        self::assertSame(1, $this->pdo->rollback_calls);
    }

    /**
     * Verify that a rollback failure preserves both
     * the original failure and the cleanup failure.
     */
    #[DataProvider('pdoFailureModes')]
    public function testRollbackFailurePreservesBothErrors(
        bool $throws_exception
    ): void {
        $original = new RuntimeException(
            'Callback failed.'
        );

        $rollback_failure = $throws_exception
            ? new PDOException('ROLLBACK failed.')
            : null;

        $this->pdo->rollback_result =
            $rollback_failure ?? false;

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $original
                ): never {
                    throw $original;
                }
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertSame($original, $failure->getPrevious());

        $cleanup_failure = $failure->getRollbackFailure();

        self::assertNotNull($cleanup_failure);

        if ($rollback_failure !== null) {
            self::assertSame(
                $rollback_failure,
                $cleanup_failure
            );
        } else {
            self::assertInstanceOf(
                RuntimeException::class,
                $cleanup_failure
            );

            self::assertStringContainsString(
                'rollback failed',
                $cleanup_failure->getMessage()
            );
        }

        self::assertTrue($this->pdo->inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);
        self::assertSame(0, $this->pdo->commit_calls);
        self::assertSame(1, $this->pdo->rollback_calls);
    }

    /**
     * Provide manual transaction completion methods.
     *
     * @return array<string, array{string}>
     */
    public static function manualCompletionMethods(): array {
        return [
            'manual commit' => ['commit'],
            'manual rollback' => ['rollBack']
        ];
    }

    /**
     * Verify that a callback which manually finalizes
     * its transaction cannot report successful coordination.
     */
    #[DataProvider('manualCompletionMethods')]
    public function testUnexpectedTransactionCompletionIsRejected(
        string $method
    ): void {
        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $method
                ): string {
                    self::assertTrue($pdo->$method());

                    return 'invalid success';
                }
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertStringContainsString(
            'ended before commit',
            $failure->getMessage()
        );

        self::assertFalse($this->pdo->inTransaction());

        self::assertSame(1, $this->pdo->begin_transaction_calls);

        self::assertSame(
            $method === 'commit' ? 1 : 0,
            $this->pdo->commit_calls
        );

        self::assertSame(
            $method === 'rollBack' ? 1 : 0,
            $this->pdo->rollback_calls
        );
    }

    /**
     * Verify that a successfully rolled-back transaction
     * does not prevent subsequent managed transactions.
     */
    public function testTransactionCanBeReusedAfterFailure(): void {
        $original = new RuntimeException(
            'First transaction failed.'
        );

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $original
                ): never {
                    throw $original;
                }
            )
        );

        self::assertSame($original, $failure);
        self::assertFalse(ODB::inTransaction());

        $result = ODB::transaction(
            static fn(PDO $pdo): int => 42
        );

        self::assertSame(42, $result);

        self::assertFalse(ODB::inTransaction());

        self::assertSame(2, $this->pdo->begin_transaction_calls);
        self::assertSame(1, $this->pdo->commit_calls);
        self::assertSame(1, $this->pdo->rollback_calls);
    }
}

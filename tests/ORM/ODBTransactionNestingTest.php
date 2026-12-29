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
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ODBTransactionNestingTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    /**
     * Install an isolated framework context.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists(
            'core',
            $GLOBALS
        );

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
     * Restore the original framework context.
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
     * Verify the number of physical transaction operations.
     *
     * @param int $begin Expected BEGIN calls.
     * @param int $commit Expected COMMIT calls.
     * @param int $rollback Expected ROLLBACK calls.
     *
     * @return void
     */
    private function assertTransactionCalls(
        int $begin,
        int $commit,
        int $rollback
    ): void {
        self::assertSame(
            $begin,
            $this->pdo->begin_transaction_calls
        );

        self::assertSame(
            $commit,
            $this->pdo->commit_calls
        );

        self::assertSame(
            $rollback,
            $this->pdo->rollback_calls
        );
    }

    /**
     * Verify a rollback-only failure and its original cause.
     *
     * @param Throwable $failure Coordination failure.
     * @param Throwable $original Original nested failure.
     *
     * @return void
     */
    private static function assertRollbackOnlyFailure(
        Throwable $failure,
        Throwable $original
    ): void {
        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertStringContainsString(
            'marked rollback-only',
            $failure->getMessage()
        );

        self::assertSame(
            $original,
            $failure->getPrevious()
        );

        self::assertNull(
            $failure->getRollbackFailure()
        );
    }

    /**
     * Verify that multiple nested levels share one physical
     * transaction and preserve their return values.
     */
    public function testNestedCallbacksShareOneTransaction(): void {
        $result = ODB::transaction(
            function (PDO $outer): string {
                self::assertSame($this->pdo, $outer);

                $this->assertTransactionCalls(1, 0, 0);

                $nested = ODB::transaction(
                    function (PDO $inner) use (
                        $outer
                    ): int {
                        self::assertSame($outer, $inner);
                        self::assertSame(
                            $inner,
                            ODB::getInstance()
                        );

                        self::assertTrue(
                            ODB::inTransaction()
                        );

                        $this->assertTransactionCalls(
                            1,
                            0,
                            0
                        );

                        $deep = ODB::transaction(
                            static function (PDO $pdo) use (
                                $outer
                            ): bool {
                                self::assertSame(
                                    $outer,
                                    $pdo
                                );

                                self::assertTrue(
                                    $pdo->inTransaction()
                                );

                                return false;
                            }
                        );

                        self::assertFalse($deep);

                        $this->assertTransactionCalls(
                            1,
                            0,
                            0
                        );

                        return 42;
                    }
                );

                self::assertSame(42, $nested);

                self::assertTrue(
                    $outer->inTransaction()
                );

                $this->assertTransactionCalls(1, 0, 0);

                return 'outer result';
            }
        );

        self::assertSame('outer result', $result);
        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 1, 0);
    }

    /**
     * Provide nested callback failure types.
     *
     * @return array<string, array{bool}>
     */
    public static function nestedFailureTypes(): array {
        return [
            'exception' => [false],
            'error' => [true]
        ];
    }

    /**
     * Verify that an uncaught nested failure is propagated
     * unchanged and triggers exactly one physical rollback.
     */
    #[DataProvider('nestedFailureTypes')]
    public function testNestedFailurePropagatesToOwner(
        bool $error
    ): void {
        $original = $error
            ? new Error('Nested error.')
            : new RuntimeException('Nested exception.');

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $outer) use (
                    $original
                ): void {
                    ODB::transaction(
                        static function (PDO $inner) use (
                            $outer,
                            $original
                        ): never {
                            self::assertSame(
                                $outer,
                                $inner
                            );

                            throw $original;
                        }
                    );
                }
            )
        );

        self::assertSame($original, $failure);
        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that catching a nested failure cannot allow
     * the outermost transaction to commit.
     *
     * Further nested callbacks must not execute once the
     * transaction has become rollback-only.
     */
    public function testCaughtNestedFailureForcesRollback(): void {
        $original = new RuntimeException(
            'First nested failure.'
        );

        $failure = self::captureFailure(
            fn(): mixed => ODB::transaction(
                function (PDO $pdo) use (
                    $original
                ): string {
                    $nested = self::captureFailure(
                        static fn(): mixed => ODB::transaction(
                            static function (PDO $inner) use (
                                $original
                            ): never {
                                throw $original;
                            }
                        )
                    );

                    self::assertSame(
                        $original,
                        $nested
                    );

                    self::assertTrue(
                        $pdo->inTransaction()
                    );

                    $this->assertTransactionCalls(
                        1,
                        0,
                        0
                    );

                    $callback_calls = 0;

                    $later = self::captureFailure(
                        static function () use (
                            &$callback_calls
                        ): mixed {
                            return ODB::transaction(
                                static function (PDO $inner) use (
                                    &$callback_calls
                                ): void {
                                    $callback_calls++;
                                }
                            );
                        }
                    );

                    self::assertSame(
                        0,
                        $callback_calls
                    );

                    self::assertRollbackOnlyFailure(
                        $later,
                        $original
                    );

                    return 'invalid success';
                }
            )
        );

        self::assertRollbackOnlyFailure(
            $failure,
            $original
        );

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 0, 1);

        $result = ODB::transaction(
            static fn(PDO $pdo): int => 42
        );

        self::assertSame(42, $result);

        $this->assertTransactionCalls(2, 1, 1);
    }

    /**
     * Verify that an intermediate nested callback cannot
     * report success after catching a deeper nested failure.
     */
    public function testRollbackOnlyPropagatesAcrossNestedLevels(): void {
        $original = new RuntimeException(
            'Deep nested failure.'
        );

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $outer) use (
                    $original
                ): string {
                    $middle = self::captureFailure(
                        static fn(): mixed => ODB::transaction(
                            static function (PDO $inner) use (
                                $original
                            ): string {
                                $deep = self::captureFailure(
                                    static fn(): mixed => ODB::transaction(
                                        static function (PDO $pdo) use (
                                            $original
                                        ): never {
                                            throw $original;
                                        }
                                    )
                                );

                                self::assertSame(
                                    $original,
                                    $deep
                                );

                                return 'invalid middle result';
                            }
                        )
                    );

                    self::assertRollbackOnlyFailure(
                        $middle,
                        $original
                    );

                    self::assertTrue(
                        $outer->inTransaction()
                    );

                    return 'invalid outer result';
                }
            )
        );

        self::assertRollbackOnlyFailure(
            $failure,
            $original
        );

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that a nested transaction cannot acquire
     * a second independent PDO connection.
     */
    public function testDifferentNestedConnectionIsRejected(): void {
        $primary_container =
            $GLOBALS['core']->db_container;

        $secondary_pdo = new SqlContractPDO();

        $secondary_container =
            new SqlContractConnectionContainer(
                $secondary_pdo
            );

        $nested_failure = null;

        $failure = self::captureFailure(
            function () use (
                $primary_container,
                $secondary_container,
                &$nested_failure
            ): mixed {
                return ODB::transaction(
                    function (PDO $pdo) use (
                        $primary_container,
                        $secondary_container,
                        &$nested_failure
                    ): string {
                        $GLOBALS['core']->db_container =
                            $secondary_container;

                        $callback_calls = 0;

                        try {
                            $nested_failure = self::captureFailure(
                                static function () use (
                                    &$callback_calls
                                ): mixed {
                                    return ODB::transaction(
                                        static function (PDO $inner) use (
                                            &$callback_calls
                                        ): void {
                                            $callback_calls++;
                                        }
                                    );
                                }
                            );
                        } finally {
                            $GLOBALS['core']->db_container =
                                $primary_container;
                        }

                        self::assertSame(
                            0,
                            $callback_calls
                        );

                        self::assertInstanceOf(
                            LogicException::class,
                            $nested_failure
                        );

                        self::assertTrue(
                            $pdo->inTransaction()
                        );

                        $this->assertTransactionCalls(
                            1,
                            0,
                            0
                        );

                        return 'invalid success';
                    }
                );
            }
        );

        self::assertInstanceOf(
            LogicException::class,
            $nested_failure
        );

        self::assertRollbackOnlyFailure(
            $failure,
            $nested_failure
        );

        self::assertFalse(
            $secondary_pdo->inTransaction()
        );

        self::assertSame(
            0,
            $secondary_pdo->begin_transaction_calls
        );

        self::assertSame(
            0,
            $secondary_pdo->commit_calls
        );

        self::assertSame(
            0,
            $secondary_pdo->rollback_calls
        );

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that an unexpectedly ended outer transaction
     * cannot be replaced by a nested transaction.
     */
    public function testEndedTransactionCannotStartNestedCallback(): void {
        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo): void {
                    self::assertTrue(
                        $pdo->rollBack()
                    );

                    ODB::transaction(
                        static function (PDO $inner): void {
                            self::fail(
                                'Nested callback must not execute.'
                            );
                        }
                    );
                }
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertStringContainsString(
            'ended before nested callback',
            $failure->getMessage()
        );

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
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
     * Verify that unexpected transaction completion
     * during a nested callback is detected.
     */
    #[DataProvider('manualCompletionMethods')]
    public function testNestedCallbackCannotFinalizeTransaction(
        string $method
    ): void {
        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static fn(PDO $outer): mixed => ODB::transaction(
                    static function (PDO $inner) use (
                        $method
                    ): string {
                        self::assertTrue(
                            $inner->$method()
                        );

                        return 'invalid success';
                    }
                )
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertStringContainsString(
            'ended during nested callback',
            $failure->getMessage()
        );

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(
            1,
            $method === 'commit' ? 1 : 0,
            $method === 'rollBack' ? 1 : 0
        );
    }

    /**
     * Verify that a rollback-only cleanup failure retains
     * both error causes and releases coordinator ownership.
     */
    public function testRollbackFailureReleasesCoordinatorOwnership(): void {
        $original = new RuntimeException(
            'Nested operation failed.'
        );

        $rollback_failure = new PDOException(
            'ROLLBACK failed.'
        );

        $this->pdo->rollback_result =
            $rollback_failure;

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $original
                ): string {
                    $nested = self::captureFailure(
                        static fn(): mixed => ODB::transaction(
                            static function (PDO $inner) use (
                                $original
                            ): never {
                                throw $original;
                            }
                        )
                    );

                    self::assertSame(
                        $original,
                        $nested
                    );

                    return 'invalid success';
                }
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertSame(
            $rollback_failure,
            $failure->getRollbackFailure()
        );

        $rollback_only_failure =
            $failure->getPrevious();

        self::assertNotNull(
            $rollback_only_failure
        );

        self::assertRollbackOnlyFailure(
            $rollback_only_failure,
            $original
        );

        self::assertTrue(
            $this->pdo->inTransaction()
        );

        $this->assertTransactionCalls(1, 0, 1);

        $rejected = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static fn(PDO $pdo): int => 42
            )
        );

        self::assertInstanceOf(
            LogicException::class,
            $rejected
        );

        $this->assertTransactionCalls(1, 0, 1);

        $this->pdo->rollback_result = true;

        self::assertTrue(
            $this->pdo->rollBack()
        );

        $result = ODB::transaction(
            static fn(PDO $pdo): int => 42
        );

        self::assertSame(42, $result);

        self::assertFalse(ODB::inTransaction());

        $this->assertTransactionCalls(2, 1, 2);
    }
}

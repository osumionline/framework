<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use Throwable;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Exceptions\OTransactionException;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractFactoryConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ODBTransactionContextTest extends TestCase {
    private TemporaryProject $project;
    private object $core;
    private OConfig $config;
    private SqlContractFactoryConnectionContainer $container;
    private SqlContractPDO $pdo;
    private string $index;
    private bool $had_core;
    private mixed $previous_core;

    /**
     * Install an isolated framework context using the real
     * connection registry and detached PDO spies.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $this->project = new TemporaryProject();
        $this->config = new OConfig($this->project->getBasePath());
        $this->container = new SqlContractFactoryConnectionContainer();

        $this->config->setDB('driver', 'mysql');
        $this->config->setDB('host', 'localhost');
        $this->config->setDB('user', 'test-user');
        $this->config->setDB('pass', 'test-password');
        $this->config->setDB('name', 'test-database');
        $this->config->setDB('charset', 'UTF8');

        $this->core = (object) [
            'config' => $this->config,
            'db_container' => $this->container
        ];

        $GLOBALS['core'] = $this->core;

        $connection = $this->getConfiguredConnection();

        self::assertInstanceOf(
            SqlContractPDO::class,
            $connection['link']
        );

        $this->pdo = $connection['link'];
        $this->index = $connection['index'];

        OModel::invalidateResultsCache();
    }

    /**
     * Restore the original framework context.
     */
    protected function tearDown(): void {
        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $this->container->closeAllConnections();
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
     * Retrieve the default configured connection.
     *
     * @return array{index: string, link: PDO}
     */
    private function getConfiguredConnection(): array {
        return $this->container->getConnection(
            $this->config->getDB('driver'),
            $this->config->getDB('host'),
            $this->config->getDB('user'),
            $this->config->getDB('pass'),
            $this->config->getDB('name'),
            $this->config->getDB('charset')
        );
    }

    /**
     * Execute an operation expected to throw.
     *
     * @param callable(): mixed $operation Tested operation.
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

        self::assertSame($commit, $this->pdo->commit_calls);
        self::assertSame($rollback, $this->pdo->rollback_calls);
    }

    /**
     * Verify that the first context violation is preserved.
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

        self::assertSame($original, $failure->getPrevious());
        self::assertNull($failure->getRollbackFailure());
    }

    /**
     * Verify that ORM operations and ODB instances reuse
     * the original physical connection.
     */
    public function testValidScopeUsesOriginalConnection(): void {
        $existing = new ODB();

        $result = ODB::transaction(function (PDO $pdo) use (
            $existing
        ): int {
            self::assertSame($this->pdo, $pdo);
            self::assertSame($pdo, ODB::getInstance());
            self::assertTrue(ODB::inTransaction());

            self::assertTrue($existing->connect());
            self::assertSame($pdo, $existing->link);

            $created = new ODB();

            self::assertSame($pdo, $created->link);
            self::assertTrue($created->connect());

            self::assertSame(0, Record::count());

            self::assertSame(
                'SELECT COUNT(*) as `num` FROM `orm_contract_records`',
                $this->pdo->lastSql()
            );

            self::assertSame(
                1,
                $this->container->connection_creations
            );

            $this->assertTransactionCalls(1, 0, 0);

            return ODB::transaction(
                static function (PDO $inner) use ($pdo): int {
                    self::assertSame($pdo, $inner);

                    return 42;
                }
            );
        });

        self::assertSame(42, $result);
        self::assertFalse($this->pdo->inTransaction());

        self::assertCount(1, $this->pdo->queries);

        $this->assertTransactionCalls(1, 1, 0);
    }

    /**
     * Provide incompatible transaction context changes.
     *
     * @return array<string, array{string}>
     */
    public static function contextChanges(): array {
        return [
            'replaced core' => ['core'],
            'replaced configuration' => ['config'],
            'replaced container' => ['container'],
            'changed connection settings' => ['settings'],
            'removed connection' => ['removed'],
            'replaced registered connection' => ['connection']
        ];
    }

    /**
     * Verify that a context violation prevents ORM SQL
     * and marks the transaction as rollback-only.
     */
    #[DataProvider('contextChanges')]
    public function testInvalidContextRejectsOrmOperations(
        string $change
    ): void {
        $secondary_container =
            new SqlContractFactoryConnectionContainer();

        $replacement = null;
        $original = null;

        $failure = self::captureFailure(
            function () use (
                $change,
                $secondary_container,
                &$replacement,
                &$original
            ): mixed {
                return ODB::transaction(
                    function (PDO $pdo) use (
                        $change,
                        $secondary_container,
                        &$replacement,
                        &$original
                    ): string {
                        switch ($change) {
                            case 'core':
                                $GLOBALS['core'] = (object) [
                                    'config' => $this->config,
                                    'db_container' => $this->container
                                ];
                                break;

                            case 'config':
                                $this->core->config = clone $this->config;
                                break;

                            case 'container':
                                $this->core->db_container =
                                    $secondary_container;
                                break;

                            case 'settings':
                                $this->config->setDB(
                                    'name',
                                    'another-database'
                                );
                                break;

                            case 'removed':
                                self::assertTrue(
                                    $this->container->closeConnection(
                                        $this->index
                                    )
                                );
                                break;

                            case 'connection':
                                self::assertTrue(
                                    $this->container->closeConnection(
                                        $this->index
                                    )
                                );

                                $connection =
                                    $this->getConfiguredConnection();

                                $replacement = $connection['link'];

                                self::assertSame(
                                    $this->index,
                                    $connection['index']
                                );

                                self::assertNotSame(
                                    $pdo,
                                    $replacement
                                );
                                break;

                            default:
                                self::fail('Unknown context change.');
                        }

                        try {
                            $original = self::captureFailure(
                                static fn(): int => Record::count()
                            );

                            self::assertInstanceOf(
                                LogicException::class,
                                $original
                            );
                        } finally {
                            $GLOBALS['core'] = $this->core;
                            $this->core->config = $this->config;
                            $this->core->db_container = $this->container;

                            $this->config->setDB(
                                'name',
                                'test-database'
                            );
                        }

                        return 'invalid success';
                    }
                );
            }
        );

        self::assertNotNull($original);

        self::assertRollbackOnlyFailure($failure, $original);

        self::assertSame([], $this->pdo->queries);

        self::assertSame(
            0,
            $secondary_container->connection_creations
        );

        self::assertSame(
            $change === 'connection' ? 2 : 1,
            $this->container->connection_creations
        );

        if ($replacement !== null) {
            self::assertInstanceOf(
                SqlContractPDO::class,
                $replacement
            );

            self::assertSame([], $replacement->queries);

            self::assertSame(
                0,
                $replacement->begin_transaction_calls
            );
        }

        self::assertFalse($this->pdo->inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that a context change prevents commit even
     * when no further database operation is requested.
     */
    public function testContextChangeWithoutDatabaseAccessPreventsCommit(): void {
        try {
            $failure = self::captureFailure(
                fn(): mixed => ODB::transaction(
                    function (PDO $pdo): int {
                        $this->config->setDB(
                            'name',
                            'another-database'
                        );

                        return 42;
                    }
                )
            );

            self::assertInstanceOf(
                LogicException::class,
                $failure
            );

            self::assertStringContainsString(
                'settings changed',
                $failure->getMessage()
            );

            self::assertSame([], $this->pdo->queries);

            $this->assertTransactionCalls(1, 0, 1);
        } finally {
            $this->config->setDB('name', 'test-database');
        }

        $result = ODB::transaction(
            static fn(PDO $pdo): int => 42
        );

        self::assertSame(42, $result);

        $this->assertTransactionCalls(2, 1, 1);
    }

    /**
     * Verify that a new independent connection cannot
     * be acquired inside a managed transaction.
     */
    public function testNewExplicitConnectionCannotBeOpened(): void {
        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo): void {
                    new ODB(
                        'other-user',
                        'other-password',
                        'localhost',
                        'other-database'
                    );
                }
            )
        );

        self::assertInstanceOf(
            LogicException::class,
            $failure
        );

        self::assertSame(
            1,
            $this->container->connection_creations
        );

        self::assertSame([], $this->pdo->queries);

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that an existing independent connection
     * cannot execute SQL inside the managed transaction.
     */
    public function testExistingIndependentConnectionCannotExecuteSql(): void {
        $independent = new ODB(
            'other-user',
            'other-password',
            'localhost',
            'other-database'
        );

        $secondary_pdo = $independent->link;

        self::assertInstanceOf(
            SqlContractPDO::class,
            $secondary_pdo
        );

        self::assertNotSame($this->pdo, $secondary_pdo);

        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo) use (
                    $independent
                ): void {
                    $independent->query('SELECT 42');
                }
            )
        );

        self::assertInstanceOf(
            LogicException::class,
            $failure
        );

        self::assertSame([], $this->pdo->queries);
        self::assertSame([], $secondary_pdo->queries);

        self::assertSame(
            2,
            $this->container->connection_creations
        );

        $this->assertTransactionCalls(1, 0, 1);
    }

    /**
     * Verify that an unexpected transaction completion
     * prevents subsequent ORM SQL from being executed.
     */
    public function testUnexpectedTransactionEndPreventsOrmSql(): void {
        $failure = self::captureFailure(
            static fn(): mixed => ODB::transaction(
                static function (PDO $pdo): void {
                    self::assertTrue($pdo->rollBack());

                    Record::count();
                }
            )
        );

        self::assertInstanceOf(
            OTransactionException::class,
            $failure
        );

        self::assertStringContainsString(
            'ended before database access',
            $failure->getMessage()
        );

        self::assertSame([], $this->pdo->queries);

        self::assertFalse($this->pdo->inTransaction());

        $this->assertTransactionCalls(1, 0, 1);
    }
}

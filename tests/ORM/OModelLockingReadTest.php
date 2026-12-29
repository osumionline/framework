<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use LogicException;
use PDO;
use ReflectionProperty;
use RuntimeException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\ProjectedRecord;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelLockingReadTest extends TestCase {
    private const string SELECT_SQL =
    'SELECT `id`, `created_at`, `updated_at` FROM `orm_contract_records`';

    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    /**
     * Install an isolated framework context and SQL-spy connection.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_timezone = date_default_timezone_get();

        $this->project = new TemporaryProject();

        $config = new OConfig($this->project->getBasePath());

        $config->setOrmTimestampPrecision(0);
        $config->setOrmResultsCacheEnabled(true);

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        date_default_timezone_set('UTC');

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
        } finally {
            OModel::invalidateResultsCache();

            if ($this->had_core) {
                $GLOBALS['core'] = $this->previous_core;
            } else {
                unset($GLOBALS['core']);
            }

            date_default_timezone_set($this->previous_timezone);

            $this->project->remove();

            parent::tearDown();
        }
    }

    /**
     * Build a synthetic projected database row.
     *
     * @param string $updated_at Updated timestamp.
     *
     * @return array{
     *     id: int,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    private static function databaseRow(
        string $updated_at = '2026-01-01 11:00:00'
    ): array {
        return [
            'id' => 42,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => $updated_at
        ];
    }

    /**
     * Inspect cached result rows.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function cachedRows(): array {
        $property = new ReflectionProperty(
            OModel::class,
            'results_cache'
        );

        return $property->getValue();
    }

    /**
     * Execute one of the supported locking read paths.
     *
     * @param string $operation Read operation.
     *
     * @return list<ProjectedRecord>
     */
    private static function readWithLock(
        string $operation
    ): array {
        if ($operation === 'findOne') {
            $record = ProjectedRecord::findOneForUpdate([
                'id' => 42
            ]);

            return $record === null ? [] : [$record];
        }

        return match ($operation) {
            'where' => ProjectedRecord::where(
                ['id' => 42],
                [
                    'order_by' => 'id#DESC',
                    'limit' => 2,
                    'offset' => 0,
                    'for_update' => true,
                    'cache' => true
                ]
            ),
            'where-empty' => ProjectedRecord::where(
                [],
                ['for_update' => true]
            ),
            'all' => ProjectedRecord::all([
                'for_update' => true
            ])
        };
    }

    /**
     * Provide all supported locking read paths.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function readOperations(): array {
        return [
            'findOneForUpdate' => [
                'findOne',
                ' WHERE `id` = :id LIMIT 1 FOR UPDATE',
                true
            ],
            'where with query options' => [
                'where',
                ' WHERE `id` = :id ORDER BY `id` DESC LIMIT 2 OFFSET 0 FOR UPDATE',
                true
            ],
            'where without conditions' => [
                'where-empty',
                ' FOR UPDATE',
                false
            ],
            'all' => [
                'all',
                ' FOR UPDATE',
                false
            ]
        ];
    }

    /**
     * Verify SQL generation, projections, bindings and hydration
     * using an externally managed PDO transaction.
     */
    #[DataProvider('readOperations')]
    public function testLockingReadSql(
        string $operation,
        string $suffix,
        bool $has_condition
    ): void {
        self::assertSame($this->pdo, ODB::getInstance());

        self::assertTrue($this->pdo->beginTransaction());

        $row = self::databaseRow();

        $this->pdo->next_rows = [$row];

        $records = self::readWithLock($operation);

        self::assertCount(1, $records);
        self::assertInstanceOf(
            ProjectedRecord::class,
            $records[0]
        );

        self::assertSame($row, $records[0]->toArray());

        self::assertSame(
            self::SELECT_SQL . $suffix,
            $this->pdo->lastSql()
        );

        self::assertCount(1, $this->pdo->queries);

        self::assertSame(
            $has_condition ? [':id' => 42] : [],
            $this->pdo->statements[0]->bound
        );

        self::assertSame(
            $has_condition ? [':id' => PDO::PARAM_INT] : [],
            $this->pdo->statements[0]->bound_types
        );

        self::assertSame([], self::cachedRows());

        self::assertTrue($this->pdo->inTransaction());

        self::assertSame(
            0,
            $this->pdo->commit_calls
        );

        self::assertSame(
            0,
            $this->pdo->rollback_calls
        );

        self::assertTrue($this->pdo->rollBack());
    }

    /**
     * Provide locking operations requiring an active transaction.
     *
     * @return array<string, array{string}>
     */
    public static function transactionRequiredOperations(): array {
        return [
            'findOneForUpdate' => ['findOne'],
            'where' => ['where'],
            'where without conditions' => ['where-empty'],
            'all' => ['all']
        ];
    }

    /**
     * Verify that locking reads cannot execute without
     * an active database transaction.
     */
    #[DataProvider('transactionRequiredOperations')]
    public function testLockingReadRequiresTransaction(
        string $operation
    ): void {
        $this->expectException(LogicException::class);

        $this->expectExceptionMessage(
            'ORM locking reads require an active database transaction.'
        );

        try {
            self::readWithLock($operation);
        } finally {
            self::assertSame([], $this->pdo->queries);
            self::assertSame([], self::cachedRows());

            self::assertFalse(
                $this->pdo->inTransaction()
            );

            self::assertSame(
                0,
                $this->pdo->begin_transaction_calls
            );
        }
    }

    /**
     * Provide invalid values for the locking query option.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidLockOptions(): array {
        return [
            'null' => [null],
            'integer zero' => [0],
            'integer one' => [1],
            'string true' => ['true'],
            'string false' => ['false'],
            'array' => [[]]
        ];
    }

    /**
     * Verify strict validation of the locking option.
     */
    #[DataProvider('invalidLockOptions')]
    public function testInvalidLockOptionIsRejected(
        mixed $value
    ): void {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            "ORM query option 'for_update' must be a boolean."
        );

        try {
            ProjectedRecord::all([
                'for_update' => $value
            ]);
        } finally {
            self::assertSame([], $this->pdo->queries);
        }
    }

    /**
     * Verify that explicitly disabling locking preserves
     * ordinary query behavior and cache identity.
     */
    public function testDisabledLockPreservesOrdinaryCache(): void {
        $row = self::databaseRow();

        $this->pdo->next_rows = [$row];

        $first = ProjectedRecord::where(
            ['id' => 42],
            ['for_update' => false]
        );

        $second = ProjectedRecord::where([
            'id' => 42
        ]);

        self::assertCount(1, $first);
        self::assertCount(1, $second);

        self::assertSame($row, $first[0]->toArray());
        self::assertSame($row, $second[0]->toArray());

        self::assertNotSame(
            $first[0],
            $second[0]
        );

        self::assertSame(
            self::SELECT_SQL . ' WHERE `id` = :id',
            $this->pdo->lastSql()
        );

        self::assertCount(1, $this->pdo->queries);
        self::assertCount(1, self::cachedRows());

        self::assertFalse($this->pdo->inTransaction());
    }

    /**
     * Provide positive and negative cached result states.
     *
     * @return array<string, array{bool}>
     */
    public static function cachedResultStates(): array {
        return [
            'positive cached result' => [true],
            'negative cached result' => [false]
        ];
    }

    /**
     * Verify that locking reads discard previously cached
     * results and never cache their own rows.
     */
    #[DataProvider('cachedResultStates')]
    public function testLockingReadBypassesResultCache(
        bool $positive
    ): void {
        $original_row = self::databaseRow();

        $this->pdo->next_rows = $positive
            ? [$original_row]
            : [];

        $original = ProjectedRecord::findOne([
            'id' => 42
        ]);

        if ($positive) {
            self::assertNotNull($original);

            self::assertSame(
                $original_row,
                $original->toArray()
            );
        } else {
            self::assertNull($original);
        }

        self::assertCount(1, $this->pdo->queries);
        self::assertCount(1, self::cachedRows());

        self::assertTrue($this->pdo->beginTransaction());

        $fresh_row = self::databaseRow(
            '2026-01-01 12:00:00'
        );

        $this->pdo->next_rows = [$fresh_row];

        $fresh = ProjectedRecord::findOneForUpdate([
            'id' => 42
        ]);

        self::assertNotNull($fresh);
        self::assertSame($fresh_row, $fresh->toArray());

        self::assertCount(2, $this->pdo->queries);
        self::assertSame([], self::cachedRows());

        $this->pdo->next_rows = [];

        self::assertNull(
            ProjectedRecord::findOneForUpdate([
                'id' => 42
            ])
        );

        self::assertCount(3, $this->pdo->queries);
        self::assertSame([], self::cachedRows());

        $this->pdo->next_rows = [$fresh_row];

        $repeated = ProjectedRecord::findOneForUpdate([
            'id' => 42
        ]);

        self::assertNotNull($repeated);

        self::assertSame(
            $fresh_row,
            $repeated->toArray()
        );

        self::assertCount(4, $this->pdo->queries);
        self::assertSame([], self::cachedRows());

        self::assertTrue($this->pdo->rollBack());

        $final_row = self::databaseRow(
            '2026-01-01 13:00:00'
        );

        $this->pdo->next_rows = [$final_row];

        $after_transaction = ProjectedRecord::findOne([
            'id' => 42
        ]);

        self::assertNotNull($after_transaction);

        self::assertSame(
            $final_row,
            $after_transaction->toArray()
        );

        self::assertCount(5, $this->pdo->queries);

        self::assertSame(
            self::SELECT_SQL . ' WHERE `id` = :id LIMIT 1',
            $this->pdo->lastSql()
        );

        self::assertCount(1, self::cachedRows());
    }

    /**
     * Verify that locking reads participate in a managed
     * transaction and preserve its original PDO connection.
     */
    public function testManagedTransactionSupportsLockingReads(): void {
        $result = ODB::transaction(function (PDO $outer): int {
            self::assertSame($this->pdo, $outer);

            $this->pdo->next_rows = [
                self::databaseRow()
            ];

            return ODB::transaction(
                static function (PDO $inner) use ($outer): int {
                    self::assertSame($outer, $inner);
                    self::assertTrue($inner->inTransaction());

                    $record = ProjectedRecord::findOneForUpdate([
                        'id' => 42
                    ]);

                    self::assertNotNull($record);
                    self::assertSame(42, $record->id);

                    self::assertSame([], self::cachedRows());

                    return 42;
                }
            );
        });

        self::assertSame(42, $result);

        self::assertSame(
            self::SELECT_SQL . ' WHERE `id` = :id LIMIT 1 FOR UPDATE',
            $this->pdo->lastSql()
        );

        self::assertCount(1, $this->pdo->queries);

        self::assertSame(
            1,
            $this->pdo->begin_transaction_calls
        );

        self::assertSame(
            1,
            $this->pdo->commit_calls
        );

        self::assertSame(
            0,
            $this->pdo->rollback_calls
        );

        self::assertFalse($this->pdo->inTransaction());
        self::assertSame([], self::cachedRows());
    }

    /**
     * Provide locking read failure stages.
     *
     * @return array<string, array{bool}>
     */
    public static function failureStages(): array {
        return [
            'prepare failure' => [true],
            'execute failure' => [false]
        ];
    }

    /**
     * Verify that a locking read failure does not finalize
     * an externally managed transaction.
     */
    #[DataProvider('failureStages')]
    public function testExternalTransactionRetainsOwnershipOnFailure(
        bool $prepare_failure
    ): void {
        self::assertTrue($this->pdo->beginTransaction());

        if ($prepare_failure) {
            $this->pdo->next_prepare_result = false;
        } else {
            $this->pdo->next_execute_result = false;
        }

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'ORM SELECT could not be executed.'
        );

        try {
            ProjectedRecord::findOneForUpdate([
                'id' => 42
            ]);
        } finally {
            self::assertTrue(
                $this->pdo->inTransaction()
            );

            self::assertCount(1, $this->pdo->queries);
            self::assertSame([], self::cachedRows());

            self::assertSame(
                0,
                $this->pdo->commit_calls
            );

            self::assertSame(
                0,
                $this->pdo->rollback_calls
            );
        }
    }

    /**
     * Verify that a locking read failure triggers rollback
     * when propagated through a managed transaction.
     */
    public function testManagedTransactionRollsBackOnLockingReadFailure(): void {
        $this->pdo->next_execute_result = false;

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'ORM SELECT could not be executed.'
        );

        try {
            ODB::transaction(
                static function (PDO $pdo): void {
                    ProjectedRecord::findOneForUpdate([
                        'id' => 42
                    ]);
                }
            );
        } finally {
            self::assertFalse(
                $this->pdo->inTransaction()
            );

            self::assertSame(
                1,
                $this->pdo->begin_transaction_calls
            );

            self::assertSame(
                0,
                $this->pdo->commit_calls
            );

            self::assertSame(
                1,
                $this->pdo->rollback_calls
            );

            self::assertCount(1, $this->pdo->queries);
            self::assertSame([], self::cachedRows());
        }
    }
}

<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;
use WeakReference;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelResultsCacheContextTest extends TestCase {
    private TemporaryProject $project;
    private OConfig $config;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    /**
     * Install an isolated framework context and connection.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists(
            'core',
            $GLOBALS
        );

        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_timezone = date_default_timezone_get();

        $this->project = new TemporaryProject();

        $this->config = new OConfig(
            $this->project->getBasePath()
        );

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $this->config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        date_default_timezone_set('UTC');

        OModel::invalidateResultsCache();
    }

    /**
     * Restore the original framework context.
     *
     * @return void
     */
    protected function tearDown(): void {
        OModel::invalidateResultsCache();

        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        date_default_timezone_set(
            $this->previous_timezone
        );

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Create a synthetic database row.
     *
     * @param string $label Record label.
     *
     * @return array<string, mixed> Database row.
     */
    private function databaseRow(string $label): array {
        return [
            'id' => 7,
            'label' => $label,
            'created_at' => '2026-12-23 10:34:12',
            'updated_at' => '2026-12-23 10:34:12'
        ];
    }

    /**
     * Change the active PDO connection.
     *
     * @param SqlContractPDO $pdo New active connection.
     *
     * @return void
     */
    private function useConnection(SqlContractPDO $pdo): void {
        $GLOBALS['core']->db_container =
            new SqlContractConnectionContainer($pdo);
    }

    /**
     * Read a record through the selected ORM operation.
     *
     * @param string $operation Read operation.
     *
     * @return Record|null Hydrated record.
     */
    private function read(string $operation): ?Record {
        return match ($operation) {
            'findOne' => Record::findOne(['id' => 7]),
            'all' => Record::all()[0] ?? null
        };
    }

    /**
     * Inspect cached result rows for internal assertions.
     *
     * @return array<string, list<array<string, mixed>>> Cached rows.
     */
    private function cachedRows(): array {
        $property = new ReflectionProperty(
            OModel::class,
            'results_cache'
        );

        return $property->getValue();
    }

    /**
     * Verify that switching connections invalidates previous
     * query results, even for identical model queries.
     *
     * @return void
     */
    public function testConnectionsAreIsolated(): void {
        $first = $this->pdo;
        $second = new SqlContractPDO();

        $first->next_rows = [
            $this->databaseRow('Connection A')
        ];

        self::assertSame(
            'Connection A',
            Record::findOne(['id' => 7])?->label
        );

        $this->useConnection($second);

        $second->next_rows = [
            $this->databaseRow('Connection B')
        ];

        self::assertSame(
            'Connection B',
            Record::findOne(['id' => 7])?->label
        );

        self::assertSame(
            'Connection B',
            Record::findOne(['id' => 7])?->label
        );

        self::assertCount(1, $second->queries);

        $this->useConnection($first);

        $first->next_rows = [
            $this->databaseRow('Updated connection A')
        ];

        self::assertSame(
            'Updated connection A',
            Record::findOne(['id' => 7])?->label
        );

        self::assertCount(2, $first->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Provide framework context replacement operations.
     *
     * @return array<string, array{string}> Context changes.
     */
    public static function contextChanges(): array {
        return [
            'framework context' => ['core'],
            'configuration instance' => ['config']
        ];
    }

    /**
     * Verify that changing the framework context or
     * configuration invalidates results even when PDO
     * remains the same.
     *
     * @param string $context Context to replace.
     *
     * @return void
     */
    #[DataProvider('contextChanges')]
    public function testApplicationContextChangesInvalidateResults(
        string $context
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Old context')
        ];

        self::assertSame(
            'Old context',
            Record::findOne(['id' => 7])?->label
        );

        if ($context === 'core') {
            $GLOBALS['core'] = (object) [
                'config' => $this->config,
                'db_container' =>
                new SqlContractConnectionContainer(
                    $this->pdo
                )
            ];
        } else {
            $GLOBALS['core']->config = new OConfig(
                $this->project->getBasePath()
            );
        }

        $this->pdo->next_rows = [
            $this->databaseRow('New context')
        ];

        self::assertSame(
            'New context',
            Record::findOne(['id' => 7])?->label
        );

        self::assertCount(2, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Verify that the result cache does not keep an otherwise
     * unused PDO connection alive.
     *
     * @return void
     */
    public function testCacheDoesNotKeepConnectionAlive(): void {
        $temporary = new SqlContractPDO();

        $this->useConnection($temporary);

        $temporary->next_rows = [
            $this->databaseRow('Temporary connection')
        ];

        self::assertSame(
            'Temporary connection',
            Record::all()[0]->label
        );

        $reference = WeakReference::create(
            $temporary
        );

        $this->useConnection($this->pdo);

        unset($temporary);

        self::assertNull(
            $reference->get()
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Current connection')
        ];

        self::assertSame(
            'Current connection',
            Record::all()[0]->label
        );

        self::assertCount(1, $this->pdo->queries);
    }

    /**
     * Provide query and transaction completion combinations.
     *
     * @return array<string, array{string, string}> Scenarios.
     */
    public static function transactionScenarios(): array {
        return [
            'findOne commit' => ['findOne', 'commit'],
            'findOne rollback' => ['findOne', 'rollBack'],
            'all commit' => ['all', 'commit'],
            'all rollback' => ['all', 'rollBack']
        ];
    }

    /**
     * Verify that transactional reads neither reuse nor
     * populate the result cache.
     *
     * @param string $operation Read operation.
     * @param string $completion Transaction completion method.
     *
     * @return void
     */
    #[DataProvider('transactionScenarios')]
    public function testTransactionalReadsNeverUseOrPopulateCache(
        string $operation,
        string $completion
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Before transaction')
        ];

        self::assertSame(
            'Before transaction',
            $this->read($operation)?->label
        );

        self::assertCount(1, $this->cachedRows());

        self::assertTrue(
            $this->pdo->beginTransaction()
        );

        $this->pdo->next_rows = [
            $this->databaseRow('First transactional value')
        ];

        self::assertSame(
            'First transactional value',
            $this->read($operation)?->label
        );

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Second transactional value')
        ];

        self::assertSame(
            'Second transactional value',
            $this->read($operation)?->label
        );

        self::assertSame([], $this->cachedRows());

        $expected = match ($completion) {
            'commit' => 'Second transactional value',
            'rollBack' => 'Before transaction'
        };

        if ($completion === 'commit') {
            self::assertTrue(
                $this->pdo->commit()
            );
        } else {
            self::assertTrue(
                $this->pdo->rollBack()
            );
        }

        $this->pdo->next_rows = [
            $this->databaseRow($expected)
        ];

        self::assertSame(
            $expected,
            $this->read($operation)?->label
        );

        self::assertSame(
            $expected,
            $this->read($operation)?->label
        );

        self::assertCount(4, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Provide ORM operations that do not populate result rows.
     *
     * @return array<string, array{string}> Operations.
     */
    public static function transactionObservationOperations(): array {
        return [
            'count' => ['count'],
            'unchanged save' => ['save']
        ];
    }

    /**
     * Verify that other ORM operations also invalidate existing
     * result rows when they observe an active transaction.
     *
     * @param string $operation ORM operation.
     *
     * @return void
     */
    #[DataProvider('transactionObservationOperations')]
    public function testOtherOrmOperationsObserveTransactions(
        string $operation
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Original value')
        ];

        $record = Record::findOne(['id' => 7]);

        self::assertNotNull($record);
        self::assertCount(1, $this->cachedRows());

        self::assertTrue(
            $this->pdo->beginTransaction()
        );

        if ($operation === 'count') {
            Record::count();
        } else {
            self::assertTrue($record->save());
        }

        self::assertSame([], $this->cachedRows());

        self::assertTrue(
            $this->pdo->commit()
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Fresh value')
        ];

        self::assertSame(
            'Fresh value',
            Record::findOne(['id' => 7])?->label
        );

        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Provide query preparation and execution failure scenarios.
     *
     * @return array<string, array{string, string}> Scenarios.
     */
    public static function queryFailureScenarios(): array {
        return [
            'findOne prepare failure' => [
                'findOne',
                'prepare'
            ],
            'findOne execute failure' => [
                'findOne',
                'execute'
            ],
            'all prepare failure' => [
                'all',
                'prepare'
            ],
            'all execute failure' => [
                'all',
                'execute'
            ]
        ];
    }

    /**
     * Verify that failed SQL queries never populate the cache.
     *
     * @param string $operation Read operation.
     * @param string $failure_stage Simulated failure stage.
     *
     * @return void
     */
    #[DataProvider('queryFailureScenarios')]
    public function testFailedQueriesAreNotCached(
        string $operation,
        string $failure_stage
    ): void {
        if ($failure_stage === 'prepare') {
            $this->pdo->next_prepare_result = false;
        } else {
            $this->pdo->next_execute_result = false;
        }

        $failure = null;

        try {
            $this->read($operation);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(
            RuntimeException::class,
            $failure
        );

        self::assertSame(
            'ORM SELECT could not be executed.',
            $failure->getMessage()
        );

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Successful retry')
        ];

        self::assertSame(
            'Successful retry',
            $this->read($operation)?->label
        );

        self::assertCount(2, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Verify that invalid database rows are not cached when
     * model hydration fails.
     *
     * @return void
     */
    public function testFailedHydrationIsNotCached(): void {
        $invalid_row = $this->databaseRow(
            'Invalid record'
        );

        $invalid_row['id'] = null;

        $this->pdo->next_rows = [
            $invalid_row
        ];

        $failure = null;

        try {
            Record::all();
        } catch (InvalidArgumentException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(
            InvalidArgumentException::class,
            $failure
        );

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Valid record')
        ];

        $records = Record::all();

        self::assertCount(1, $records);
        self::assertSame('Valid record', $records[0]->label);
        self::assertCount(2, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }
}

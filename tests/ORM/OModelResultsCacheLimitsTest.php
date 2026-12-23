<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use InvalidArgumentException;
use ReflectionProperty;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelResultsCacheLimitsTest extends TestCase {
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
            'db_container' =>
            new SqlContractConnectionContainer(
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
     * Build a synthetic database row.
     *
     * @param string $label Record label.
     * @param int $id Record identifier.
     *
     * @return array<string, mixed> Database row.
     */
    private function databaseRow(
        string $label,
        int $id = 7
    ): array {
        return [
            'id' => $id,
            'label' => $label,
            'created_at' => '2026-12-23 10:34:12',
            'updated_at' => '2026-12-23 10:34:12'
        ];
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
     * Read a record using the selected cache policy.
     *
     * @param string $operation ORM operation.
     * @param bool|null $cache Per-query cache policy.
     *
     * @return Record|null Hydrated record.
     */
    private function read(
        string $operation,
        ?bool $cache = null
    ): ?Record {
        $options = $cache === null
            ? []
            : ['cache' => $cache];

        return match ($operation) {
            'findOne' => $cache === false
                ? Record::findOneFresh(['id' => 7])
                : Record::findOne(['id' => 7]),

            'where' => Record::where(
                ['id' => 7],
                $options
            )[0] ?? null,

            'where-empty' => Record::where(
                [],
                $options
            )[0] ?? null,

            'all' => Record::all(
                $options
            )[0] ?? null
        };
    }

    /**
     * Provide ORM operations supporting fresh reads.
     *
     * @return array<string, array{string}> Read operations.
     */
    public static function freshReadOperations(): array {
        return [
            'findOneFresh' => ['findOne'],
            'where' => ['where'],
            'where without conditions' => ['where-empty'],
            'all' => ['all']
        ];
    }

    /**
     * Verify that fresh reads invalidate previous results,
     * bypass the cache and do not populate it.
     *
     * @param string $operation Read operation.
     *
     * @return void
     */
    #[DataProvider('freshReadOperations')]
    public function testFreshQueriesInvalidateResults(
        string $operation
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached value')
        ];

        self::assertSame(
            'Cached value',
            $this->read($operation)?->label
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Other cached record', 8)
        ];

        Record::where(['id' => 8]);

        self::assertCount(2, $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Fresh value')
        ];

        self::assertSame(
            'Fresh value',
            $this->read($operation, false)?->label
        );

        self::assertSame([], $this->cachedRows());
        self::assertCount(3, $this->pdo->queries);

        self::assertTrue(
            $this->config->getOrmResultsCacheEnabled()
        );

        $this->pdo->next_rows = [
            $this->databaseRow('New cached value')
        ];

        self::assertSame(
            'New cached value',
            $this->read($operation)?->label
        );

        self::assertSame(
            'New cached value',
            $this->read($operation)?->label
        );

        self::assertCount(4, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Provide query methods accepting explicit cache options.
     *
     * @return array<string, array{string}> Query methods.
     */
    public static function explicitCacheOperations(): array {
        return [
            'where' => ['where'],
            'all' => ['all']
        ];
    }

    /**
     * Verify that explicit cache permission and default cache
     * permission share the same query cache entry.
     *
     * @param string $operation Query operation.
     *
     * @return void
     */
    #[DataProvider('explicitCacheOperations')]
    public function testExplicitCacheTrueSharesDefaultEntry(
        string $operation
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached result')
        ];

        self::assertSame(
            'Cached result',
            $this->read($operation)?->label
        );

        self::assertSame(
            'Cached result',
            $this->read($operation, true)?->label
        );

        self::assertCount(1, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Provide contexts where result caching is prohibited.
     *
     * @return array<string, array{string}> Contexts.
     */
    public static function prohibitedCacheContexts(): array {
        return [
            'globally disabled' => ['disabled'],
            'active transaction' => ['transaction']
        ];
    }

    /**
     * Verify that per-query cache permission cannot override
     * a disabled global policy or an active transaction.
     *
     * @param string $context Prohibited cache context.
     *
     * @return void
     */
    #[DataProvider('prohibitedCacheContexts')]
    public function testQueryCachePermissionCannotOverridePolicy(
        string $context
    ): void {
        if ($context === 'disabled') {
            $this->config->setOrmResultsCacheEnabled(false);
        } else {
            $this->pdo->beginTransaction();
        }

        $this->pdo->next_rows = [
            $this->databaseRow('First value')
        ];

        self::assertSame(
            'First value',
            $this->read('all', true)?->label
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Second value')
        ];

        self::assertSame(
            'Second value',
            $this->read('all', true)?->label
        );

        self::assertCount(2, $this->pdo->queries);
        self::assertSame([], $this->cachedRows());

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * Provide invalid per-query cache option values.
     *
     * @return array<string, array{mixed}> Invalid values.
     */
    public static function invalidCacheOptions(): array {
        return [
            'null' => [null],
            'zero' => [0],
            'one' => [1],
            'string' => ['false'],
            'array' => [[]]
        ];
    }

    /**
     * Verify strict validation of per-query cache options.
     *
     * @param mixed $value Invalid cache option.
     *
     * @return void
     */
    #[DataProvider('invalidCacheOptions')]
    public function testInvalidCacheOptionsAreRejected(
        mixed $value
    ): void {
        $this->expectException(
            InvalidArgumentException::class
        );

        Record::all([
            'cache' => $value
        ]);
    }

    /**
     * Verify that the result cache evicts the oldest entry
     * rather than growing beyond its configured capacity.
     *
     * @return void
     */
    public function testEntriesAreEvictedInInsertionOrder(): void {
        $this->config->setOrmResultsCacheMaxEntries(2);

        $this->pdo->next_rows = [
            $this->databaseRow('Record A', 1)
        ];

        self::assertSame(
            'Record A',
            Record::findOne(['id' => 1])?->label
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Record B', 2)
        ];

        self::assertSame(
            'Record B',
            Record::findOne(['id' => 2])?->label
        );

        self::assertCount(2, $this->cachedRows());

        self::assertSame(
            'Record A',
            Record::findOne(['id' => 1])?->label
        );

        self::assertCount(2, $this->pdo->queries);

        $this->pdo->next_rows = [
            $this->databaseRow('Record C', 3)
        ];

        self::assertSame(
            'Record C',
            Record::findOne(['id' => 3])?->label
        );

        self::assertCount(2, $this->cachedRows());

        self::assertSame(
            'Record B',
            Record::findOne(['id' => 2])?->label
        );

        self::assertCount(3, $this->pdo->queries);

        $this->pdo->next_rows = [
            $this->databaseRow('Updated record A', 1)
        ];

        self::assertSame(
            'Updated record A',
            Record::findOne(['id' => 1])?->label
        );

        self::assertCount(4, $this->pdo->queries);
        self::assertCount(2, $this->cachedRows());
    }

    /**
     * Verify that oversized results are returned normally
     * without being retained in the cache.
     *
     * @return void
     */
    public function testOversizedResultsAreNotCached(): void {
        $this->config->setOrmResultsCacheMaxEntryBytes(1024);

        $rows = [
            $this->databaseRow('Record A', 1),
            $this->databaseRow('Record B', 2),
            $this->databaseRow('Record C', 3)
        ];

        $this->pdo->next_rows = $rows;

        self::assertCount(
            3,
            Record::all()
        );

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = $rows;

        self::assertCount(
            3,
            Record::all()
        );

        self::assertSame([], $this->cachedRows());
        self::assertCount(2, $this->pdo->queries);

        $this->pdo->next_rows = [
            $this->databaseRow('Small result')
        ];

        $records = Record::all();

        self::assertCount(1, $records);
        self::assertSame('Small result', $records[0]->label);

        self::assertCount(1, $this->cachedRows());
        self::assertCount(3, $this->pdo->queries);
    }

    /**
     * Verify that even empty results respect the cache
     * entry byte budget.
     *
     * @return void
     */
    public function testEmptyResultsRespectEntryBudget(): void {
        $this->config->setOrmResultsCacheMaxEntryBytes(1);

        self::assertSame([], Record::all());
        self::assertSame([], Record::all());

        self::assertCount(2, $this->pdo->queries);
        self::assertSame([], $this->cachedRows());
    }

    /**
     * Verify that changing cache limits immediately
     * invalidates existing result rows.
     *
     * @return void
     */
    public function testChangingLimitsInvalidatesResults(): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached value')
        ];

        Record::all();

        self::assertCount(1, $this->cachedRows());

        $this->config->setOrmResultsCacheMaxEntries(2);

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Cached again')
        ];

        Record::all();

        self::assertCount(1, $this->cachedRows());

        $this->config->setOrmResultsCacheMaxEntryBytes(1024);

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Current cached value')
        ];

        Record::all();

        $this->config->setOrmResultsCacheMaxEntryBytes(1024);

        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Verify that repeated distinct queries cannot grow the
     * result cache beyond its configured entry capacity.
     *
     * @return void
     */
    public function testManyDistinctQueriesRemainBounded(): void {
        $this->config->setOrmResultsCacheMaxEntries(8);

        for ($id = 1; $id <= 256; $id++) {
            $this->pdo->next_rows = [
                $this->databaseRow(
                    "Record {$id}",
                    $id
                )
            ];

            $record = Record::findOne([
                'id' => $id
            ]);

            self::assertNotNull($record);
            self::assertSame($id, $record->id);

            self::assertLessThanOrEqual(
                8,
                count($this->cachedRows())
            );

            /*
			 * Avoid accumulating SQL-spy allocations while
			 * testing the result cache capacity.
			 */
            $this->pdo->queries = [];
            $this->pdo->statements = [];
        }

        self::assertCount(8, $this->cachedRows());
    }
}

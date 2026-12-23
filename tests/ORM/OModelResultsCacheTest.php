<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Beta\Record as LegacyRecord;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class OModelResultsCacheTest extends TestCase {
    private TemporaryProject $project;
    private OConfig $config;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    /**
     * Install an isolated framework context and SQL-spy connection.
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
     * Restore the original framework context and remove test data.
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
     * Read records through one of the public ORM query methods.
     *
     * @param string $operation Read operation.
     *
     * @return list<Record> Hydrated model instances.
     */
    private function read(string $operation): array {
        if ($operation === 'findOne') {
            $record = Record::findOne([
                'id' => 7
            ]);

            return $record === null
                ? []
                : [$record];
        }

        return match ($operation) {
            'where' => Record::where([
                'id' => 7
            ]),
            'where-empty' => Record::where([]),
            'all' => Record::all()
        };
    }

    /**
     * Inspect cached result rows for internal contract assertions.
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
     * Inspect cached schema metadata for internal contract assertions.
     *
     * @return array<class-string, array<string, mixed>> Cached schemas.
     */
    private function cachedSchemas(): array {
        $property = new ReflectionProperty(
            OModel::class,
            'schema_cache'
        );

        return $property->getValue();
    }

    /**
     * Provide ORM result-producing read operations.
     *
     * @return array<string, array{string}> Read operation names.
     */
    public static function readOperations(): array {
        return [
            'findOne' => ['findOne'],
            'where' => ['where'],
            'where without conditions' => ['where-empty'],
            'all' => ['all']
        ];
    }

    /**
     * Preserve legacy result caching while returning independent
     * hydrated model instances.
     *
     * @param string $operation Read operation.
     *
     * @return void
     */
    #[DataProvider('readOperations')]
    public function testEnabledCachePreservesLegacyBehavior(
        string $operation
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Original database value')
        ];

        $first = $this->read($operation);

        self::assertCount(1, $first);
        self::assertCount(1, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());

        $first[0]->label = 'Local unsaved value';

        $this->pdo->next_rows = [
            $this->databaseRow('New database value')
        ];

        $second = $this->read($operation);

        self::assertCount(1, $second);
        self::assertCount(1, $this->pdo->queries);

        self::assertNotSame(
            $first[0],
            $second[0]
        );

        self::assertSame(
            'Original database value',
            $second[0]->label
        );
    }

    /**
     * Verify that disabled caching always queries PDO and never
     * stores result rows.
     *
     * @param string $operation Read operation.
     *
     * @return void
     */
    #[DataProvider('readOperations')]
    public function testDisabledCacheAlwaysQueriesDatabase(
        string $operation
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached value')
        ];

        $this->read($operation);

        self::assertCount(1, $this->cachedRows());

        $this->config->setOrmResultsCacheEnabled(false);

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('First fresh value')
        ];

        $first = $this->read($operation);

        self::assertCount(1, $first);
        self::assertSame('First fresh value', $first[0]->label);
        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('Second fresh value')
        ];

        $second = $this->read($operation);

        self::assertCount(1, $second);
        self::assertSame('Second fresh value', $second[0]->label);
        self::assertSame([], $this->cachedRows());

        self::assertCount(3, $this->pdo->queries);
    }

    /**
     * Verify that cached empty results are invalidated when
     * result caching is disabled.
     *
     * @return void
     */
    public function testDisabledCacheDoesNotReuseEmptyResults(): void {
        self::assertNull(
            Record::findOne(['id' => 7])
        );

        $this->pdo->next_rows = [
            $this->databaseRow('New record')
        ];

        self::assertNull(
            Record::findOne(['id' => 7])
        );

        self::assertCount(1, $this->pdo->queries);

        $this->config->setOrmResultsCacheEnabled(false);

        $record = Record::findOne(['id' => 7]);

        self::assertNotNull($record);
        self::assertSame('New record', $record->label);
        self::assertCount(2, $this->pdo->queries);
        self::assertSame([], $this->cachedRows());
    }

    /**
     * Prevent stale entries from surviving a configuration
     * transition even when no queries occur in disabled mode.
     *
     * @return void
     */
    public function testReenablingCacheStartsWithEmptyResults(): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Old value')
        ];

        $original = Record::findOne(['id' => 7]);

        self::assertNotNull($original);
        self::assertSame('Old value', $original->label);

        $this->config->setOrmResultsCacheEnabled(false);
        $this->config->setOrmResultsCacheEnabled(true);

        self::assertSame([], $this->cachedRows());

        $this->pdo->next_rows = [
            $this->databaseRow('New value')
        ];

        $fresh = Record::findOne(['id' => 7]);

        self::assertNotNull($fresh);
        self::assertSame('New value', $fresh->label);

        $cached = Record::findOne(['id' => 7]);

        self::assertNotNull($cached);
        self::assertSame('New value', $cached->label);

        self::assertCount(2, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Verify that setting the same cache policy is idempotent.
     *
     * @return void
     */
    public function testUnchangedCachePolicyPreservesResults(): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached value')
        ];

        Record::all();

        $this->config->setOrmResultsCacheEnabled(true);

        $records = Record::all();

        self::assertCount(1, $records);
        self::assertSame('Cached value', $records[0]->label);
        self::assertCount(1, $this->pdo->queries);
        self::assertCount(1, $this->cachedRows());
    }

    /**
     * Verify that explicit invalidation clears results belonging
     * to every model without discarding schema metadata.
     *
     * @return void
     */
    public function testPublicInvalidationClearsAllModelResults(): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Old value')
        ];

        Record::all();
        LegacyRecord::all();

        self::assertCount(2, $this->pdo->queries);
        self::assertCount(2, $this->cachedRows());

        $schemas = $this->cachedSchemas();

        self::assertArrayHasKey(
            Record::class,
            $schemas
        );

        self::assertArrayHasKey(
            LegacyRecord::class,
            $schemas
        );

        Record::invalidateResultsCache();

        self::assertSame([], $this->cachedRows());
        self::assertSame($schemas, $this->cachedSchemas());

        $this->pdo->next_rows = [
            $this->databaseRow('New value')
        ];

        $records = Record::all();

        self::assertCount(1, $records);
        self::assertSame('New value', $records[0]->label);

        LegacyRecord::all();

        self::assertCount(4, $this->pdo->queries);
        self::assertCount(2, $this->cachedRows());
    }

    /**
     * Verify that changing the result cache policy preserves
     * the existing schema metadata cache.
     *
     * @return void
     */
    public function testCachePolicyChangesPreserveSchemaMetadata(): void {
        new Record();

        $schemas = $this->cachedSchemas();

        $this->config->setOrmResultsCacheEnabled(false);

        self::assertSame(
            $schemas,
            $this->cachedSchemas()
        );

        $this->config->setOrmResultsCacheEnabled(true);

        self::assertSame(
            $schemas,
            $this->cachedSchemas()
        );
    }

    /**
     * Verify that count queries remain uncached under both
     * result cache policies.
     *
     * @return void
     */
    public function testCountRemainsUncached(): void {
        Record::count();
        Record::count();

        self::assertCount(2, $this->pdo->queries);
        self::assertSame([], $this->cachedRows());

        $this->config->setOrmResultsCacheEnabled(false);

        Record::count(['id' => 7]);
        Record::count(['id' => 7]);

        self::assertCount(4, $this->pdo->queries);
        self::assertSame([], $this->cachedRows());
    }
}

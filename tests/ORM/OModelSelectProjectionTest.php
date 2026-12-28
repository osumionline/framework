<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use PDO;
use InvalidArgumentException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\ProjectedRecord;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelSelectProjectionTest extends TestCase {
    private const string PARTIAL_SELECT =
    'SELECT `id`, `created_at`, `updated_at` FROM `orm_contract_records`';

    private const string COMPLETE_SELECT =
    'SELECT `id`, `label`, `created_at`, `updated_at` FROM `orm_contract_records`';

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
            'db_container' => new SqlContractConnectionContainer($this->pdo)
        ];

        date_default_timezone_set('UTC');

        OModel::invalidateResultsCache();
    }

    /**
     * Restore the original framework context and remove test data.
     */
    protected function tearDown(): void {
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

    /**
     * Build a synthetic row containing only the projected fields.
     *
     * @return array{id: int, created_at: string, updated_at: string}
     */
    private function projectedRow(): array {
        return [
            'id' => 7,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 11:00:00'
        ];
    }

    /**
     * Provide all ORM result-producing read paths.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function readOperations(): array {
        return [
            'findOne' => [
                'findOne',
                ' WHERE `id` = :id LIMIT 1',
                true
            ],
            'findOneFresh' => [
                'findOneFresh',
                ' WHERE `id` = :id LIMIT 1',
                true
            ],
            'where' => [
                'where',
                ' WHERE `id` = :id ORDER BY `id` DESC LIMIT 2 OFFSET 0',
                true
            ],
            'where without conditions' => [
                'where-empty',
                '',
                false
            ],
            'all' => [
                'all',
                '',
                false
            ]
        ];
    }

    /**
     * Verify that every read path selects only the declared fields.
     *
     * @param string $operation Read operation.
     * @param string $suffix Expected SQL suffix.
     * @param bool $has_condition Whether the query binds a condition.
     */
    #[DataProvider('readOperations')]
    public function testProjectedReadPaths(
        string $operation,
        string $suffix,
        bool $has_condition
    ): void {
        $this->pdo->next_rows = [$this->projectedRow()];

        $models = match ($operation) {
            'findOne' => [
                ProjectedRecord::findOne(['id' => 7])
            ],
            'findOneFresh' => [
                ProjectedRecord::findOneFresh(['id' => 7])
            ],
            'where' => ProjectedRecord::where(
                ['id' => 7],
                [
                    'order_by' => 'id#DESC',
                    'limit' => 2,
                    'offset' => 0
                ]
            ),
            'where-empty' => ProjectedRecord::where([]),
            'all' => ProjectedRecord::all()
        };

        self::assertCount(1, $models);
        self::assertInstanceOf(ProjectedRecord::class, $models[0]);

        self::assertSame(
            $this->projectedRow(),
            $models[0]->toArray()
        );

        self::assertSame(
            self::PARTIAL_SELECT . $suffix,
            $this->pdo->lastSql()
        );

        self::assertCount(1, $this->pdo->queries);

        self::assertSame(
            $has_condition ? [':id' => 7] : [],
            $this->pdo->statements[0]->bound
        );

        self::assertSame(
            $has_condition ? [':id' => PDO::PARAM_INT] : [],
            $this->pdo->statements[0]->bound_types
        );
    }

    /**
     * Verify that projection and result caches remain isolated
     * between model classes sharing the same physical table.
     */
    public function testProjectionsAndCachedRowsAreSeparatedByModel(): void {
        $this->pdo->next_rows = [$this->projectedRow()];

        $partial = ProjectedRecord::all();

        $this->pdo->next_rows = [
            [
                ...$this->projectedRow(),
                'label' => 'Complete record'
            ]
        ];

        $complete = Record::all();

        self::assertCount(1, $partial);
        self::assertCount(1, $complete);

        self::assertSame(7, $partial[0]->id);
        self::assertSame('Complete record', $complete[0]->label);

        self::assertArrayNotHasKey('label', $partial[0]->toArray());

        self::assertSame(
            [
                self::PARTIAL_SELECT,
                self::COMPLETE_SELECT
            ],
            $this->pdo->queries
        );

        $partial[0]->id = 99;
        $complete[0]->label = 'Modified instance';

        $cached_partial = ProjectedRecord::all();
        $cached_complete = Record::all();

        self::assertCount(1, $cached_partial);
        self::assertCount(1, $cached_complete);

        self::assertCount(2, $this->pdo->queries);

        self::assertNotSame($partial[0], $cached_partial[0]);
        self::assertNotSame($complete[0], $cached_complete[0]);

        self::assertSame(7, $cached_partial[0]->id);
        self::assertSame(
            'Complete record',
            $cached_complete[0]->label
        );

        OModel::invalidateResultsCache();

        $this->pdo->next_rows = [$this->projectedRow()];

        $after_invalidation = ProjectedRecord::all();

        self::assertCount(1, $after_invalidation);
        self::assertCount(3, $this->pdo->queries);

        self::assertSame(
            self::PARTIAL_SELECT,
            $this->pdo->lastSql()
        );
    }

    /**
     * Verify that count queries do not use model projections.
     */
    public function testCountQueriesRemainUnchanged(): void {
        self::assertSame(0, ProjectedRecord::count());

        self::assertSame(
            'SELECT COUNT(*) as `num` FROM `orm_contract_records`',
            $this->pdo->lastSql()
        );

        self::assertSame(
            0,
            ProjectedRecord::count(['id' => 7])
        );

        self::assertSame(
            'SELECT COUNT(*) as `num` FROM `orm_contract_records` WHERE `id` = :id',
            $this->pdo->lastSql()
        );

        self::assertCount(2, $this->pdo->queries);

        self::assertSame(
            [':id' => 7],
            $this->pdo->statements[1]->bound
        );
    }

    /**
     * Provide operations that must reject undeclared model fields.
     *
     * @return array<string, array{string}>
     */
    public static function unknownFieldOperations(): array {
        return [
            'create' => ['create'],
            'from' => ['from'],
            'where' => ['where'],
            'count' => ['count']
        ];
    }

    /**
     * Verify that omitting a physical column does not relax validation
     * of explicitly supplied model fields or query conditions.
     *
     * @param string $operation Operation receiving an undeclared field.
     */
    #[DataProvider('unknownFieldOperations')]
    public function testOmittedPhysicalFieldRemainsUnknown(
        string $operation
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown model field 'label'.");

        try {
            match ($operation) {
                'create' => ProjectedRecord::create([
                    'label' => 'Unknown'
                ]),
                'from' => ProjectedRecord::from([
                    ...$this->projectedRow(),
                    'label' => 'Unknown'
                ]),
                'where' => ProjectedRecord::where([
                    'label' => 'Unknown'
                ]),
                'count' => ProjectedRecord::count([
                    'label' => 'Unknown'
                ])
            };
        } finally {
            self::assertSame([], $this->pdo->queries);
        }
    }
}

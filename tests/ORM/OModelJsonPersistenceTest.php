<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use PDO;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelJsonPersistenceTest extends TestCase {
    private TemporaryProject $project;
    private OConfig $config;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_timezone = date_default_timezone_get();

        $this->project = new TemporaryProject();

        $this->config = new OConfig(
            $this->project->getBasePath()
        );

        $this->config->setOrmTimestampPrecision(0);
        $this->config->setOrmResultsCacheEnabled(false);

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
     * @return array<string, array{string|null}>
     */
    public static function documentProvider(): array {
        return [
            'SQL null' => [null],
            'JSON null' => ['null'],
            'empty object' => ['{}'],
            'empty array' => ['[]'],
            'empty string' => ['""'],
            'boolean' => ['true'],
            'integer' => ['123'],
            'numeric string' => ['"123"'],
            'Unicode' => ['{"name":"é雪🚀"}'],
            'large integer' => ['18446744073709551615'],
            'exact decimal' => ['123456789.123456789'],
            'original whitespace' => [
                " \n{\"a\":1,\"b\":2}\t "
            ],
            'escaped content' => [
                '{"line":"\n\t\u0000"}'
            ]
        ];
    }

    /**
     * Create a synthetic persisted database row.
     *
     * @param int $id Record identifier.
     * @param string|null $payload Original JSON document.
     *
     * @return array<string, string|int|null>
     */
    private function row(
        int $id,
        ?string $payload
    ): array {
        return [
            'id' => $id,
            'payload' => $payload,
            'default_payload' => 'null',
            'hidden_payload' => '{"internal":true}',
            'label' => 'sample',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00'
        ];
    }

    /**
     * Verify the latest statement's JSON parameter binding.
     *
     * @param string|null $value Expected document.
     */
    private function assertPayloadBinding(
        ?string $value
    ): void {
        $statement = $this->pdo->statements[array_key_last($this->pdo->statements)];

        self::assertArrayHasKey(
            ':payload',
            $statement->bound
        );

        self::assertSame(
            $value,
            $statement->bound[':payload']
        );

        self::assertSame(
            $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR,
            $statement->bound_types[':payload']
        );
    }

    /**
     * Verify exact JSON INSERT and UPDATE parameter bindings.
     */
    #[DataProvider('documentProvider')]
    public function testInsertAndUpdateBindings(
        ?string $value
    ): void {
        $model = JsonPersistenceContractModel::create([
            'payload' => $value,
            'label' => 'sample'
        ]);

        self::assertTrue($model->save());

        self::assertSame(7, $model->id);
        self::assertSame($value, $model->payload);
        self::assertSame('null', $model->default_payload);

        self::assertStringStartsWith(
            'INSERT INTO `json_persistence_records`',
            $this->pdo->lastSql()
        );

        self::assertStringNotContainsString(
            'CAST(:payload AS BINARY)',
            $this->pdo->lastSql()
        );

        $this->assertPayloadBinding($value);

        $insert = $this->pdo->statements[0];

        self::assertSame(
            'null',
            $insert->bound[':default_payload']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $insert->bound_types[':default_payload']
        );

        $updated = $value === null ? 'null' : null;

        $model->payload = $updated;

        self::assertTrue($model->save());

        self::assertSame($updated, $model->payload);

        self::assertStringStartsWith(
            'UPDATE `json_persistence_records`',
            $this->pdo->lastSql()
        );

        self::assertStringContainsString(
            '`payload` = :payload',
            $this->pdo->lastSql()
        );

        $this->assertPayloadBinding($updated);

        self::assertCount(2, $this->pdo->queries);
    }

    /**
     * Formatting-only changes must be persisted.
     */
    public function testByteChangesTriggerUpdate(): void {
        $model = JsonPersistenceContractModel::from(
            $this->row(7, '{"a":1}')
        );

        self::assertTrue($model->save());
        self::assertCount(0, $this->pdo->queries);

        $model->payload = '{"a": 1} ';

        self::assertTrue($model->save());
        self::assertCount(1, $this->pdo->queries);

        $this->assertPayloadBinding('{"a": 1} ');

        self::assertTrue($model->save());
        self::assertCount(1, $this->pdo->queries);
    }

    /**
     * Verify JSON conditions in the latest SQL statement.
     *
     * @param string|null $value Expected document.
     */
    private function assertJsonCondition(
        ?string $value
    ): void {
        $statement = $this->pdo->statements[array_key_last($this->pdo->statements)];

        $sql = $this->pdo->lastSql();

        self::assertStringContainsString(
            '`label` = :label',
            $sql
        );

        self::assertSame(
            'sample',
            $statement->bound[':label']
        );

        if ($value === null) {
            self::assertStringContainsString(
                '`payload` IS NULL',
                $sql
            );

            self::assertArrayNotHasKey(
                ':payload',
                $statement->bound
            );

            self::assertStringNotContainsString(
                'CAST(`payload` AS BINARY)',
                $sql
            );

            return;
        }

        self::assertStringContainsString(
            'CAST(`payload` AS BINARY) = CAST(:payload AS BINARY)',
            $sql
        );

        $this->assertPayloadBinding($value);
    }

    /**
     * Verify all read paths and exact JSON hydration.
     */
    #[DataProvider('documentProvider')]
    public function testReadPathsPreserveDocuments(
        ?string $value
    ): void {
        $conditions = [
            'payload' => $value,
            'label' => 'sample'
        ];

        $operations = [
            'findOne' => static fn(): array => [
                JsonPersistenceContractModel::findOne(
                    $conditions
                )
            ],
            'findOneFresh' => static fn(): array => [
                JsonPersistenceContractModel::findOneFresh(
                    $conditions
                )
            ],
            'where' => static fn(): array =>
            JsonPersistenceContractModel::where(
                $conditions
            )
        ];

        foreach ($operations as $operation) {
            $this->pdo->next_rows = [
                $this->row(7, $value)
            ];

            $models = $operation();

            self::assertCount(1, $models);

            self::assertInstanceOf(
                JsonPersistenceContractModel::class,
                $models[0]
            );

            self::assertSame(
                $value,
                $models[0]->payload
            );

            $this->assertJsonCondition($value);
        }

        self::assertSame(
            0,
            JsonPersistenceContractModel::count(
                $conditions
            )
        );

        $this->assertJsonCondition($value);

        $this->pdo->next_rows = [
            $this->row(7, $value)
        ];

        $all = JsonPersistenceContractModel::all();

        self::assertCount(1, $all);

        self::assertSame(
            $value,
            $all[0]->payload
        );

        self::assertSame(
            'SELECT * FROM `json_persistence_records`',
            $this->pdo->lastSql()
        );

        self::assertCount(5, $this->pdo->queries);
    }

    /**
     * Verify lossless model serialization.
     */
    #[DataProvider('documentProvider')]
    public function testSerializationPreservesDocuments(
        ?string $value
    ): void {
        $model = JsonPersistenceContractModel::from(
            $this->row(7, $value)
        );

        self::assertSame(
            $value,
            $model->get('payload')
        );

        $array = $model->toArray();

        self::assertSame(
            $value,
            $array['payload']
        );

        self::assertSame(
            'null',
            $array['default_payload']
        );

        self::assertArrayNotHasKey(
            'hidden_payload',
            $array
        );

        $decoded = json_decode(
            $model->toJSON(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertIsArray($decoded);

        self::assertSame(
            $value,
            $decoded['payload']
        );

        self::assertSame(
            'null',
            $decoded['default_payload']
        );

        self::assertArrayNotHasKey(
            'hidden_payload',
            $decoded
        );
    }

    /**
     * Different JSON document representations must not
     * share a result cache entry.
     */
    public function testResultCacheSeparatesDocuments(): void {
        $this->config->setOrmResultsCacheEnabled(true);

        $values = [
            '{"a":1}',
            '{"a":1} ',
            '{"A":1}',
            'null',
            null
        ];

        foreach ($values as $index => $value) {
            $id = $index + 1;

            $this->pdo->next_rows = [
                $this->row($id, $value)
            ];

            $model = JsonPersistenceContractModel::findOne([
                'payload' => $value
            ]);

            self::assertInstanceOf(
                JsonPersistenceContractModel::class,
                $model
            );

            self::assertSame($id, $model->id);
            self::assertSame($value, $model->payload);
        }

        self::assertCount(
            count($values),
            $this->pdo->queries
        );

        foreach ($values as $index => $value) {
            $model = JsonPersistenceContractModel::findOne([
                'payload' => $value
            ]);

            self::assertInstanceOf(
                JsonPersistenceContractModel::class,
                $model
            );

            self::assertSame($index + 1, $model->id);
            self::assertSame($value, $model->payload);
        }

        self::assertCount(
            count($values),
            $this->pdo->queries
        );
    }

    /**
     * Invalid stored documents must not be hydrated.
     */
    public function testInvalidHydrationIsRejected(): void {
        $this->pdo->next_rows = [
            $this->row(7, '{"invalid":')
        ];

        $this->expectException(
            UnexpectedValueException::class
        );

        $this->expectExceptionMessage('payload');

        JsonPersistenceContractModel::findOne([
            'id' => 7
        ]);
    }

    /**
     * Invalid direct assignments must not reach PDO.
     */
    public function testInvalidWritesDoNotReachPdo(): void {
        $model = JsonPersistenceContractModel::create();

        $model->payload = '{"invalid":';

        try {
            $model->save();

            self::fail(
                'An invalid JSON document was accepted.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                'payload',
                $exception->getMessage()
            );
        }

        self::assertCount(0, $this->pdo->queries);
    }

    /**
     * Invalid query conditions must not reach PDO.
     */
    public function testInvalidConditionsDoNotReachPdo(): void {
        try {
            JsonPersistenceContractModel::where([
                'payload' => '{"invalid":'
            ]);

            self::fail(
                'An invalid JSON query value was accepted.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                'payload',
                $exception->getMessage()
            );
        }

        self::assertCount(0, $this->pdo->queries);
    }
}

final class JsonPersistenceContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(type: OField::JSON)]
    public ?string $payload = null;

    #[OField(
        type: OField::JSON,
        nullable: false,
        default: 'null'
    )]
    public ?string $default_payload = null;

    #[OField(type: OField::JSON, visible: false)]
    public ?string $hidden_payload = null;

    #[OField(type: OField::VARCHAR, max: 50)]
    public ?string $label = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    protected static function getTableName(): string {
        return 'json_persistence_records';
    }
}

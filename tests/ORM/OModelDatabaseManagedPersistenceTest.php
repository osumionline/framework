<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelDatabaseManagedPersistenceTest extends TestCase {
    private TemporaryProject $project;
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
     * Create a synthetic persisted database row.
     *
     * @return array<string, string|int|null>
     */
    private function row(): array {
        return [
            'id' => 7,
            'label' => 'original',
            'computed_amount' => '12.50',
            'computed_number' => '18446744073709551615',
            'managed_payload' => '{ "value": 1 }',
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00'
        ];
    }

    /**
     * Read a synthetic record using the normal results cache.
     */
    private function readModel(): DatabaseManagedWriteModel {
        $model = DatabaseManagedWriteModel::findOne([
            'id' => 7
        ]);

        self::assertInstanceOf(
            DatabaseManagedWriteModel::class,
            $model
        );

        return $model;
    }

    /**
     * Verify that the latest write excludes all managed fields.
     */
    private function assertManagedFieldsExcluded(): void {
        $sql = $this->pdo->lastSql();

        $statement = $this->pdo->statements[array_key_last($this->pdo->statements)];

        foreach (
            [
                'computed_amount',
                'computed_number',
                'managed_payload'
            ] as $field_name
        ) {
            self::assertStringNotContainsString(
                "`{$field_name}`",
                $sql
            );

            self::assertArrayNotHasKey(
                ":{$field_name}",
                $statement->bound
            );
        }
    }

    /**
     * Verify that database-managed values are unavailable after a write.
     */
    private function assertManagedValuesReset(
        DatabaseManagedWriteModel $model
    ): void {
        self::assertNull($model->computed_amount);
        self::assertNull($model->computed_number);
        self::assertNull($model->managed_payload);
    }

    /**
     * Verify that previously hydrated values have been preserved.
     */
    private function assertManagedValuesPreserved(
        DatabaseManagedWriteModel $model
    ): void {
        self::assertSame('12.50', $model->computed_amount);

        self::assertSame(
            '18446744073709551615',
            $model->computed_number
        );

        self::assertSame(
            '{ "value": 1 }',
            $model->managed_payload
        );
    }

    public function testInsertExcludesManagedFields(): void {
        $model = DatabaseManagedWriteModel::create([
            'label' => 'new record'
        ]);

        self::assertTrue($model->save());

        self::assertCount(1, $this->pdo->queries);

        self::assertSame(
            'INSERT INTO `database_managed_write_records` ' .
                '(`label`,`created_at`,`updated_at`) ' .
                'VALUES (:label,:created_at,:updated_at)',
            $this->pdo->lastSql()
        );

        $this->assertManagedFieldsExcluded();

        $statement = $this->pdo->statements[0];

        self::assertSame('new record', $statement->bound[':label']);

        self::assertArrayNotHasKey(':id', $statement->bound);

        self::assertSame(7, $model->id);
        self::assertSame(1, $this->pdo->last_insert_id_calls);
        self::assertFalse($model->isNewForTest());

        self::assertNotNull($model->created_at);
        self::assertNotNull($model->updated_at);

        self::assertSame(
            $model->created_at,
            $statement->bound[':created_at']
        );

        self::assertSame(
            $model->updated_at,
            $statement->bound[':updated_at']
        );

        $this->assertManagedValuesReset($model);

        self::assertTrue($model->save());
        self::assertCount(1, $this->pdo->queries);
    }

    public function testFailedInsertPreservesNewRecordState(): void {
        $model = DatabaseManagedWriteModel::create([
            'label' => 'new record'
        ]);

        $this->pdo->next_execute_result = false;

        self::assertFalse($model->save());

        $this->assertManagedFieldsExcluded();

        self::assertTrue($model->isNewForTest());
        self::assertNull($model->id);
        self::assertNull($model->created_at);
        self::assertNull($model->updated_at);

        self::assertSame(0, $this->pdo->last_insert_id_calls);

        $this->assertManagedValuesReset($model);

        self::assertTrue($model->save());

        self::assertSame(7, $model->id);
        self::assertCount(2, $this->pdo->queries);
    }

    public function testUpdateExcludesManagedFieldsAndInvalidatesCache(): void {
        $this->pdo->next_rows = [$this->row()];

        $model = $this->readModel();

        $this->assertManagedValuesPreserved($model);

        self::assertSame(
            'original',
            $this->readModel()->label
        );

        self::assertCount(1, $this->pdo->queries);

        $model->label = 'updated';

        self::assertTrue($model->save());

        self::assertSame(
            'UPDATE `database_managed_write_records` SET ' .
                '`label` = :label,`updated_at` = :updated_at ' .
                'WHERE `id` = :id',
            $this->pdo->lastSql()
        );

        $this->assertManagedFieldsExcluded();

        $statement = $this->pdo->statements[1];

        self::assertSame('updated', $statement->bound[':label']);
        self::assertSame(7, $statement->bound[':id']);

        self::assertSame(
            PDO::PARAM_INT,
            $statement->bound_types[':id']
        );

        self::assertSame(
            $model->updated_at,
            $statement->bound[':updated_at']
        );

        self::assertSame(
            '2026-01-01 10:00:00',
            $model->created_at
        );

        $this->assertManagedValuesReset($model);

        self::assertCount(2, $this->pdo->queries);

        $this->pdo->next_rows = [
            array_replace($this->row(), [
                'label' => 'updated',
                'computed_amount' => '25.00'
            ])
        ];

        $reloaded = $this->readModel();

        self::assertSame('updated', $reloaded->label);
        self::assertSame('25.00', $reloaded->computed_amount);

        self::assertCount(3, $this->pdo->queries);

        self::assertTrue($model->save());
        self::assertCount(3, $this->pdo->queries);
    }

    public function testNoOpSavePreservesManagedValuesAndCache(): void {
        $this->pdo->next_rows = [$this->row()];

        $model = $this->readModel();

        $model->computed_amount = '12.50';

        self::assertTrue($model->save());

        $this->assertManagedValuesPreserved($model);

        self::assertSame(
            '2026-01-01 10:00:00',
            $model->updated_at
        );

        $cached = $this->readModel();

        $this->assertManagedValuesPreserved($cached);

        self::assertCount(1, $this->pdo->queries);
    }

    public function testFailedUpdatePreservesManagedValuesAndCache(): void {
        $this->pdo->next_rows = [$this->row()];

        $model = $this->readModel();

        $model->label = 'pending';

        $this->pdo->next_execute_result = false;

        self::assertFalse($model->save());

        $this->assertManagedFieldsExcluded();
        $this->assertManagedValuesPreserved($model);

        self::assertSame('pending', $model->label);

        self::assertSame(
            '2026-01-01 10:00:00',
            $model->updated_at
        );

        self::assertCount(2, $this->pdo->queries);

        $cached = $this->readModel();

        self::assertSame('original', $cached->label);

        $this->assertManagedValuesPreserved($cached);

        self::assertCount(2, $this->pdo->queries);

        self::assertTrue($model->save());

        $this->assertManagedValuesReset($model);

        self::assertCount(3, $this->pdo->queries);
    }

    /**
     * Provide successful and failed deletion scenarios.
     *
     * @return array<string, array{bool, bool}>
     */
    public static function deletionScenarios(): array {
        return [
            'hard delete' => [false, true],
            'failed hard delete' => [false, false],
            'soft delete' => [true, true],
            'failed soft delete' => [true, false]
        ];
    }

    #[DataProvider('deletionScenarios')]
    public function testDeletionExcludesManagedFields(
        bool $soft_delete,
        bool $success
    ): void {
        $model = $soft_delete
            ? DatabaseManagedSoftDeleteWriteModel::from(
                $this->row() + ['deleted_at' => null]
            )
            : DatabaseManagedWriteModel::from($this->row());

        $this->pdo->next_execute_result = $success;

        self::assertSame($success, $model->delete());

        self::assertCount(1, $this->pdo->queries);

        $this->assertManagedFieldsExcluded();

        if ($soft_delete) {
            self::assertSame(
                'UPDATE `database_managed_soft_delete_records` SET ' .
                    '`deleted_at` = :deleted_at WHERE `id` = :id',
                $this->pdo->lastSql()
            );

            self::assertInstanceOf(
                DatabaseManagedSoftDeleteWriteModel::class,
                $model
            );

            if ($success) {
                self::assertNotNull($model->deleted_at);

                self::assertSame(
                    $model->deleted_at,
                    $this->pdo->statements[0]->bound[':deleted_at']
                );
            } else {
                self::assertNull($model->deleted_at);
            }
        } else {
            self::assertSame(
                'DELETE FROM `database_managed_write_records` ' .
                    'WHERE `id` = :id',
                $this->pdo->lastSql()
            );
        }

        self::assertSame(
            7,
            $this->pdo->statements[0]->bound[':id']
        );

        self::assertSame(
            $success && !$soft_delete,
            $model->isNewForTest()
        );

        if ($success) {
            $this->assertManagedValuesReset($model);
        } else {
            $this->assertManagedValuesPreserved($model);
        }
    }

    public function testHardDeletedModelCanBeInsertedAgain(): void {
        $model = DatabaseManagedWriteModel::from($this->row());

        self::assertTrue($model->delete());

        self::assertTrue($model->isNewForTest());

        $this->assertManagedValuesReset($model);

        $this->pdo->last_insert_id_result = '8';

        self::assertTrue($model->save());

        $this->assertManagedFieldsExcluded();

        self::assertSame(8, $model->id);
        self::assertFalse($model->isNewForTest());

        self::assertCount(2, $this->pdo->queries);
        self::assertSame(1, $this->pdo->last_insert_id_calls);
    }

    /**
     * Provide write operations subject to managed field protection.
     *
     * @return array<string, array{string}>
     */
    public static function protectedOperations(): array {
        return [
            'insert' => ['insert'],
            'update' => ['update'],
            'delete' => ['delete']
        ];
    }

    #[DataProvider('protectedOperations')]
    public function testModifiedManagedValuesDoNotReachPdo(
        string $operation
    ): void {
        $model = $operation === 'insert'
            ? DatabaseManagedWriteModel::create([
                'label' => 'new record'
            ])
            : DatabaseManagedWriteModel::from($this->row());

        $model->computed_amount = '100.00';

        try {
            if ($operation === 'delete') {
                $model->delete();
            } else {
                $model->save();
            }

            self::fail('A modified database-managed value was accepted.');
        } catch (LogicException $exception) {
            self::assertSame(
                "Database-managed field 'computed_amount' cannot be modified.",
                $exception->getMessage()
            );
        }

        self::assertCount(0, $this->pdo->queries);
    }

    public function testCompositePrimaryKeyPersistence(): void {
        $model = DatabaseManagedCompositeWriteModel::create([
            'tenant_id' => '18446744073709551615',
            'record_code' => 'alpha',
            'label' => 'new record'
        ]);

        self::assertTrue($model->save());

        self::assertStringContainsString(
            'CAST(:tenant_id AS UNSIGNED)',
            $this->pdo->lastSql()
        );

        self::assertStringNotContainsString(
            '`computed_amount`',
            $this->pdo->lastSql()
        );

        self::assertArrayNotHasKey(
            ':computed_amount',
            $this->pdo->statements[0]->bound
        );

        self::assertSame(
            '18446744073709551615',
            $this->pdo->statements[0]->bound[':tenant_id']
        );

        self::assertSame(
            PDO::PARAM_STR,
            $this->pdo->statements[0]->bound_types[':tenant_id']
        );

        self::assertSame(
            'alpha',
            $this->pdo->statements[0]->bound[':record_code']
        );

        self::assertSame(0, $this->pdo->last_insert_id_calls);

        $model->label = 'updated';

        self::assertTrue($model->save());

        self::assertSame(
            'UPDATE `database_managed_composite_records` SET ' .
                '`label` = :label,`updated_at` = :updated_at ' .
                'WHERE `tenant_id` = CAST(:tenant_id AS UNSIGNED) ' .
                'AND `record_code` = :record_code',
            $this->pdo->lastSql()
        );

        self::assertArrayNotHasKey(
            ':computed_amount',
            $this->pdo->statements[1]->bound
        );

        self::assertSame(
            '18446744073709551615',
            $this->pdo->statements[1]->bound[':tenant_id']
        );

        self::assertSame(
            'alpha',
            $this->pdo->statements[1]->bound[':record_code']
        );

        self::assertNull($model->computed_amount);

        self::assertCount(2, $this->pdo->queries);
        self::assertSame(0, $this->pdo->last_insert_id_calls);
    }

    public function testSaveDoesNotCommitAnActiveTransaction(): void {
        self::assertTrue($this->pdo->beginTransaction());

        try {
            $model = DatabaseManagedWriteModel::from($this->row());

            $model->label = 'transactional';

            self::assertTrue($model->save());

            $this->assertManagedFieldsExcluded();

            self::assertTrue($this->pdo->inTransaction());

            self::assertCount(1, $this->pdo->queries);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertFalse($this->pdo->inTransaction());
    }
}

/**
 * Model covering all database-managed persistence modes.
 */
class DatabaseManagedWriteModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(type: OField::VARCHAR, max: 50, nullable: false)]
    public ?string $label = null;

    #[OField(
        type: OField::DECIMAL,
        nullable: false,
        precision: 12,
        scale: 2,
        generated: OField::VIRTUAL
    )]
    public ?string $computed_amount = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true,
        generated: OField::STORED
    )]
    public ?string $computed_number = null;

    #[OField(
        type: OField::JSON,
        database_managed: true
    )]
    public ?string $managed_payload = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    protected static function getTableName(): string {
        return 'database_managed_write_records';
    }

    public function isNewForTest(): bool {
        return $this->is_new_record;
    }
}

/**
 * Model covering soft deletion with database-managed fields.
 */
final class DatabaseManagedSoftDeleteWriteModel extends DatabaseManagedWriteModel {
    #[ODeletedAt]
    public ?string $deleted_at = null;

    protected static function getTableName(): string {
        return 'database_managed_soft_delete_records';
    }
}

/**
 * Model covering composite identities with database-managed fields.
 */
final class DatabaseManagedCompositeWriteModel extends OModel {
    #[OPK(
        type: OField::BIGINT,
        incr: false,
        unsigned: true
    )]
    public ?string $tenant_id = null;

    #[OPK(
        type: OField::VARCHAR,
        incr: false,
        max: 20
    )]
    public ?string $record_code = null;

    #[OField(type: OField::VARCHAR, max: 50)]
    public ?string $label = null;

    #[OField(
        type: OField::DECIMAL,
        precision: 12,
        scale: 2,
        generated: OField::STORED
    )]
    public ?string $computed_amount = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    protected static function getTableName(): string {
        return 'database_managed_composite_records';
    }
}

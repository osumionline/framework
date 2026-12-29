<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDOException;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TemporalBigIntModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TextKeyModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite\MembershipRecord;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelInsertIdentityContractTest extends TestCase {
    private TemporaryProject $project;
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

        $config = new OConfig(
            $this->project->getBasePath()
        );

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
     * Restore the original framework context and remove test resources.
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
     * Create a valid new NUMBER-key model.
     *
     * @return ExampleModel New model instance.
     */
    private function newModel(): ExampleModel {
        return ExampleModel::create(
            [
                'name' => 'Generated identity contract',
                'active' => true
            ]
        );
    }

    /**
     * Create a valid new BIGINT-key model.
     *
     * @return TemporalBigIntModel New model instance.
     */
    private function newBigIntModel(): TemporalBigIntModel {
        return TemporalBigIntModel::create(
            [
                'event_date' => '2026-12-24',
                'event_datetime' => '2026-12-24 10:00:00'
            ]
        );
    }

    /**
     * Create a synthetic database row for cache tests.
     *
     * @param string $name Record name.
     *
     * @return array<string, mixed> Synthetic database row.
     */
    private function databaseRow(string $name): array {
        return [
            'id' => 7,
            'name' => $name,
            'active' => true,
            'price' => 12.5,
            'created_at' => '2026-12-24 10:00:00',
            'updated_at' => '2026-12-24 10:00:00'
        ];
    }

    /**
     * Verify that a model with an unavailable generated identity
     * rejects further writes, even when supplied with a manual key.
     *
     * @param ExampleModel $model Affected model.
     *
     * @return void
     */
    private function assertModelCannotWrite(
        ExampleModel $model
    ): void {
        $model->id = 123;

        $query_count = count(
            $this->pdo->queries
        );

        $identity_calls = $this->pdo->last_insert_id_calls;

        foreach (['save', 'delete'] as $operation) {
            try {
                $model->$operation();

                self::fail(
                    "Operation '{$operation}' must not be allowed."
                );
            } catch (LogicException $exception) {
                self::assertStringContainsString(
                    'generated primary key',
                    $exception->getMessage()
                );
            }
        }

        self::assertCount(
            $query_count,
            $this->pdo->queries
        );

        self::assertSame(
            $identity_calls,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Verify normal NUMBER identity recovery and subsequent persistence.
     *
     * @return void
     */
    public function testNumberIdentityIsRecovered(): void {
        $this->pdo->last_insert_id_result = '37';

        $model = $this->newModel();

        /*
         * An explicitly supplied value must not be inserted when
         * the primary key is auto-incremental.
         */
        $model->id = 99;

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            37,
            $model->id
        );

        self::assertFalse(
            $model->isNewRecordForTest()
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );

        self::assertStringStartsWith(
            'INSERT INTO `example_model`',
            $this->pdo->lastSql()
        );

        self::assertArrayNotHasKey(
            ':id',
            $this->pdo->statements[0]->bound
        );

        self::assertNotNull(
            $model->created_at
        );

        self::assertSame(
            $model->created_at,
            $model->updated_at
        );

        /*
         * A subsequent save without changes must not execute SQL.
         */
        self::assertTrue(
            $model->save()
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        $model->name = 'Updated record';

        self::assertTrue(
            $model->save()
        );

        self::assertStringStartsWith(
            'UPDATE `example_model`',
            $this->pdo->lastSql()
        );

        self::assertSame(
            37,
            $this->pdo->statements[1]->bound[':id']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Provide BIGINT identities that must be preserved exactly.
     *
     * @return array<string, array{string}>
     */
    public static function bigIntIdentityProvider(): array {
        return [
            'above JavaScript safe integer range' => [
                '9007199254740993'
            ],
            'maximum signed BIGINT' => [
                '9223372036854775807'
            ]
        ];
    }

    /**
     * Verify exact recovery and subsequent use of BIGINT identities.
     *
     * @param string $raw_id Generated identity.
     *
     * @return void
     */
    #[DataProvider('bigIntIdentityProvider')]
    public function testBigIntIdentityIsRecoveredExactly(
        string $raw_id
    ): void {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $this->pdo->last_insert_id_result = $raw_id;

        $model = $this->newBigIntModel();

        self::assertTrue(
            $model->save()
        );

        self::assertIsInt(
            $model->id
        );

        self::assertSame(
            $raw_id,
            (string) $model->id
        );

        $model->event_date = '2026-12-25';

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            $model->id,
            $this->pdo->statements[1]->bound[':id']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Provide invalid generated identity values.
     *
     * @return array<string, array{string|false}>
     */
    public static function invalidIdentityProvider(): array {
        return [
            'PDO failure' => [
                false
            ],
            'empty identity' => [
                ''
            ],
            'zero identity' => [
                '0'
            ],
            'negative identity' => [
                '-1'
            ],
            'fractional identity' => [
                '1.5'
            ],
            'scientific notation' => [
                '1e3'
            ],
            'non-numeric identity' => [
                'invalid'
            ],
            'signed overflow' => [
                '9223372036854775808'
            ],
            'unsigned BIGINT maximum' => [
                '18446744073709551615'
            ]
        ];
    }

    /**
     * Verify that invalid generated identities are rejected without
     * enabling further writes on the affected model.
     *
     * @param string|false $raw_id Invalid generated identity.
     *
     * @return void
     */
    #[DataProvider('invalidIdentityProvider')]
    public function testInvalidIdentityPreventsFurtherWrites(
        string|false $raw_id
    ): void {
        $this->pdo->last_insert_id_result = $raw_id;

        $model = $this->newModel();

        /*
         * A failed identity recovery must not retain an explicitly
         * supplied but unused auto-increment key.
         */
        $model->id = 99;

        try {
            $model->save();

            self::fail(
                'An invalid generated identity must be rejected.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertStringContainsString(
                'INSERT executed successfully',
                $exception->getMessage()
            );

            self::assertInstanceOf(
                UnexpectedValueException::class,
                $exception->getPrevious()
            );
        }

        self::assertNull(
            $model->id
        );

        self::assertNull(
            $model->created_at
        );

        self::assertNull(
            $model->updated_at
        );

        self::assertFalse(
            $model->isNewRecordForTest()
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );

        $this->assertModelCannotWrite(
            $model
        );
    }

    /**
     * Verify that BIGINT identity overflow is explicitly rejected.
     *
     * @return void
     */
    public function testBigIntIdentityOverflowIsRejected(): void {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $this->pdo->last_insert_id_result =
            '9223372036854775808';

        $model = $this->newBigIntModel();

        try {
            $model->save();

            self::fail(
                'BIGINT identity overflow must be rejected.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertInstanceOf(
                UnexpectedValueException::class,
                $exception->getPrevious()
            );
        }

        self::assertNull(
            $model->id
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        /*
         * Hard delete must also remain blocked.
         */
        $model->id = 1;

        $this->expectException(
            LogicException::class
        );

        $model->delete();
    }

    /**
     * Provide identity recovery failure modes.
     *
     * @return array<string, array{bool}>
     */
    public static function identityFailureModeProvider(): array {
        return [
            'invalid return value' => [
                false
            ],
            'PDO exception' => [
                true
            ]
        ];
    }

    /**
     * Verify that a successful INSERT invalidates cached rows even when
     * its generated identity cannot be recovered.
     *
     * @param bool $throws_exception Whether PDO throws an exception.
     *
     * @return void
     */
    #[DataProvider('identityFailureModeProvider')]
    public function testIdentityFailureInvalidatesCachedRows(
        bool $throws_exception
    ): void {
        $this->pdo->next_rows = [
            $this->databaseRow('Cached record')
        ];

        self::assertSame(
            'Cached record',
            ExampleModel::findOne(['id' => 7])?->name
        );

        self::assertSame(
            'Cached record',
            ExampleModel::findOne(['id' => 7])?->name
        );

        self::assertCount(
            1,
            $this->pdo->queries
        );

        $pdo_exception = new PDOException(
            'Simulated identity recovery failure.'
        );

        if ($throws_exception) {
            $this->pdo->last_insert_id_exception =
                $pdo_exception;
        } else {
            $this->pdo->last_insert_id_result = false;
        }

        $model = $this->newModel();

        try {
            $model->save();

            self::fail(
                'Identity recovery must fail.'
            );
        } catch (OInsertIdentityException $exception) {
            if ($throws_exception) {
                self::assertSame(
                    $pdo_exception,
                    $exception->getPrevious()
                );
            } else {
                self::assertInstanceOf(
                    UnexpectedValueException::class,
                    $exception->getPrevious()
                );
            }
        }

        self::assertNull(
            $model->id
        );

        self::assertCount(
            2,
            $this->pdo->queries
        );

        $this->assertModelCannotWrite(
            $model
        );

        $this->pdo->next_rows = [
            $this->databaseRow('Fresh record')
        ];

        self::assertSame(
            'Fresh record',
            ExampleModel::findOne(['id' => 7])?->name
        );

        self::assertCount(
            3,
            $this->pdo->queries
        );
    }

    /**
     * Verify that a failed INSERT does not attempt identity recovery
     * or block a subsequent persistence attempt.
     *
     * @return void
     */
    public function testFailedInsertCanBeRetried(): void {
        $model = $this->newModel();

        $this->pdo->next_execute_result = false;
        $this->pdo->last_insert_id_result = '13';

        self::assertFalse(
            $model->save()
        );

        self::assertNull(
            $model->id
        );

        self::assertNull(
            $model->created_at
        );

        self::assertTrue(
            $model->isNewRecordForTest()
        );

        self::assertSame(
            0,
            $this->pdo->last_insert_id_calls
        );

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            13,
            $model->id
        );

        self::assertFalse(
            $model->isNewRecordForTest()
        );

        self::assertCount(
            2,
            $this->pdo->queries
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Verify that identity recovery failure does not commit or roll
     * back a transaction owned by the caller.
     *
     * @return void
     */
    public function testIdentityFailurePreservesCallerTransaction(): void {
        self::assertTrue(
            $this->pdo->beginTransaction()
        );

        $this->pdo->last_insert_id_result = false;

        $model = $this->newModel();

        try {
            $model->save();

            self::fail(
                'Identity recovery must fail.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertTrue(
                $this->pdo->inTransaction()
            );
        }

        self::assertTrue(
            $this->pdo->inTransaction()
        );

        self::assertTrue(
            $this->pdo->rollBack()
        );

        self::assertFalse(
            $this->pdo->inTransaction()
        );

        /*
         * Rolling back does not make the affected instance reusable.
         */
        $this->assertModelCannotWrite(
            $model
        );
    }

    /**
     * Verify that manual and composite primary keys do not attempt
     * auto-increment identity recovery.
     *
     * @return void
     */
    public function testManualPrimaryKeysSkipIdentityRecovery(): void {
        $this->pdo->last_insert_id_exception =
            new PDOException(
                'Identity recovery must not be called.'
            );

        $manual_model = TextKeyModel::create(
            [
                'code' => 'manual-key'
            ]
        );

        self::assertTrue(
            $manual_model->save()
        );

        self::assertSame(
            'manual-key',
            $manual_model->code
        );

        self::assertSame(
            'manual-key',
            $this->pdo->statements[0]->bound[':code']
        );

        $composite_model = MembershipRecord::create(
            [
                'tenant_id' => 42,
                'code' => 'member',
                'label' => 'Composite key contract'
            ]
        );

        self::assertTrue(
            $composite_model->save()
        );

        self::assertSame(
            42,
            $composite_model->tenant_id
        );

        self::assertSame(
            'member',
            $composite_model->code
        );

        self::assertSame(
            42,
            $this->pdo->statements[1]->bound[':tenant_id']
        );

        self::assertSame(
            'member',
            $this->pdo->statements[1]->bound[':code']
        );

        self::assertSame(
            0,
            $this->pdo->last_insert_id_calls
        );

        self::assertCount(
            2,
            $this->pdo->queries
        );
    }
}

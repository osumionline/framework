<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Integration\ORM;

use PDO;
use JsonException;
use RuntimeException;
use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;
use ReflectionMethod;
use ReflectionProperty;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\ODBContainer;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record as PluralRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite\MembershipRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Timestamp\Record as TimestampRecord;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Opt-in native ORM acceptance tests against an isolated MariaDB schema.
 *
 * No schema DDL is executed by these tests. All writes are rolled back.
 */
#[Group('mariadb-integration')]
final class OModelMariaDbContractTest extends TestCase {
    private const string DATABASE = 'ofw10_orm_contract_test';
    private const string LOCK_NAME = 'ofw10_orm_s05_contract';

    /**
     * Prove native CRUD and all five read paths for an explicit plural table.
     *
     * @return void
     */
    public function testPluralTableCrudAndAllReadPaths(): void {
        $this->withAuthorizedDatabase(static function (PDO $pdo): void {
            $label = "Registro Ñ: O'Reilly 🌌";
            $record = PluralRecord::create(['label' => $label]);

            self::assertTrue($record->save());
            self::assertNotNull($record->id);
            $id = $record->id;

            $statement = $pdo->prepare(
                'SELECT label, created_at, updated_at '
                    . 'FROM `orm_contract_records` WHERE id = :id'
            );
            $statement->execute([':id' => $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            self::assertIsArray($row);
            self::assertSame($label, $row['label']);
            self::assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.000$/D',
                $row['created_at']
            );

            $found = PluralRecord::findOne(['id' => $id]);
            self::assertInstanceOf(PluralRecord::class, $found);
            self::assertSame($label, $found->label);

            self::assertSame(
                $record->created_at,
                $found->created_at
            );

            self::assertSame(
                $record->updated_at,
                $found->updated_at
            );

            $matches = PluralRecord::where(['id' => $id]);
            self::assertCount(1, $matches);
            self::assertSame($id, $matches[0]->id);

            $all = PluralRecord::all();
            self::assertCount(1, $all);
            self::assertSame($label, $all[0]->label);

            self::assertSame(1, PluralRecord::count());
            self::assertSame(1, PluralRecord::count(['id' => $id]));

            $found->label = 'Changed record';

            self::assertTrue(
                $found->save()
            );

            self::assertSame(
                'Changed record',
                PluralRecord::findOne(['id' => $id])?->label
            );

            self::assertTrue($found->delete());
            self::assertSame(0, PluralRecord::count());
            self::assertNull(PluralRecord::findOne(['id' => $id]));
        });
    }

    /**
     * Verify native DATETIME(3) persistence using global timestamp precision.
     *
     * @return void
     */
    public function testMillisecondTimestampRoundTrip(): void {
        $this->withAuthorizedDatabase(
            static function (PDO $pdo): void {
                $record = PluralRecord::create([
                    'label' => 'Millisecond contract'
                ]);

                self::assertTrue(
                    $record->save()
                );

                self::assertNotNull($record->id);
                self::assertIsString($record->created_at);

                self::assertSame(
                    $record->created_at,
                    $record->updated_at
                );

                self::assertMatchesRegularExpression(
                    '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/D',
                    $record->created_at
                );

                $id = $record->id;
                $created_at = $record->created_at;

                $statement = $pdo->prepare(
                    'SELECT created_at, updated_at '
                        . 'FROM `orm_contract_records` '
                        . 'WHERE id = :id'
                );

                $statement->execute([
                    ':id' => $id
                ]);

                $row = $statement->fetch(PDO::FETCH_ASSOC);

                self::assertSame([
                    'created_at' => $record->created_at,
                    'updated_at' => $record->updated_at
                ], $row);

                $found = PluralRecord::findOne([
                    'id' => $id,
                    'created_at' => $created_at . '000'
                ]);

                self::assertInstanceOf(
                    PluralRecord::class,
                    $found
                );

                self::assertSame(
                    $created_at,
                    $found->created_at
                );

                self::assertSame(
                    1,
                    PluralRecord::count([
                        'created_at' => $created_at . '000'
                    ])
                );

                self::assertCount(
                    1,
                    PluralRecord::where([
                        'created_at' => $created_at
                    ])
                );

                self::assertCount(
                    1,
                    PluralRecord::all()
                );

                $found->label = 'Updated millisecond record';

                self::assertTrue(
                    $found->save()
                );

                $statement->execute([
                    ':id' => $id
                ]);

                self::assertSame([
                    'created_at' => $created_at,
                    'updated_at' => $found->updated_at
                ], $statement->fetch(PDO::FETCH_ASSOC));

                self::assertTrue(
                    $found->delete()
                );

                self::assertSame(
                    0,
                    PluralRecord::count()
                );
            },
            3
        );
    }

    /**
     * Verify mixed DATETIME precisions, deterministic updates,
     * dynamic defaults and soft deletion against native MariaDB.
     *
     * @return void
     */
    public function testMixedTimestampPrecisionsRoundTrip(): void {
        $this->withAuthorizedDatabase(
            static function (PDO $pdo): void {
                $timezone = new DateTimeZone('UTC');

                $record = TimestampRecord::create([
                    'label' => 'Mixed timestamp contract',
                    'occurred_at' => '2026-12-23 23:59:59.12',
                    'legacy_at' => '2026-12-23 23:59:59.000000'
                ]);

                $record->setTimestampForTest(
                    new DateTimeImmutable(
                        '2026-12-31 23:59:59.999999',
                        $timezone
                    )
                );

                self::assertTrue(
                    $record->save()
                );

                self::assertNotNull(
                    $record->id
                );

                $id = $record->id;

                $expected = [
                    'occurred_at' => '2026-12-23 23:59:59.120000',
                    'legacy_at' => '2026-12-23 23:59:59',
                    'received_at' => '2026-12-31 23:59:59.999',
                    'created_at' => '2026-12-31 23:59:59.999',
                    'updated_at' => '2026-12-31 23:59:59.999999',
                    'deleted_at' => null
                ];

                self::assertSame(
                    $expected,
                    self::readTimestampRow($pdo, $id)
                );

                $found = TimestampRecord::findOne([
                    'id' => $id,
                    'occurred_at' => '2026-12-23 23:59:59.12'
                ]);

                self::assertInstanceOf(
                    TimestampRecord::class,
                    $found
                );

                foreach ($expected as $field_name => $value) {
                    self::assertSame(
                        $value,
                        $found->$field_name
                    );
                }

                self::assertSame(
                    '999',
                    $found->get('created_at', 'v')
                );

                self::assertSame(
                    '999999',
                    $found->get('updated_at', 'u')
                );

                $found->setTimestampForTest(
                    new DateTimeImmutable(
                        '2027-01-01 00:00:00.000123',
                        $timezone
                    )
                );

                $found->label = 'Updated mixed timestamp contract';

                $found->occurred_at =
                    '2027-01-01 00:00:00.1';

                self::assertTrue(
                    $found->save()
                );

                $expected['occurred_at'] =
                    '2027-01-01 00:00:00.100000';

                $expected['updated_at'] =
                    '2027-01-01 00:00:00.000123';

                self::assertSame(
                    $expected,
                    self::readTimestampRow($pdo, $id)
                );

                // An unchanged save must not generate a new updated_at.
                $found->setTimestampForTest(
                    new DateTimeImmutable(
                        '2027-01-01 00:00:01.123456',
                        $timezone
                    )
                );

                self::assertTrue(
                    $found->save()
                );

                self::assertSame(
                    $expected,
                    self::readTimestampRow($pdo, $id)
                );

                // Soft deletion uses the explicit precision of deleted_at.
                $found->setTimestampForTest(
                    new DateTimeImmutable(
                        '2027-01-01 00:00:02.987654',
                        $timezone
                    )
                );

                self::assertTrue(
                    $found->delete()
                );

                $expected['deleted_at'] =
                    '2027-01-01 00:00:02.987';

                self::assertSame(
                    $expected,
                    self::readTimestampRow($pdo, $id)
                );

                self::assertSame(
                    1,
                    TimestampRecord::count([
                        'id' => $id,
                        'deleted_at' =>
                        '2027-01-01 00:00:02.987000'
                    ])
                );

                $deleted = TimestampRecord::findOne([
                    'id' => $id
                ]);

                self::assertInstanceOf(
                    TimestampRecord::class,
                    $deleted
                );

                self::assertSame(
                    $expected['deleted_at'],
                    $deleted->deleted_at
                );

                self::assertSame(
                    $expected['updated_at'],
                    $deleted->updated_at
                );
            },
            6
        );
    }

    /**
     * Read the native timestamp column values directly through PDO.
     *
     * @param PDO $pdo Active database connection.
     * @param int $id Record identifier.
     *
     * @return array<string, mixed> Native database row.
     */
    private static function readTimestampRow(
        PDO $pdo,
        int $id
    ): array {
        $statement = $pdo->prepare(
            'SELECT occurred_at, legacy_at, received_at, '
                . 'created_at, updated_at, deleted_at '
                . 'FROM `orm_contract_timestamps` '
                . 'WHERE id = :id'
        );

        $statement->execute([
            ':id' => $id
        ]);

        $row = $statement->fetch(
            PDO::FETCH_ASSOC
        );

        self::assertIsArray($row);

        return $row;
    }

    /**
     * Verify that native database values are not silently truncated
     * when the model uses insufficient timestamp precision.
     *
     * @return void
     */
    public function testIncompatiblePhysicalTimestampIsRejected(): void {
        $this->withAuthorizedDatabase(
            static function (PDO $pdo): void {
                $statement = $pdo->prepare(
                    'INSERT INTO `orm_contract_records` '
                        . '(`label`, `created_at`, `updated_at`) '
                        . 'VALUES (:label, :created_at, :updated_at)'
                );

                self::assertTrue(
                    $statement->execute([
                        ':label' => 'Incompatible precision',
                        ':created_at' => '2026-12-23 10:34:12.347',
                        ':updated_at' => '2026-12-23 10:34:12.000'
                    ])
                );

                $id = (int) $pdo->lastInsertId();

                try {
                    PluralRecord::findOne([
                        'id' => $id
                    ]);

                    self::fail(
                        'Non-representable timestamp was expected to be rejected.'
                    );
                } catch (UnexpectedValueException $e) {
                    self::assertStringContainsString(
                        "DATETIME field 'created_at'",
                        $e->getMessage()
                    );

                    self::assertStringContainsString(
                        'precision 0',
                        $e->getMessage()
                    );
                }

                self::assertSame(
                    1,
                    PluralRecord::count([
                        'id' => $id
                    ])
                );
            },
            0
        );
    }

    /**
     * Prove composite-key insertion, reads, updates and deletion on MariaDB.
     *
     * @return void
     */
    public function testCompositePrimaryKeyCrud(): void {
        $this->withAuthorizedDatabase(static function (PDO $pdo): void {
            $record = MembershipRecord::create([
                'tenant_id' => 19,
                'code' => 'A-ñ',
                'label' => 'Original'
            ]);

            self::assertTrue($record->save());
            self::assertSame(19, $record->tenant_id);
            self::assertSame('A-ñ', $record->code);

            $conditions = [
                'tenant_id' => 19,
                'code' => 'A-ñ'
            ];

            $found = MembershipRecord::findOne($conditions);
            self::assertInstanceOf(MembershipRecord::class, $found);
            self::assertSame('Original', $found->label);
            self::assertSame(1, MembershipRecord::count($conditions));

            $record->label = 'Updated';
            self::assertTrue($record->save());

            self::assertSame(
                'Updated',
                MembershipRecord::findOne($conditions)?->label
            );

            self::assertTrue($record->delete());
            self::assertSame(0, MembershipRecord::count($conditions));
            self::assertNull(MembershipRecord::findOne($conditions));
        });
    }

    /**
     * Verify that native MariaDB metadata preserves timestamp precision
     * when generating model definitions.
     *
     * @return void
     */
    public function testNativeReverseTimestampMetadata(): void {
        $this->withAuthorizedDatabase(
            static function (PDO $pdo): void {
                $task = new GenerateModelFromDBTask();

                $db_name = new ReflectionProperty(
                    $task,
                    'db_name'
                );

                $db_name->setValue(
                    $task,
                    self::DATABASE
                );

                $method = new ReflectionMethod(
                    $task,
                    'getColumns'
                );

                $columns = $method->invoke(
                    $task,
                    'orm_contract_timestamps'
                );

                self::assertIsArray($columns);
                self::assertCount(8, $columns);

                $fields = array_column(
                    $columns,
                    null,
                    'name'
                );

                $expected = [
                    'occurred_at' => ['OField', 6],
                    'legacy_at' => ['OField', 0],
                    'received_at' => ['OField', 3],
                    'created_at' => ['OCreatedAt', 3],
                    'updated_at' => ['OUpdatedAt', 6],
                    'deleted_at' => ['ODeletedAt', 3]
                ];

                foreach ($expected as $name => [$decorator, $precision]) {
                    self::assertSame(
                        $decorator,
                        $fields[$name]['decorator']
                    );

                    self::assertSame(
                        $precision,
                        $fields[$name]['timestamp_precision']
                    );
                }

                self::assertSame(
                    OField::CURRENT_TIMESTAMP,
                    $fields['received_at']['default']
                );

                self::assertFalse(
                    $fields['received_at']['nullable']
                );

                self::assertTrue(
                    $fields['legacy_at']['nullable']
                );
            },
            1
        );
    }

    /**
     * Execute one test against a dedicated MariaDB schema under an explicit
     * authorization flag, with an exclusive advisory lock and rollback.
     *
     * @param callable(PDO): void $test Test body using native OFW's PDO.
     * @param int $timestamp_precision Global automatic timestamp precision.
     *
     * @return void
     *
     * @throws JsonException If the private configuration is malformed.
     * @throws RuntimeException If authorization or schema guards fail.
     */
    private function withAuthorizedDatabase(
        callable $test,
        int $timestamp_precision = 0
    ): void {
        if (getenv('OFW_ORM_S05_ENABLE') !== 'I_ALLOW_TEST_WRITES') {
            self::markTestSkipped(
                'MariaDB acceptance requires explicit OFW_ORM_S05_ENABLE authorization.'
            );
        }

        $private_file = getenv('OFW_ORM_S05_CONFIG');

        if (!is_string($private_file) || !is_file($private_file)) {
            throw new RuntimeException(
                'OFW_ORM_S05_CONFIG must point to an existing private JSON file.'
            );
        }

        $private_realpath = realpath($private_file);
        $repository_root = realpath(dirname(__DIR__, 3));

        if (
            $private_realpath === false ||
            (
                $repository_root !== false &&
                (
                    $private_realpath === $repository_root ||
                    str_starts_with(
                        $private_realpath,
                        $repository_root . DIRECTORY_SEPARATOR
                    )
                )
            )
        ) {
            throw new RuntimeException(
                'MariaDB credentials must be stored outside the repository.'
            );
        }

        $json = file_get_contents($private_realpath);

        if ($json === false) {
            throw new RuntimeException(
                'Cannot read private MariaDB test configuration.'
            );
        }

        $credentials = json_decode(
            $json,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            !is_array($credentials) ||
            ($credentials['database'] ?? null) !== self::DATABASE ||
            !in_array(
                ($credentials['host'] ?? null),
                ['localhost', '127.0.0.1'],
                true
            ) ||
            ($credentials['user'] ?? null) !== 'ofw10_orm_test' ||
            ($credentials['host'] ?? null) !== 'localhost' ||
            !is_string($credentials['user'] ?? null) ||
            $credentials['user'] === '' ||
            !is_string($credentials['password'] ?? null) ||
            $credentials['password'] === ''
        ) {
            throw new RuntimeException(
                'Unsafe or incomplete MariaDB test connection configuration.'
            );
        }

        $project = new TemporaryProject();

        $had_core = array_key_exists('core', $GLOBALS);
        $previous_core = $GLOBALS['core'] ?? null;
        $previous_timezone = date_default_timezone_get();

        $core_installed = false;
        $lock_acquired = false;
        $pdo = null;

        try {
            $config = new OConfig($project->getBasePath());

            $config->setDB('driver', 'mysql');
            $config->setDB('host', $credentials['host']);
            $config->setDB('user', $credentials['user']);
            $config->setDB('pass', $credentials['password']);
            $config->setDB('name', self::DATABASE);
            $config->setDB('charset', 'utf8mb4');
            $config->setOrmTimestampPrecision(
                $timestamp_precision
            );

            $GLOBALS['core'] = (object) [
                'config' => $config,
                'db_container' => new ODBContainer()
            ];
            $core_installed = true;

            date_default_timezone_set('UTC');

            $pdo = ODB::getInstance();

            self::assertSame(
                self::DATABASE,
                $pdo->query('SELECT DATABASE()')->fetchColumn()
            );

            $effective_account = $pdo
                ->query('SELECT CURRENT_USER()')
                ->fetchColumn();

            if ($effective_account !== 'ofw10_orm_test@localhost') {
                throw new RuntimeException(
                    'Unexpected effective MariaDB account for ORM acceptance tests.'
                );
            }

            self::assertStringContainsString(
                'MariaDB',
                (string) $pdo->query('SELECT VERSION()')->fetchColumn()
            );

            $pdo->exec("SET time_zone = '+00:00'");

            $lock = $pdo->query(
                "SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)"
            );

            if ((int) $lock->fetchColumn() !== 1) {
                throw new RuntimeException(
                    'The exclusive MariaDB ORM contract lock is already held.'
                );
            }

            $lock_acquired = true;

            $this->assertDedicatedSchema($pdo);

            PluralRecord::clearResultRowsForTest();

            self::assertTrue($pdo->beginTransaction());

            $test($pdo);

            self::assertTrue($pdo->rollBack());

            self::assertSame(
                0,
                (int) $pdo->query(
                    'SELECT COUNT(*) FROM `orm_contract_records`'
                )->fetchColumn()
            );

            self::assertSame(
                0,
                (int) $pdo->query(
                    'SELECT COUNT(*) FROM `orm_contract_memberships`'
                )->fetchColumn()
            );

            self::assertSame(
                0,
                (int) $pdo->query(
                    'SELECT COUNT(*) FROM `orm_contract_timestamps`'
                )->fetchColumn()
            );
        } finally {
            try {
                if ($pdo !== null && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } finally {
                try {
                    if ($pdo !== null && $lock_acquired) {
                        $pdo->query(
                            "SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')"
                        );
                    }
                } finally {
                    if ($core_installed) {
                        $GLOBALS['core']->db_container->closeAllConnections();
                        PluralRecord::clearResultRowsForTest();
                    }

                    if ($had_core) {
                        $GLOBALS['core'] = $previous_core;
                    } else {
                        unset($GLOBALS['core']);
                    }

                    date_default_timezone_set($previous_timezone);
                    $project->remove();
                }
            }
        }
    }

    /**
     * Verify the exact dedicated tables, engines, columns and empty state.
     * This routine never creates, drops or alters schema objects.
     *
     * @param PDO $pdo Active PDO connection to the test schema.
     *
     * @return void
     */
    private function assertDedicatedSchema(PDO $pdo): void {
        $tables = $pdo->query(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES '
                . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
        )->fetchAll(PDO::FETCH_ASSOC);

        self::assertSame([
            [
                'TABLE_NAME' => 'orm_contract_memberships',
                'ENGINE' => 'InnoDB'
            ],
            [
                'TABLE_NAME' => 'orm_contract_records',
                'ENGINE' => 'InnoDB'
            ],
            [
                'TABLE_NAME' => 'orm_contract_timestamps',
                'ENGINE' => 'InnoDB'
            ]
        ], $tables);

        $columns = $pdo->query(
            "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ':', DATA_TYPE, ':', "
                . "IS_NULLABLE, ':', COALESCE(DATETIME_PRECISION, CHARACTER_MAXIMUM_LENGTH, -1)) "
                . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
                . 'ORDER BY TABLE_NAME, ORDINAL_POSITION'
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([
            'orm_contract_memberships.tenant_id:int:NO:-1',
            'orm_contract_memberships.code:varchar:NO:40',
            'orm_contract_memberships.label:varchar:NO:64',
            'orm_contract_memberships.created_at:datetime:NO:3',
            'orm_contract_memberships.updated_at:datetime:NO:3',
            'orm_contract_records.id:int:NO:-1',
            'orm_contract_records.label:varchar:NO:64',
            'orm_contract_records.created_at:datetime:NO:3',
            'orm_contract_records.updated_at:datetime:NO:3',
            'orm_contract_timestamps.id:int:NO:-1',
            'orm_contract_timestamps.label:varchar:NO:64',
            'orm_contract_timestamps.occurred_at:datetime:YES:6',
            'orm_contract_timestamps.legacy_at:datetime:YES:0',
            'orm_contract_timestamps.received_at:datetime:NO:3',
            'orm_contract_timestamps.created_at:datetime:NO:3',
            'orm_contract_timestamps.updated_at:datetime:NO:6',
            'orm_contract_timestamps.deleted_at:datetime:YES:3'
        ], $columns);

        $keys = $pdo->query(
            "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) "
                . 'FROM information_schema.KEY_COLUMN_USAGE '
                . "WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' "
                . 'ORDER BY TABLE_NAME, ORDINAL_POSITION'
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([
            'orm_contract_memberships.tenant_id',
            'orm_contract_memberships.code',
            'orm_contract_records.id',
            'orm_contract_timestamps.id'
        ], $keys);

        self::assertSame(
            0,
            (int) $pdo->query(
                'SELECT COUNT(*) FROM `orm_contract_records`'
            )->fetchColumn()
        );

        self::assertSame(
            0,
            (int) $pdo->query(
                'SELECT COUNT(*) FROM `orm_contract_memberships`'
            )->fetchColumn()
        );

        self::assertSame(
            0,
            (int) $pdo->query(
                'SELECT COUNT(*) FROM `orm_contract_timestamps`'
            )->fetchColumn()
        );
    }
}

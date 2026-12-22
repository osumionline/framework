<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Integration\ORM;

use JsonException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\ODBContainer;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record as PluralRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite\MembershipRecord;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

            $matches = PluralRecord::where(['id' => $id]);
            self::assertCount(1, $matches);
            self::assertSame($id, $matches[0]->id);

            $all = PluralRecord::all();
            self::assertCount(1, $all);
            self::assertSame($label, $all[0]->label);

            self::assertSame(1, PluralRecord::count());
            self::assertSame(1, PluralRecord::count(['id' => $id]));

            $record->label = 'Changed record';
            self::assertTrue($record->save());

            self::assertSame(
                'Changed record',
                PluralRecord::findOne(['id' => $id])?->label
            );

            self::assertTrue($record->delete());
            self::assertSame(0, PluralRecord::count());
            self::assertNull(PluralRecord::findOne(['id' => $id]));
        });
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
     * Execute one test against a dedicated MariaDB schema under an explicit
     * authorization flag, with an exclusive advisory lock and rollback.
     *
     * @param callable(PDO): void $test Test body using native OFW's PDO.
     *
     * @return void
     *
     * @throws JsonException If the private configuration is malformed.
     * @throws RuntimeException If authorization or schema guards fail.
     */
    private function withAuthorizedDatabase(callable $test): void {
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
            'orm_contract_records.updated_at:datetime:NO:3'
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
            'orm_contract_records.id'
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
    }
}

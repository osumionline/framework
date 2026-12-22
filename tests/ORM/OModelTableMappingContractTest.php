<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\ORM\ODBContainer;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha\Record as PluralRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Beta\Record as LegacyRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Gamma\Record as SecondLegacyRecord;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite\MembershipRecord;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * Minimal config required by ODB to select the SQL-spy connection.
 */
final class SqlContractConfig {
    /**
     * Return a non-sensitive test-only connection setting.
     *
     * @param string $key Requested connection setting.
     *
     * @return string Configured value.
     */
    public function getDB(string $key): string {
        return $key === 'driver' ? 'mysql' : '';
    }
}

/**
 * A PDOStatement that captures bindings without accessing a database.
 */
final class SqlContractStatement extends PDOStatement {
    /** @var array<string, mixed> */
    public array $bound = [];

    /**
     * Construct a detached PDO statement for SQL inspection.
     *
     * @return void
     */
    public function __construct() {
    }

    /**
     * Capture a bound parameter and accept it.
     *
     * @param string|int $param Named or positional placeholder.
     * @param mixed $value Bound value.
     * @param int $type PDO parameter type.
     *
     * @return bool Whether the binding was accepted.
     */
    public function bindValue(
        string|int $param,
        mixed $value,
        int $type = PDO::PARAM_STR
    ): bool {
        $this->bound[(string) $param] = $value;
        return true;
    }

    /**
     * Simulate successful statement execution.
     *
     * @param array<mixed>|null $params Execution parameters, if any.
     *
     * @return bool Always true for the spy.
     */
    public function execute(?array $params = null): bool {
        return true;
    }

    /**
     * Return no database rows for SELECT queries.
     *
     * @param int $mode Fetch mode.
     * @param mixed ...$args Additional fetch options.
     *
     * @return array<array-key, mixed> Empty result set.
     */
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        return [];
    }

    /**
     * Return a deterministic COUNT result.
     *
     * @param int $mode Fetch mode.
     * @param int $orientation Fetch direction.
     * @param int $offset Fetch offset.
     *
     * @return array<string, int> Count result.
     */
    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $orientation = PDO::FETCH_ORI_NEXT,
        int $offset = 0
    ): mixed {
        return ['num' => 0];
    }
}

/**
 * PDO spy that records SQL and binds without opening a network connection.
 */
final class SqlContractPDO extends PDO {
    /** @var list<string> */
    public array $queries = [];

    /** @var list<SqlContractStatement> */
    public array $statements = [];

    /**
     * Do not connect to a real database.
     *
     * @return void
     */
    public function __construct() {
    }

    /**
     * Record SQL and return a detached statement.
     *
     * @param string $query SQL query.
     * @param array<mixed> $options Driver-specific statement options.
     *
     * @return PDOStatement Detached spy statement.
     */
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $statement = new SqlContractStatement();
        $this->queries[] = $query;
        $this->statements[] = $statement;
        return $statement;
    }

    /**
     * Simulate a generated auto-increment primary key.
     *
     * @param string|null $name Sequence name, if any.
     *
     * @return string Generated primary key.
     */
    public function lastInsertId(?string $name = null): string|false {
        return '7';
    }

    /**
     * Return the last SQL statement that was prepared.
     *
     * @return string SQL text, or empty string when no statement was prepared.
     */
    public function lastSql(): string {
        return $this->queries[array_key_last($this->queries)] ?? '';
    }
}

/**
 * Inject the same SQL-spy PDO instance through OFW's existing ODBContainer.
 */
final class SqlContractConnectionContainer extends ODBContainer {
    /**
     * Create a container for the supplied spy connection.
     *
     * @param SqlContractPDO $connection SQL-spy connection.
     */
    public function __construct(private SqlContractPDO $connection) {
    }

    /**
     * Provide the existing spy connection regardless of test credentials.
     *
     * @param string $driver PDO driver.
     * @param string $host Database hostname.
     * @param string $user Database username.
     * @param string $pass Database password.
     * @param string $name Database name.
     * @param string $charset Connection charset.
     *
     * @return array{index: string, link: PDO} Connection record.
     */
    public function getConnection(
        string $driver,
        string $host,
        string $user,
        string $pass,
        string $name,
        string $charset
    ): array {
        return ['index' => 'sql-spy', 'link' => $this->connection];
    }
}

/**
 * Cover the effective ORM table mapping without accessing a real database.
 */
final class OModelTableMappingContractTest extends TestCase {
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;

    /**
     * Replace the global core with an isolated SQL-spy configuration.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;

        $this->pdo = new SqlContractPDO();
        $core = new stdClass();
        $core->config = new SqlContractConfig();
        $core->db_container = new SqlContractConnectionContainer($this->pdo);
        $GLOBALS['core'] = $core;

        PluralRecord::clearResultRowsForTest();
    }

    /**
     * Restore the original global framework core and cached result rows.
     *
     * @return void
     */
    protected function tearDown(): void {
        PluralRecord::clearResultRowsForTest();

        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        parent::tearDown();
    }

    /**
     * Confirm the schema caches the plural table name selected by the override.
     *
     * @return void
     */
    public function testExplicitTableNameIsStoredInSchema(): void {
        $model = new PluralRecord();
        $schema = $model->getModel();

        self::assertSame('orm_contract_records', $schema['table_name']);
        self::assertSame(['id'], $schema['primary_key']);
        self::assertSame('created_at', $schema['created_at']);
        self::assertSame('updated_at', $schema['updated_at']);
        self::assertStringContainsString('CREATE TABLE `orm_contract_records`', $model->toSQL());
    }

    /**
     * Preserve the existing singular naming for classes without an override.
     *
     * @return void
     */
    public function testLegacyDefaultTableNameRemainsSingular(): void {
        self::assertSame('record', (new LegacyRecord())->getModel()['table_name']);
    }

    /**
     * Prove that equal short names in different namespaces retain separate schemas.
     *
     * @return void
     */
    public function testSameShortNameInTwoNamespacesHasIndependentSchemas(): void {
        $first = new PluralRecord();
        $second = new LegacyRecord();

        self::assertSame('orm_contract_records', $first->getModel()['table_name']);
        self::assertSame('record', $second->getModel()['table_name']);
        self::assertNotSame($first::class, $second::class);
    }

    /**
     * Provide the five read entry points demonstrated in the ApiVoid diagnostic.
     *
     * @return array<string, array{string}> Read operation names.
     */
    public static function readOperations(): array {
        return [
            'findOne' => ['findOne'],
            'where' => ['where'],
            'all' => ['all'],
            'count' => ['count'],
            'count filtered' => ['count-filtered']
        ];
    }

    /**
     * Require every read operation to select the actual plural table.
     *
     * This is intentionally RED on unmodified OFW 10.x-dev. After applying
     * the table-name patch, all five datasets must become green.
     *
     * @param string $operation Read entry point to invoke.
     *
     * @return void
     */
    #[DataProvider('readOperations')]
    public function testReadOperationsUseEffectiveTableName(string $operation): void {
        match ($operation) {
            'findOne' => PluralRecord::findOne(['id' => 7]),
            'where' => PluralRecord::where(['id' => 7]),
            'all' => PluralRecord::all(),
            'count' => PluralRecord::count(),
            'count-filtered' => PluralRecord::count(['id' => 7])
        };

        self::assertStringContainsString(
            'FROM `orm_contract_records`',
            $this->pdo->lastSql(),
            "{$operation} must use the model's validated table metadata."
        );
    }

    /**
     * Verify INSERT, UPDATE and DELETE already share the effective table name.
     *
     * @return void
     */
    public function testWriteOperationsUseEffectiveTableName(): void {
        $record = PluralRecord::create(['label' => 'Contract record']);

        self::assertTrue($record->save());
        self::assertSame(7, $record->id);
        self::assertStringContainsString('INSERT INTO `orm_contract_records`', $this->pdo->queries[0]);

        $record->label = 'Changed record';
        self::assertTrue($record->save());
        self::assertStringContainsString('UPDATE `orm_contract_records`', $this->pdo->queries[1]);

        self::assertTrue($record->delete());
        self::assertStringContainsString('DELETE FROM `orm_contract_records`', $this->pdo->queries[2]);
    }

    /**
     * Characterize default seconds precision without forcing a global clock.
     *
     * The opt-in millisecond contract will be added in C1.2.
     *
     * @return void
     */
    public function testHistoricalAutomaticTimestampsHaveSecondsPrecision(): void {
        $record = PluralRecord::create(['label' => 'Timestamp contract']);
        self::assertTrue($record->save());

        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
            (string) $record->created_at
        );
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
            (string) $record->updated_at
        );
        self::assertSame(
            $record->created_at,
            $this->pdo->statements[0]->bound[':created_at'] ?? null
        );
        self::assertSame(
            $record->updated_at,
            $this->pdo->statements[0]->bound[':updated_at'] ?? null
        );
    }

    /**
     * Reject an unsafe explicit table name before generating SQL.
     *
     * @return void
     */
    public function testSchemaRejectsUnsafeExplicitTableName(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(
            "Invalid SQL table 'invalid-table'."
        );

        new class extends OModel {
            #[OPK(type: OField::NUMBER, incr: true)]
            public ?int $id = null;

            #[OCreatedAt]
            public ?string $created_at = null;

            #[OUpdatedAt]
            public ?string $updated_at = null;

            /**
             * Return an intentionally invalid SQL table name.
             *
             * @return string Invalid table name.
             */
            protected static function getTableName(): string {
                return 'invalid-table';
            }
        };
    }

    /**
     * Ensure SQL generation uses the validated schema snapshot.
     *
     * @return void
     */
    public function testSqlGenerationUsesCachedEffectiveTableName(): void {
        $record = new class extends OModel {
            private static bool $changed = false;

            #[OPK(type: OField::NUMBER, incr: true)]
            public ?int $id = null;

            #[OCreatedAt]
            public ?string $created_at = null;

            #[OUpdatedAt]
            public ?string $updated_at = null;

            /**
             * Simulate a later change in the table name resolver.
             *
             * @return void
             */
            public function changeTableForTest(): void {
                self::$changed = true;
            }

            /**
             * Resolve the table name for the test model.
             *
             * @return string Effective table name.
             */
            protected static function getTableName(): string {
                return self::$changed
                    ? 'later_records'
                    : 'original_records';
            }
        };

        self::assertSame(
            'original_records',
            $record->getModel()['table_name']
        );

        $record->changeTableForTest();

        $sql = $record->toSQL();

        self::assertStringContainsString(
            'CREATE TABLE `original_records`',
            $sql
        );

        self::assertStringNotContainsString(
            'CREATE TABLE `later_records`',
            $sql
        );

        self::assertSame(
            'original_records',
            $record->getModel()['table_name']
        );
    }

    /**
     * Keep query result entries separate for different model classes even
     * when they deliberately map to the same physical table.
     *
     * @return void
     */
    public function testResultCacheSeparatesClassesSharingOneTable(): void {
        self::assertSame('record', (new LegacyRecord())->getModel()['table_name']);
        self::assertSame('record', (new SecondLegacyRecord())->getModel()['table_name']);

        LegacyRecord::all();
        SecondLegacyRecord::all();
        LegacyRecord::all();

        self::assertCount(2, $this->pdo->queries);
        self::assertSame('SELECT * FROM `record`', $this->pdo->queries[0]);
        self::assertSame('SELECT * FROM `record`', $this->pdo->queries[1]);
    }

    /**
     * Preserve composite PK order and disable autoincrement for every member.
     *
     * @return void
     */
    public function testCompositePrimaryKeyMetadataAndSql(): void {
        $record = new MembershipRecord();
        $schema = $record->getModel();

        self::assertSame('orm_contract_memberships', $schema['table_name']);
        self::assertSame(['tenant_id', 'code'], $schema['primary_key']);
        self::assertFalse($schema['fields']['tenant_id']['auto_increment']);
        self::assertFalse($schema['fields']['code']['auto_increment']);
        self::assertStringContainsString(
            'PRIMARY KEY (`tenant_id`, `code`)',
            $record->toSQL()
        );
    }

    /**
     * Reject a persisted composite-key model missing one PK member.
     *
     * @return void
     */
    public function testCompositePrimaryKeyRequiresEveryMember(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Cannot create an existing model instance without primary key field 'code'."
        );

        MembershipRecord::from(['tenant_id' => 12, 'label' => 'Incomplete']);
    }

    /**
     * Bind all composite PK members for write, update and deletion.
     *
     * @return void
     */
    public function testCompositePrimaryKeyPersistsWithBothConditions(): void {
        $record = MembershipRecord::create([
            'tenant_id' => 12,
            'code' => 'member-A',
            'label' => 'Original'
        ]);

        self::assertTrue($record->save());
        self::assertStringContainsString(
            'INSERT INTO `orm_contract_memberships`',
            $this->pdo->queries[0]
        );
        self::assertSame(12, $this->pdo->statements[0]->bound[':tenant_id']);
        self::assertSame('member-A', $this->pdo->statements[0]->bound[':code']);

        $record->label = 'Changed';
        self::assertTrue($record->save());
        self::assertStringContainsString(
            'UPDATE `orm_contract_memberships`',
            $this->pdo->queries[1]
        );
        self::assertStringContainsString(
            'WHERE `tenant_id` = :tenant_id AND `code` = :code',
            $this->pdo->queries[1]
        );
        self::assertSame(12, $this->pdo->statements[1]->bound[':tenant_id']);
        self::assertSame('member-A', $this->pdo->statements[1]->bound[':code']);

        self::assertTrue($record->delete());
        self::assertStringContainsString(
            'DELETE FROM `orm_contract_memberships`',
            $this->pdo->queries[2]
        );
        self::assertStringContainsString(
            'WHERE `tenant_id` = :tenant_id AND `code` = :code',
            $this->pdo->queries[2]
        );
    }

    /**
     * Normalize both composite key conditions and use the plural table.
     *
     * @return void
     */
    public function testCompositePrimaryKeyReadConditionsUseEffectiveTable(): void {
        MembershipRecord::where([
            'tenant_id' => '12',
            'code' => 'member-A'
        ]);

        self::assertStringContainsString(
            'FROM `orm_contract_memberships` WHERE `tenant_id` = :tenant_id AND `code` = :code',
            $this->pdo->queries[0]
        );
        self::assertSame(12, $this->pdo->statements[0]->bound[':tenant_id']);
        self::assertSame('member-A', $this->pdo->statements[0]->bound[':code']);
    }
}

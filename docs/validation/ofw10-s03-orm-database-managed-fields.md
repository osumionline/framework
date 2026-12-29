# OFW 10 - S03 generated and database-managed ORM fields

## Status

- Development branch: `10.x-dev`.
- Development block: C1.5.
- Functional, model/component generation and native MariaDB acceptance: PASS.
- Native S15 interaction acceptance: PASS.
- Validation date: 2026-12-29.
- Validated implementation: [425a0d0d6507be91efa99b6bf580aeeb77e5d50c](https://github.com/osumionline/framework/commit/425a0d0d6507be91efa99b6bf580aeeb77e5d50c).
- Release status: pending OFW 10 stable release.

The maintainer confirmed successful execution of the test suite after each
development block, including the final native MariaDB result cache tests.
The dedicated native environment uses MariaDB 12.3.3. This acceptance
records the reported passing runs; it does not invent an exact test count
or claim that every final test was separately run on Windows or PHP 8.5.

## Completed development blocks

| Block      | Description                                         | Status                                    |
| ---------- | --------------------------------------------------- | ----------------------------------------- |
| C1.5a      | Explicit model read projections                     | PASS                                      |
| C1.5b      | Generated and database-managed metadata             | PASS                                      |
| C1.5c      | Hydration, creation and value protection            | PASS                                      |
| C1.5d      | Exclusion from writes                               | PASS                                      |
| C1.5e.1    | Explicit managed field refresh                      | PASS                                      |
| C1.5e.2    | Post-write automatic refresh                        | PASS                                      |
| C1.5f.1a   | JSON model definition and OBuild integration        | PASS                                      |
| C1.5f.1b   | Generated model/list component scalar rendering     | PASS                                      |
| C1.5f.2    | MariaDB introspection                               | PASS                                      |
| C1.5g.1    | Dedicated fixture and isolation                     | PASS                                      |
| C1.5g.2a   | Native insert, update, query and serialization      | PASS                                      |
| C1.5g.2b.1 | Explicit refresh, no-op save and deletion lifecycle | PASS                                      |
| C1.5g.2b.2 | Native S15 interaction and transaction boundaries   | PASS                                      |
| C1.5h      | Documentation and acceptance                        | PASS on application of this documentation |

## Scope and terminology

S03 addresses the original [Void Universe suggestion](https://github.com/igorosabel/Void/blob/main/docs/technical/ofw-suggestions.md)
without introducing application-specific logic.

| Concept                          | S03 behavior                                                                   |
| -------------------------------- | ------------------------------------------------------------------------------ |
| Database-generated column        | Database computes its value; VIRTUAL or STORED mode is represented             |
| Database-managed ordinary column | Application explicitly opts out of ORM writes to the declared column           |
| PHP readonly property            | Not supported for managed fields; hydration and refresh must assign properties |
| Insert-only / immutable field    | Separate concept; not implemented by S03                                       |
| Undeclared physical column       | Not selected or assigned by the ORM                                            |

A database-managed field is not a general PHP access-control mechanism.
Its public property can be read, and assignment may be possible in PHP,
but persistence rejects a change relative to the accepted hydrated snapshot.
Applications must decide what data is trusted for model hydration.

## Explicit read projections

The ORM constructs and caches a quoted SELECT projection from the declared
model field metadata, instead of selecting every physical column. This
applies to ORM row reads through `findOne()`, `findOneFresh()`, `where()`
and `all()`. `count()` remains a count query. Conditions and hydration
still reject unknown model fields.

A model may represent a subset of a physical table while using its effective
table identity from S05. This does not bypass database constraints: omitted
required columns must still be satisfiable by the database when inserting.
The model is not a migration or schema diff specification.

## Public metadata contract

Both options are trailing parameters of `OField`:

- `database_managed: bool = false`.
- `generated: ?string = null`.
- `OField::VIRTUAL` and `OField::STORED` are the supported modes.
- Any non-null valid generated mode implies database management, even when
  `database_managed: false` is supplied. Other modes are rejected.

Examples:

```php
#[OField(type: OField::DECIMAL, precision: 22, scale: 4, generated: OField::STORED)]
public ?string $stored_amount = null;

#[OField(type: OField::DATETIME, nullable: false, timestamp_precision: 6, database_managed: true)]
public ?string $managed_at = null;
```

Effective `getModel()` metadata exposes per-field `database_managed` and
`generated`, plus the ordered `database_managed_fields` list.

The canonical field type rules are unchanged: use the corresponding nullable
PHP scalar property (including exact strings for DECIMAL, BIGINT UNSIGNED and
JSON). SQL nullability is independent of PHP nullability during transient
or unavailable states. Managed fields cannot declare non-null ORM defaults
or PHP property defaults, use PHP readonly, or combine with OPK or automatic
timestamp attributes. Generated fields cannot define a foreign-key reference.
Ordinary explicitly managed fields may retain a supported reference.
No generated primary key support is added by S03; ordinary auto-increment
identity remains a separate existing contract.

## Creation, hydration and persistence

- New model creation rejects input keys for managed fields, even if a
  supplied value is null. A new model's managed values are null.
- Existing records can hydrate declared managed fields through normal
  type normalization; `from()` requires a complete primary key.
  A partial existing model may temporarily have null managed values.
- Before save/delete, managed property values must match the original
  snapshot (or be null for new records). Reject modified/unset values.
  A property is not made PHP readonly.
- Managed fields are excluded from defaults applied by OFW, normal write
  validation, INSERT columns and UPDATE assignments. Database constraints
  govern the actual column values.
- Normal query condition typing and serialization work for managed fields.
  `get()` retains its type-specific formatting rules, including a required
  date/time format and required float formatting arguments.
  `toArray()` and `toJSON()` retain visible fields' canonical scalar values.
- Existing ordinary timestamp behavior is preserved.

## Refresh contract

```php
public function refreshDatabaseManagedFields(): void
```

For models with managed fields, an explicit refresh requires a persisted
model and a complete unchanged primary key. Models without managed fields
return without a refresh. Explicit refresh invalidates the process-local
result cache and executes a direct read of just the declared managed columns
by primary key, requiring exactly one row. All selected values are normalized
before any managed property or snapshot is updated.

Ordinary fields, including pending local edits and original values, are not
changed by an explicit refresh. Therefore a model may contain stale ordinary
values alongside current managed values calculated from the physical row.
Use `findOneFresh()` for a full current read; the database isolation level
continues to apply.

After a successful INSERT (after identity recovery), effective UPDATE or soft
delete, the ORM automatically refreshes managed values on the same connection.
There is no automatic commit, rollback or implicit transaction for this read.
Ordinary models and no-op saves do not acquire an extra managed-field query.
Hard deletion resets managed fields to null, marks the instance transient and
clears its original values; a later save can insert it again.

## Failure semantics

The framework-specific exceptions were subsequently organized
under the `Osumi\OsumiFramework\Exceptions` namespace during
C1.6c.2. This organizational change does not modify the accepted
S03 exception contracts or failure semantics.

`Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException` exposes
`wasWriteExecuted(): bool` and preserves the underlying exception.

| Failure                                      | Flag  | Model state                                                                     |
| -------------------------------------------- | ----- | ------------------------------------------------------------------------------- |
| Explicit refresh after valid identity checks | false | Previously held values remain unchanged                                         |
| Refresh after a successful SQL write         | true  | Managed values are reset to null and the successful write state is synchronized |

The flag describes SQL execution, not a transaction commit or an affected-row
count. In particular, do not blindly repeat an INSERT if its managed refresh
failed. Existing insert-identity failure handling (`OInsertIdentityException`)
remains distinct. Invalid transient or changed primary key input is rejected
before refresh. A valid explicit refresh invalidates cached results even if
the database read fails. No rollback of an application-owned transaction is
performed by the refresh method.

## Model generation and schema ownership

The JSON model definition format accepts:

```json
{
	"name": "stored_amount",
	"decorator": "OField",
	"attribute_type": "string",
	"type": "OField::DECIMAL",
	"precision": 22,
	"scale": 4,
	"generated": "OField::STORED"
}
```

`database_managed` is boolean; `generated` is null or an exact string
`"OField::VIRTUAL"` / `"OField::STORED"`. Invalid definitions, unsupported
attribute combinations and generation expressions in JSON model definitions
are rejected. `GenerateModelFromTask` and `OBuild` preserve metadata in PHP
models. A generation mode is not a SQL expression.

`OModel::toSQL()` throws a LogicException for any model containing managed
fields instead of emitting an incorrect physical schema. Therefore
`generateModel` cannot regenerate the DDL of such models. Author their
SQL migrations/DDL separately. Existing ordinary models retain their
supported SQL generation.

Generated model and list JSON components use the `scalar` pipe for managed
fields. It emits JSON scalar values with their canonical types, preserving
null, booleans, integers, approximate floats without presentation rounding,
exact decimal and unsigned strings, encoded JSON strings, temporal strings
and Unicode text. Template-like strings are not reinterpreted during
rendering. Non-finite JSON numbers are rejected. Existing presentation
formatting for ordinary fields is unchanged.

## MariaDB introspection

`GenerateModelFromDBTask` reads `IS_GENERATED`, `EXTRA` and
`GENERATION_EXPRESSION`, verifies consistency and preserves supported
column type metadata, including precision, scale, nullability and length.

- `NEVER` with no generation expression and no generated marker: ordinary column.
- `ALWAYS` with a nonempty supported expression marker and `VIRTUAL GENERATED`:
  VIRTUAL.
- `ALWAYS` with a nonempty supported expression marker and `STORED GENERATED`:
  STORED. MariaDB PERSISTENT columns expose the latter metadata.
- Unknown or inconsistent metadata, system-versioned period markers,
  generated automatic timestamp names and generated primary/foreign-key
  combinations outside the supported contract are rejected.

Expressions are inspected for metadata consistency, not interpreted,
reconstructed or emitted as DDL. SQL defaults or ON UPDATE behavior on
ordinary columns do not prove that the application intends ORM read-only
management. Introspection does not infer that policy; users explicitly
declare it and omit ORM defaults on managed fields. Arbitrary triggers,
schema constraints, collations, indexes and expressions remain outside
the S03 round-trip contract.

## Native MariaDB fixture and isolation

`tests/Fixtures/ORM/sql/c15g_mariadb_contract_generated.sql` is a separate
administrative fixture script, requiring explicit S03 DDL authorization.
The dedicated table `orm_contract_generated_records` uses InnoDB and contains:

| Column(s)                          | Physical contract                                                       |
| ---------------------------------- | ----------------------------------------------------------------------- |
| id                                 | INT AUTO_INCREMENT primary key                                          |
| quantity, unit_price, label        | INT, DECIMAL(12,4), VARCHAR(64)                                         |
| managed_revision                   | INT NOT NULL DEFAULT 1                                                  |
| managed_at                         | DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) |
| created_at, updated_at, deleted_at | DATETIME(3), deleted_at nullable                                        |
| virtual_quantity                   | INT VIRTUAL, NULLIF(quantity, 0)                                        |
| stored_amount                      | DECIMAL(22,4) PERSISTENT/STORED, quantity \* unit_price                 |
| virtual_label                      | VARCHAR(128) VIRTUAL, CONCAT(label, label)                              |
| stored_deleted                     | TINYINT(1) STORED, deleted_at IS NOT NULL                               |

The exact dedicated eight-table schema is verified: generated, JSON,
memberships, numeric, records, text, timestamps and unsigned records.

Use only `ofw10_orm_contract_test` and the effective account
`ofw10_orm_test@localhost` with the existing advisory lock
`ofw10_orm_s05_contract`, authorized external configuration file, enabled
constraints, identity and schema checks and empty-table verification.
Most tests are rollback-only. S15 interaction tests temporarily commit a
synthetic fixture with an explicit known primary key; the additional
S15 authorization is mandatory. Cleanup in finally rolls back a pending
transaction and removes the known row, then the harness verifies emptiness.
No test executes DDL or uses application databases.

The maintainer verified native metadata (13 columns, four generated) and
successful complete native test execution after the fixture, persistence,
refresh/deletion and cache stages.

## S15 consistency

S03 preserves the [S15 acceptance](ofw10-s15-orm-results-cache.md) policy.
Cache identity includes model identity and physical table; hydrated models
are independent instances. Direct SQL writes can leave cached ordinary and
generated values stale. Explicit managed refresh clears existing results,
including cached misses and entries from other model classes. The direct
refresh does not use or populate the result cache.

Successful ORM writes invalidate results; ordinary fresh queries clear the
cache and do not populate it. The native tests verify generated values
across external writes, fresh reads, successful and failed explicit
refresh, effective ORM UPDATE, soft/hard deletion, and transactions with
commit and rollback. Active transactions bypass cached rows and do not
retain transactional values in the cache.

This does not extend S15 to distributed synchronization, detection of all
external writes, automatic transaction orchestration or general locking.
The extended S15 performance comparison remains deferred.

## Evidence

Unit and simulated persistence tests:

- `tests/ORM/OModelSelectProjectionTest.php`
- `tests/ORM/OModelDatabaseManagedMetadataTest.php`
- `tests/ORM/OModelDatabaseManagedValuesTest.php`
- `tests/ORM/OModelDatabaseManagedPersistenceTest.php`
- `tests/ORM/OModelDatabaseManagedRefreshTest.php`
- `tests/Task/GenerateModelFromDatabaseManagedTest.php`
- `tests/Task/GenerateModelFromDBDatabaseManagedTest.php`
- `tests/Tools/OBuildDatabaseManagedComponentTest.php`

Native fixture models: `tests/Fixtures/ORM/Contracts/Generated/Record.php`,
`tests/Fixtures/ORM/Contracts/Generated/HardDeleteRecord.php` and
`tests/Fixtures/ORM/Contracts/Alpha/ProjectedRecord.php`.

Native tests in `tests/Integration/ORM/OModelMariaDbContractTest.php`:

- `testNativeModelProjectionOmitsUndeclaredPhysicalFields`
- `testNativeGeneratedColumnMetadata`
- `testNativeGeneratedColumnInsertAndUpdate`
- `testNativeGeneratedColumnExplicitRefreshAndNoOp`
- `testNativeGeneratedColumnDeletionLifecycle`
- `testNativeGeneratedColumnResultCacheRefresh`
- `testNativeGeneratedColumnResultCacheWritesAndTransactions`

Reproduce the full authorized native regression on Debian:

```bash
cd /home/dunedain/composer/framework && \
OFW_ORM_S05_ENABLE=I_ALLOW_TEST_WRITES \
OFW_ORM_S05_CONFIG="$HOME/.config/osumi-framework/orm-s05-mariadb.json" \
OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS \
php vendor/bin/phpunit && \
git diff --check
```

To select the six generated-column tests, add
`--filter testNativeGeneratedColumn` to PHPUnit; the independent projection
test runs in the full suite. Unauthorized native tests intentionally skip.

## Implementation history (functional commits)

| Commit                                                                                              | Description                                                           |
| --------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| [f362af0](https://github.com/osumionline/framework/commit/f362af0abb858a78f210af1af23fbbcb3544bdbe) | feat(orm): select explicitly declared model columns                   |
| [6d511b4](https://github.com/osumionline/framework/commit/6d511b4a90dd4bad6269dfe41ddd5b2dc17f0379) | feat(orm): introduce database-managed and generated field metadata    |
| [8c30dae](https://github.com/osumionline/framework/commit/8c30daea6877d5b183bd3b2a127f00250cc9a6f7) | feat(orm): protect database-managed field values                      |
| [e71f0c0](https://github.com/osumionline/framework/commit/e71f0c0ea45f6d8bc585bc20358cddb5abfc02c4) | feat(orm): exclude database-managed fields from writes                |
| [2ba9ed9](https://github.com/osumionline/framework/commit/2ba9ed92a036bef4ab6d060a5b1ba30a232c9713) | feat(orm): support explicit database-managed field refresh            |
| [37914ae](https://github.com/osumionline/framework/commit/37914ae484ffb6caf73aed07efe2b7cc64724eb2) | feat(orm): refresh database-managed fields after successful writes    |
| [c4a0a1b](https://github.com/osumionline/framework/commit/c4a0a1b7baf36579f40e8696bd9372b2f6c90158) | feat(orm): support database-managed fields in model generation        |
| [bd26444](https://github.com/osumionline/framework/commit/bd264445fab97eb38c4bbe87c21f0cedeaff0871) | feat(orm): preserve database-managed values in generated components   |
| [bdf88ef](https://github.com/osumionline/framework/commit/bdf88efe34d8f57a411e9e77ab536475b8d5b900) | feat(orm): support generated columns in MariaDB introspection         |
| [35a14ce](https://github.com/osumionline/framework/commit/35a14ceb99e176275ed7d69bda2be9bd41cb87f9) | test(orm): add isolated MariaDB generated column fixture              |
| [dd39bd6](https://github.com/osumionline/framework/commit/dd39bd6098c1428ad2dd2b12dd05b0d95e0a02b0) | test(orm): verify native generated column inserts and updates         |
| [a1263d0](https://github.com/osumionline/framework/commit/a1263d0f3143af5d4143c75531043547e3eac01e) | test(orm): verify native managed field refresh and deletion lifecycle |
| [425a0d0](https://github.com/osumionline/framework/commit/425a0d0d6507be91efa99b6bf580aeeb77e5d50c) | test(orm): verify generated field result cache coherence              |

Formatting-only commits are omitted from this table; the validated HEAD
includes them.

## Acceptance boundaries and continuity

S03 is accepted within the documented scope. It does not implement
arbitrary generated expressions as schema metadata, generated key recovery
beyond existing ordinary auto-increment identity, PHP readonly or immutable
after-insert fields, automatic discovery of application write policies,
schema migration reconstruction, distributed cache coherence, optimistic
locking or shared transaction coordination. No dependencies or PHP minimum
changes were introduced. The Composer version remains 9.12.2.

Subsequent C1.6 accepted shared transaction coordination and locking separately
in [S04](ofw10-s04-orm-transactions-and-locking.md). S03 refreshes remain on
the original PDO and do not own the transaction. An escaping failure
triggers the managed owner's rollback attempt; caught nested failures
make the outer scope rollback-only. If the owner catches a refresh
failure internally and returns normally, a successful write may commit.
The flag wasWriteExecuted() still describes execution, not commit.
SQL rollback does not rewind PHP instance state: discard/reload affected
models. External transaction ownership remains unchanged. See the
[current C1.6g checkpoint](ofw10-development-checkpoint-c16g.md).

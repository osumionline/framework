# OFW 10 - C1.4e ORM JSON type validation

## Status

- Development branch: `10.x-dev`.
- Development block: C1.4e.
- Functional acceptance: PASS.
- Model generation acceptance: PASS.
- Native MariaDB acceptance: PASS.
- Native result cache acceptance: PASS.
- Validation date: 2026-12-28.
- Native MariaDB version: 12.3.3.
- Validated implementation commit:
  [`5e60feb713064459c6555960bfc9fbf0f4cd6a22`](https://github.com/osumionline/framework/commit/5e60feb713064459c6555960bfc9fbf0f4cd6a22).
- Release status: pending OFW 10 stable release.

The maintainer confirmed successful execution of the test
suite after the final native JSON round-trip implementation.

Acceptance includes the dedicated MariaDB fixture and the
explicitly authorized committed result cache fixtures.

## Completed development blocks

| Block     | Description                             | Status |
| --------- | --------------------------------------- | ------ |
| C1.4e.1   | Lossless JSON document validation       | PASS   |
| C1.4e.2   | OField and OModel integration           | PASS   |
| C1.4e.3   | Persistence, queries and result cache    | PASS   |
| C1.4e.4a  | Model and component generation          | PASS   |
| C1.4e.4b  | Native MariaDB introspection            | PASS   |
| C1.4e.5a  | Native fixture and metadata validation  | PASS   |
| C1.4e.5b  | Native ORM round-trip and result cache  | PASS   |
| C1.4e.6   | Documentation and acceptance            | PASS   |

## Canonical JSON field contract

The native SQL JSON field type is represented by
`OField::JSON`.

Its PHP property type is `?string`.

Example:

```php
#[OField(type: OField::JSON)]
public ?string $payload = null;
```

A non-null value must contain a complete, valid,
UTF-8 encoded JSON document.

The ORM does not implicitly convert PHP arrays,
objects, integers, floats or booleans into JSON.

Applications must explicitly encode values when
necessary.

JSON documents retain their original representation:

- Whitespace.
- Object property order.
- Duplicate object keys.
- Numeric precision.
- Decimal trailing zeros.
- Unicode characters.
- JSON escape sequences.

The ORM does not decode and re-encode documents
during normalization or persistence.

## Validation

JSON value validation is centralized in:

- `src/ORM/OJsonType.php`.

The implementation uses PHP's native `json_validate()`
with a maximum depth parameter of 512.

The intrinsic byte capacity is derived from the
LONGTEXT contract.

The SQL maximum is 4294967295 bytes.

On 32-bit PHP, the effective limit is additionally
bounded by PHP_INT_MAX.

Actual database storage and document acceptance also
depend on MariaDB validation rules, available memory
and connection packet limits.

Validation covers:

- Model construction.
- Hydration.
- Direct property values before persistence.
- Query conditions.
- Model defaults.
- Generated model definitions.

Invalid JSON and invalid UTF-8 are rejected.

No additional PHP extension dependency has been
introduced.

## SQL NULL and JSON null

The following values remain distinct:

| PHP value  | Meaning                    |
| ---------- | -------------------------- |
| `null`     | SQL NULL                   |
| `'null'`   | JSON null document         |
| `'"null"'` | JSON string containing null |

The JSON null document is valid for a non-nullable
JSON field.

An empty PHP string is not a valid JSON document.

Empty JSON objects and arrays are represented by
the strings `'{}'` and `'[]'`.

## Serialization

JSON properties are returned as their original
encoded strings by:

- `get()`.
- `toArray()`.
- `toJSON()`.

The outer model JSON serialization encodes JSON
properties as strings.

It does not implicitly embed them as nested
decoded JSON objects.

Applications requiring structured JSON values
must explicitly decode them.

Duplicate object keys are accepted by the ORM
document validator.

This acceptance does not define the behavior
of application-level JSON decoding or HTTP
request validation.

## Schema metadata and restrictions

JSON fields:

- Use string-valued PHP properties.
- Retain the intrinsic LONGTEXT byte limit.
- Do not require a configurable maximum length.
- Cannot be primary keys.
- Cannot be foreign keys.
- Do not support UNSIGNED.
- Do not support numeric precision or scale.
- Do not support timestamp precision.

Unsupported definitions are rejected during
model metadata validation and generation.

The canonical SQL schema representation is JSON.

The ORM does not emit a redundant collation
clause for canonical JSON fields.

## Persistence and query semantics

JSON documents are bound as strings through PDO.

SQL NULL is bound using PDO's null parameter type.

JSON query conditions compare complete documents
byte by byte:

```sql
CAST(`payload` AS BINARY) = CAST(:payload AS BINARY)
```

Null conditions use SQL IS NULL.

The following documents are therefore distinct:

```json
{"a":1}
```

```json
{"a": 1}
```

```json
{"A":1}
```

Trailing whitespace also changes document identity.

This contract deliberately does not implement
semantic JSON equality.

A change affecting only whitespace is recognized
as a real change during model updates.

## Result cache integration

JSON documents retain their exact representation
in result cache keys.

Different encoded documents do not share cache
entries merely because they contain equivalent
JSON values.

SQL NULL and JSON null retain separate cache keys.

Native acceptance verifies:

- Independent cache entries for distinct documents.
- Preservation of trailing whitespace.
- Preservation of character case.
- Independence of hydrated model instances.
- Fresh reads after direct PDO writes.
- Cache invalidation after ORM updates and deletion.
- Transactional reads observing direct PDO writes.

The S15 result cache remains disabled during active
transactions.

Existing cache entry limits and byte budgets
remain applicable to JSON values.

## Model generation

SQL JSON fields are supported by:

- `GenerateModelFromTask`.
- `GenerateModelFromDBTask`.
- `OBuild`.
- Generated PHP model classes.
- Generated model components.

Generated PHP properties use `?string`.

Encoded JSON defaults preserve their original
content, including PHP-sensitive characters
such as backslashes, quotation marks, dollar
signs and control characters.

PHP string interpolation must not alter the
generated default document.

## MariaDB introspection

MariaDB exposes native JSON columns physically
as LONGTEXT with:

- Character set utf8mb4.
- Collation utf8mb4_bin.
- A JSON_VALID check constraint.

The original JSON declaration cannot always be
distinguished from an equivalent explicit
LONGTEXT declaration.

The supported introspection contract is:

| Physical representation                  | ORM type |
| ---------------------------------------- | -------- |
| Native MariaDB JSON                      | JSON     |
| Binary LONGTEXT with simple column check | JSON     |
| Binary LONGTEXT with simple table check  | JSON     |
| Ordinary LONGTEXT                        | LONGTEXT |
| Binary LONGTEXT without JSON check       | LONGTEXT |
| LONGTEXT with only a compound JSON check | LONGTEXT |
| Nonbinary LONGTEXT with JSON check       | LONGTEXT |

Detection requires an exact simple JSON_VALID
check for the inspected column.

Constraint matching is restricted to the
corresponding database and table.

Compound expressions are not interpreted as
equivalent JSON declarations.

The original name and level of a JSON check
constraint are not preserved during regeneration.

Arbitrary CHECK constraints and noncanonical
collations remain outside the faithful schema
round-trip acceptance scope.

## Default recovery

MariaDB may expose COLUMN_DEFAULT metadata
through its utf8mb3 system character set.

The native diagnostic confirmed that a supplementary
Unicode character in a JSON default can be replaced
with four question marks.

For example, the physical value:

```json
{"name":"é🚀","id":18446744073709551615,"amount":12.3400}
```

may be represented in metadata as:

```json
{"name":"é????","id":18446744073709551615,"amount":12.3400}
```

Introspection recovers the complete original
default through a read-only native DEFAULT query.

JSON defaults can be recovered on an empty
physical table using a null-extended join.

The recovered value is accepted only when it
matches the decoded metadata or an explicitly
supported lossy representation.

Both single-character and four-byte replacement
representations are covered for JSON defaults.

The ORM never reconstructs supplementary Unicode
characters by guessing their original value.

Unavailable or inconsistent defaults are rejected
explicitly.

Introspection does not insert temporary records.

## SQL default generation

Ordinary JSON defaults are emitted as quoted
SQL literals.

Documents containing backslashes or ASCII
control characters use the canonical hexadecimal
conversion expression:

```sql
DEFAULT (
    CONVERT(
        UNHEX('7B226C696E65223A225C6E5C74222C2270617468223A22433A5C5C746D70227D')
        USING utf8mb4
    )
)
```

The supported inverse introspection process
decodes the constant hexadecimal expression.

Arbitrary SQL default expressions are not
evaluated.

## Native MariaDB fixture

The permanent synthetic fixture is defined in:

- `tests/Fixtures/ORM/sql/c14e_mariadb_contract_json.sql`.

It creates:

- `orm_contract_json_records`.

The fixture contains:

- An auto-incrementing INT primary key.
- Native JSON fields.
- Nullable and non-nullable JSON values.
- SQL NULL and JSON null defaults.
- Supplementary Unicode defaults.
- Exact numeric JSON values.
- Escaped JSON defaults.
- Ordinary and binary LONGTEXT columns.
- Equivalent simple JSON_VALID constraints.
- Nonbinary and compound check constraints.
- DATETIME(3) automatic timestamps.

Fixture provisioning is performed separately
from PHPUnit.

The provisioning script requires the exact
previous dedicated schema, empty fixture tables
and the existing exclusive advisory lock.

It never drops or alters existing tables.

## Native round-trip verification

Native acceptance covers:

- Physical metadata.
- CHECK constraint recognition.
- Exact physical default values.
- Read-only introspection on an empty table.
- Generated PHP model metadata.
- Canonical SQL generation.
- ORM inserts and updates.
- Auto-increment identity recovery.
- Exact physical document bytes.
- Model hydration.
- All existing ORM read paths.
- SQL NULL and JSON null distinction.
- Binary document equality.
- JSON serialization.
- JSON document validation.
- Native rejection of invalid JSON.
- Timestamp preservation.
- Record deletion.
- Transactional and committed result cache behavior.

A JSON document exceeding 65535 bytes is
included in native round-trip tests.

The test document contains 33000 multibyte
characters and occupies 66002 UTF-8 bytes.

Maximum-capacity LONGTEXT allocations are
deliberately excluded from native testing.

The regenerated SQL is inspected but is not
executed against existing fixture tables.

## Integration test isolation

All native ORM integration tests use:

- Database: `ofw10_orm_contract_test`.
- Account: `ofw10_orm_test`.
- Advisory lock: `ofw10_orm_s05_contract`.

The exact seven-table dedicated schema is verified.

Authorization, effective database identity, account
identity, schema checks, empty-table verification,
rollback and cleanup remain mandatory.

JSON CHECK constraints must remain enabled.

Most native tests run inside rollback-only
transactions.

The native JSON result cache test temporarily
commits five synthetic records.

This test requires the existing explicit S15
committed fixture authorization.

The records are removed by their known primary
keys, including when a test fails.

No application database is authorized.

Credentials remain outside the repository.

## Regression test coverage

Relevant regression files:

- `tests/ORM/OJsonTypeTest.php`
- `tests/ORM/OModelJsonTypeTest.php`
- `tests/ORM/OModelJsonPersistenceTest.php`
- `tests/Task/GenerateModelFromJsonTypeTest.php`
- `tests/Task/GenerateModelFromDBJsonTypeTest.php`
- `tests/Integration/ORM/OModelMariaDbContractTest.php`

Relevant native test methods:

- `testNativeJsonFixtureDefaults`
- `testNativeJsonIntrospectionOnEmptyTable`
- `testNativeJsonModelRoundTrip`
- `testNativeJsonResultCacheSeparation`

Native integration tests are executed on Debian
using the existing authorized private configuration.

```bash
OFW_ORM_S05_ENABLE=I_ALLOW_TEST_WRITES \
OFW_ORM_S05_CONFIG="$HOME/.config/osumi-framework/orm-s05-mariadb.json" \
OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS \
php vendor/bin/phpunit
```

## Implementation history

| Commit  | Description                         |
| ------- | ----------------------------------- |
| d5db379 | Lossless JSON validation            |
| 767c175 | JSON integration into the ORM       |
| 8ea2e37 | JSON persistence and query contract |
| 5e3f63b | Model and component generation      |
| b87c2e9 | MariaDB JSON introspection          |
| e444f43 | Native fixture and introspection    |
| 5e60feb | Native round-trip and result cache  |

## Acceptance boundaries

C1.4e is accepted within the documented scope.

This acceptance does not claim:

- Semantic JSON document equality.
- Automatic PHP-to-JSON conversion.
- JSON path queries.
- JSON-specific indexing.
- Preservation of arbitrary CHECK expressions.
- Complete preservation of arbitrary collations.
- Identical PHP and MariaDB document depth limits.
- Maximum-capacity LONGTEXT allocations.
- A new standalone JSON performance benchmark.
- Completion of the final field naming migration.

Legacy OField::TEXT and OField::NUMBER retain
their existing meanings.

Native SQL TEXT remains pending the versioned
naming migration.

## Development continuity

The canonical SQL type work is accepted within
its current scope.

OFW-S02 must retain its pending native SQL TEXT
and compatibility migration items until the
final development stage.

The next ORM concern to review is OFW-S03:
database-generated columns and read-only fields.

The current implementation must be audited
before selecting a public API.

The audit should distinguish:

- Database-generated values.
- PHP readonly properties.
- Fields immutable after insertion.
- Database-managed fields excluded from writes.
- Physical columns not declared in the model.

OFW-S04 shared transaction coordination and
explicit locking remains a subsequent priority.

The remaining ORM, HTTP, performance and
compatibility contracts must be reviewed against
the agreed development backlog.

The Composer version remains 9.12.2 until
release preparation.

The minimum supported PHP version remains 8.5.

OFW 10.1, 10.2 and 10.3 remain separate
planned releases.

Previous validation documents:

- [Development checkpoint C1.4d.1](ofw10-development-checkpoint-c14d1.md)
- [C1.4d textual type validation](ofw10-c14d-orm-textual-types.md)
- [S05 ORM contract](ofw10-s05-orm-contract.md)
- [S01 timestamp precision](ofw10-s01-orm-timestamp-precision.md)
- [S15 ORM result cache](ofw10-s15-orm-results-cache.md)
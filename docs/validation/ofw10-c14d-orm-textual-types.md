# OFW 10 - C1.4d ORM textual type validation

## Status

- Development branch: `10.x-dev`.
- Development block: C1.4d.
- Functional acceptance: PASS.
- Model generation acceptance: PASS.
- Native MariaDB acceptance: PASS.
- Validation date: 2026-12-27.
- Validated implementation commit:
  [`0e5db2b6ca10d092005f5bfeaca679a168765afb`](https://github.com/osumionline/framework/commit/0e5db2b6ca10d092005f5bfeaca679a168765afb).
- Release status: pending OFW 10 stable release.

The maintainer confirmed successful execution of the complete
test suite on Windows and the authorized native MariaDB suite
on Debian after the final textual round-trip correction.

## Completed development blocks

| Block    | Description                                     | Status |
| -------- | ----------------------------------------------- | ------ |
| C1.4d.1  | CHAR and Unicode-aware VARCHAR                  | PASS   |
| C1.4d.2  | Intrinsically byte-limited text types           | PASS   |
| C1.4d.3a | JSON-to-model generation and OBuild integration | PASS   |
| C1.4d.3b | MariaDB-to-model generation                     | PASS   |
| C1.4d.4  | Native MariaDB validation                       | PASS   |
| C1.4d.5  | Documentation and acceptance                    | PASS   |

## Canonical textual field contract

| ORM type   | PHP property | Limit unit          | Maximum            |
| ---------- | ------------ | ------------------- | ------------------ |
| CHAR       | `?string`    | Unicode code points | 255                |
| VARCHAR    | `?string`    | Unicode code points | Configured maximum |
| TINYTEXT   | `?string`    | Bytes               | 255                |
| MEDIUMTEXT | `?string`    | Bytes               | 16777215           |
| LONGTEXT   | `?string`    | Bytes               | 4294967295         |

CHAR and VARCHAR require a positive maximum length.
CHAR additionally limits that maximum to 255 code points.

VARCHAR remains subject to MariaDB column and row size limits.

TINYTEXT, MEDIUMTEXT and LONGTEXT use their intrinsic SQL
capacity rather than a user-configurable maximum.

On 32-bit PHP, the effective LONGTEXT byte limit is bounded
by PHP_INT_MAX. The exact SQL maximum remains available
through OTextType::LONGTEXT_MAX_BYTES.

Actual storage capacity also depends on PHP memory limits
and MariaDB connection and packet configuration.

## UTF-8 validation

Canonical textual fields accept valid UTF-8 strings.

The ORM preserves the original string without automatic
trimming, padding or Unicode normalization.

CHAR and VARCHAR count Unicode code points rather than
UTF-8 bytes or grapheme clusters.

Byte-limited textual types validate both the intrinsic
byte limit and UTF-8 validity.

Large strings are validated in bounded chunks of up to
1048576 bytes, adjusting chunk boundaries to avoid splitting
valid UTF-8 code points.

No mbstring dependency has been introduced.

Validation covers:

- Model construction and normalization.
- Model hydration.
- Direct property values before persistence.
- Query conditions.
- Field defaults.
- Generated model definitions.

SQL NULL remains distinct from an empty string and from
the literal string "NULL".

## Primary and foreign keys

CHAR and VARCHAR can be used as non-autoincrementing
primary keys.

TINYTEXT, MEDIUMTEXT and LONGTEXT cannot be used as primary
or foreign key fields within the supported ORM contract.

Invalid textual field definitions are rejected during
model metadata validation and model generation.

Native round-trip acceptance covers a CHAR primary key.
Foreign key definition restrictions are additionally covered
by generation and introspection tests.

## CHAR storage semantics

The PHP model preserves the assigned CHAR value without
padding or trimming.

MariaDB can remove trailing spaces when retrieving CHAR
values under its normal SQL mode.

PAD_CHAR_TO_FULL_LENGTH changes retrieval behavior by
returning the padded value.

VARCHAR retains trailing spaces.

The ORM does not attempt to reconstruct trailing spaces
that MariaDB has removed from a stored CHAR value.

## Model generation and introspection

The following operations support canonical textual types:

- JSON model definition validation.
- PHP model generation through OBuild.
- Model attribute and property type generation.
- Effective field metadata.
- SQL schema generation.
- Database introspection through GenerateModelFromDBTask.

Canonical textual types retain string-valued properties,
nullability, supported defaults and applicable length metadata.

Invalid and unsupported definitions are rejected explicitly.

SQL TEXT is intentionally excluded from faithful schema
round-trip acceptance until the final naming migration.

Its historical database introspection mapping to LONGTEXT
is temporarily preserved.

## MariaDB textual default metadata

MariaDB can expose COLUMN_DEFAULT metadata using utf8mb3
even when the connection and physical column use utf8mb4.

Supplementary Unicode characters can consequently be
replaced with question marks in metadata.

The ORM reads hexadecimal default metadata together with
its reported character set.

Potentially lossy textual defaults are recovered through
read-only native DEFAULT(column) queries when necessary.

Character-based fields require an existing physical row
for this recovery.

Byte-limited textual defaults can also be evaluated on an
empty table using a null-extended join.

The recovered default is accepted only when it matches the
decoded metadata or its expected lossy representation.

When the exact value cannot be verified, introspection
fails explicitly instead of silently generating a corrupted
default.

This includes ambiguous question marks in CHAR or VARCHAR
default metadata when the table is empty.

In such cases, the maintainer must supply the exact default
through an explicit model definition.

Database introspection never inserts temporary application
records to recover defaults.

## Default literal generation

Ordinary canonical textual defaults are emitted as quoted
SQL strings with escaped apostrophes.

Values containing backslashes or ASCII control characters
are emitted using an explicit hexadecimal conversion:

```sql
DEFAULT (CONVERT(UNHEX('433A5C746D705C66696C65') USING utf8mb4))
```

This preserves the original UTF-8 bytes independently of
NO_BACKSLASH_ESCAPES.

The expression above represents the string `C:\tmp\file`.

The inverse database introspection process recognizes the
supported hexadecimal expression and decodes it without
executing arbitrary SQL expressions.

Unsupported default expressions remain explicitly rejected.

Native SQL expression tests and administrative temporary
table probes validated the supported representations under
both backslash escape modes.

## Native MariaDB validation

The native textual fixture is defined in:

- `tests/Fixtures/ORM/sql/c14d_mariadb_contract_text.sql`

It creates the dedicated synthetic table:

- `orm_contract_text_records`

The fixture contains:

- A non-autoincrementing CHAR(4) primary key.
- CHAR(4) and VARCHAR(4) fields.
- TINYTEXT, MEDIUMTEXT and LONGTEXT fields.
- DATETIME(3) automatic timestamps.
- Unicode, escaped, nullable and literal textual defaults.

Native integration tests verify:

- Physical table and column metadata.
- Exact default recovery.
- Generated SQL definitions.
- Model regeneration through database introspection.
- ORM insertion, retrieval, update and deletion.
- Fresh and ordinary read operations.
- Query conditions and count operations.
- JSON serialization of model properties.
- Invalid UTF-8 and excessive length rejection.
- Exact preservation of stored values.
- SQL NULL and empty string distinction.
- CHAR trailing-space behavior.
- Timestamp preservation during updates.

## Boundary validation

The native round-trip tests include:

| Type       | Tested value             |
| ---------- | ------------------------ |
| CHAR       | Four Unicode code points |
| VARCHAR    | Four Unicode code points |
| TINYTEXT   | 255 UTF-8 bytes          |
| MEDIUMTEXT | 65540 UTF-8 bytes        |
| LONGTEXT   | 65544 UTF-8 bytes        |

The MEDIUMTEXT and LONGTEXT payloads exceed the native SQL
TEXT capacity without allocating extremely large strings.

Their exact upper limits are independently verified through
unit-level byte-length validation.

Native MariaDB rejection of a 256-byte ASCII TINYTEXT
value is tested separately from ORM rejection of an
oversized multibyte string.

The native rejection test checks the relevant database error
and verifies that the previously stored value remains intact.

During development, an oversized multibyte value produced
MariaDB error 1366 rather than the expected length error.

The final native boundary test uses ASCII to isolate length
validation from multibyte processing.

## Integration test isolation

All native ORM integration tests use the dedicated database:

- `ofw10_orm_contract_test`

The restricted test account remains:

- `ofw10_orm_test`

The existing authorization, identity, schema, advisory lock,
empty-table, transaction rollback and cleanup checks remain
mandatory.

No application database is authorized for these tests.

Permanent fixture schema changes are applied separately,
never automatically by the integration tests.

Credentials remain outside the repository.

## Regression test coverage

Relevant regression files:

- `tests/ORM/OModelCharacterTypeTest.php`
- `tests/ORM/OModelByteLimitedTextTest.php`
- `tests/ORM/OModelTextSqlDefaultTest.php`
- `tests/Task/GenerateModelFromTextTypeTest.php`
- `tests/Task/GenerateModelFromDBTextTypeTest.php`
- `tests/Integration/ORM/OModelMariaDbContractTest.php`

Relevant native test methods:

- `testNativeTextFixtureDefaults`
- `testNativeTextDefaultRecovery`
- `testNativeTextSqlDefaultLiterals`
- `testNativeTextualModelRoundTrip`

## Implementation history

| Commit  | Description                                  |
| ------- | -------------------------------------------- |
| fc550c9 | CHAR and Unicode-aware VARCHAR               |
| dce2b96 | Byte-limited textual types                   |
| b7f9270 | Textual model generation                     |
| 4fbd6f6 | MariaDB textual introspection                |
| 43fc87f | Native textual fixture                       |
| aace6b4 | Escaped MariaDB default decoding             |
| 99d1f90 | Lossy textual default recovery               |
| a2af5a0 | Mode-independent default preservation in DDL |
| 0e5db2b | Native textual ORM round-trip acceptance     |

## Compatibility and pending migration

Legacy OField::TEXT continues to represent VARCHAR(max)
and retains its legacy byte-based validation behavior.

Legacy OField::NUMBER also retains its current meaning.

Neither legacy constant is redefined as part of C1.4d.

The final naming migration must safely convert existing
application model definitions before OField::TEXT can
represent the native SQL TEXT type.

The migration must account for PHP model declarations,
JSON model definitions, generated models and idempotence.

Existing legacy SQL literal behavior remains outside the
canonical textual default acceptance scope and should be
reviewed during final compatibility validation.

## Acceptance boundaries

C1.4d is accepted within the documented conditions.

This acceptance does not claim:

- Native allocations at the maximum MEDIUMTEXT or LONGTEXT
  storage capacities.
- Faithful native SQL TEXT schema round-trips.
- Recovery of unverifiable textual default metadata.
- Preservation of trailing spaces removed by MariaDB CHAR
  retrieval semantics.
- A new standalone textual performance benchmark.
- Completion of the final naming migration.

## Development continuity

The next development block is C1.4e: native SQL JSON
field support.

Subsequent work must also include:

- Remaining ORM contracts.
- Deferred S15 extended performance comparison.
- Final regression and compatibility validation.
- Versioned naming migration.
- OFW 10.0 release preparation and Packagist verification.

The published Composer version remains 9.12.2 until
release preparation.

The minimum supported PHP version remains 8.5.

OFW 10.1, 10.2 and 10.3 remain separate planned releases.

Previous validation documents:

- [Development checkpoint C1.4d.1](ofw10-development-checkpoint-c14d1.md)
- [S05 ORM contract](ofw10-s05-orm-contract.md)
- [S01 timestamp precision](ofw10-s01-orm-timestamp-precision.md)
- [S15 ORM result cache](ofw10-s15-orm-results-cache.md)

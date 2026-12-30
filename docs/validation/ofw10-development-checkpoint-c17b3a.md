# OFW 10 - Development checkpoint C1.7b.3a

## Status (2026-12-31)

- Repository: `osumionline/framework`; branch: `10.x-dev`.
- Last functional/validation commit: [8a0b935c0246ba16cc78e757389bb3deb3e3b517](https://github.com/osumionline/framework/commit/8a0b935c0246ba16cc78e757389bb3deb3e3b517).
- Reviewed pre-documentation HEAD: [20c06877bfbc31ea354a723f511ae66e7896572d](https://github.com/osumionline/framework/commit/20c06877bfbc31ea354a723f511ae66e7896572d).
- Maintainer confirmed the tests passed and the changes were pushed through
  C1.7b.3a. S06 remains **in progress**. This is a development checkpoint,
  not S06 acceptance or a release. Native evidence is from the maintainer's
  runs, not a new execution performed while preparing this document.
- Composer still declares 9.12.2; declared PHP minimum is 8.5. No release
  or Packagist publication has taken place for 10.0.
- The previous checkpoint and acceptance documents are historical. The
  later acceptance documents supersede older pending-status statements.

## Completed work and acceptance boundaries

| Area | State | Evidence |
| --- | --- | --- |
| Routing, model/DTO metadata caches, profiler, reproducible benchmarks | Implemented; final comparison and regression pending | benchmarks and regression tests |
| OLog concurrency | Published separately in 9.12.2, merged into 10.x-dev | [OLog benchmark](olog-9.12.2-benchmark.md) |
| C1.1 — S05 table identity, recursive model discovery, composite keys | Accepted within scope | [S05](ofw10-s05-orm-contract.md) |
| C1.2 — S01 timestamp precision | Accepted within scope | [S01](ofw10-s01-orm-timestamp-precision.md) |
| C1.3 — S15 bounded ORM result cache | Functional/native/initial benchmark acceptance; extended comparison deferred | [S15](ofw10-s15-orm-results-cache.md) |
| C1.4 — S02 canonical SQL types | Numeric and textual contracts plus JSON accepted in current scope; naming migration and native SQL TEXT pending | [C1.4d](ofw10-c14d-orm-textual-types.md), [C1.4e](ofw10-c14e-orm-json-type.md) |
| C1.5 — S03 generated and database-managed fields | Accepted including native persistence, refresh, lifecycle and S15 behavior | [S03](ofw10-s03-orm-database-managed-fields.md) |
| C1.6 — S04 shared transactions and explicit locking | Accepted within scope | [S04](ofw10-s04-orm-transactions-and-locking.md) |
| C1.7 — S06 schema metadata | In progress through C1.7b.3a; table collation introspection and explicit constraints/indexes pending | This checkpoint |

## Current ORM contract

Canonical signed/unsigned TINYINT, SMALLINT, MEDIUMINT, INT and BIGINT,
FLOAT, DOUBLE, exact DECIMAL, CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT, LONGTEXT
and JSON are supported within their documented boundaries. BIGINT UNSIGNED
and DECIMAL use exact strings. CHAR/VARCHAR count Unicode code points;
intrinsically byte-limited text types count bytes and validate UTF-8.
JSON uses exact already encoded strings, binary whole-document equality
and distinguishes SQL NULL from the JSON document null. No mbstring or new
dependency is required. Native SQL TEXT and the nomenclature migration
remain pending: legacy TEXT maps to VARCHAR(max) with byte-based validation;
legacy NUMBER maps to INT(11).

Explicit SELECT projections allow models to omit physical columns.
`OField(database_managed: true)` excludes a field from ORM writes.
`generated: OField::VIRTUAL`/`OField::STORED` implies management.
The same-connection managed-field refresh occurs after INSERT, effective
UPDATE and soft delete; it does not implicitly commit/rollback or
reload ordinary fields. `refreshDatabaseManagedFields()` explicitly refreshes
just these values and invalidates S15; `findOneFresh()` reloads a full row.
Failed refreshes distinguish whether a write already executed.
Hard deletion resets managed values. Model generation and read-only
introspection preserve supported metadata, not SQL expressions; DDL for
managed fields remains application-owned. See the detailed S03 acceptance
for definitions, failures and limitations.

### Shared transactions and locking

The default PDO is reused by all ORM models with the same registered
connection context. ODB::transaction() coordinates outer begin, commit
and rollback, accepts a typed PDO callback and returns its mixed result.
Nested callbacks participate, with rollback-only on escaped nested
failure and no savepoints. Context guard rejects detected changes
to core, config, container, settings or registered PDO. Raw PDO
transactions remain application-owned.

findOneForUpdate() and where()/all() with for_update: true require an
active transaction and bypass/invalidate S15. Managed scopes invalidate
results at entry and exit, including direct-SQL-only callbacks. Raw
PDO transactions invisible to the ORM need explicit cache handling.
S03 refreshes remain on the same PDO and do not independently finalize
transactions; rollback does not restore PHP model state. See S04 for
full error, ownership and isolation limits. Framework exceptions live
in src/Exceptions.

## C1.7 — S06 progress and decisions

### C1.7a — Physical table metadata and comments (validated)

The maintainer selected a single optional class attribute
`Osumi\OsumiFramework\ORM\OTable`, rather than distributing table
metadata across several attributes or overloading the fields. Its
current constructor accepts `name: ?string = null`,
`comment: string = ''` and (since C1.7b.1) `collation: ?string = null`.
The physical name belongs here for new models. The existing
`protected static function getTableName(): string` override remains
supported; both mechanisms may coexist only when their explicit physical
names agree exactly. Historical snake_case inference remains the fallback.
The attribute is not inherited; multiple declarations are rejected.
Identifiers retain the existing ASCII safe syntax and exact case.
Explicit physical names, not class-name inference, drive ORM SQL.

Comments are independent metadata on OTable, OPK, OField and the
automatic timestamp attributes. ORM reflection, JSON-based model
generation and reverse generation preserve comments rather than
interpreting them as PHP interpolation or template placeholders.
The metadata contract and the DDL serialization contract are distinct:
not every string that can be represented in a PHP model is reproducible
as MariaDB DDL. `OSqlComment::quote()` validates the DDL-safe subset:

- Valid UTF-8; length in Unicode code points, not bytes.
- Maximum 1024 (column) and 2048 (table).
- No supplementary Unicode characters, backslashes or C0/C1 controls
  other than TAB, LF and CR.
- Single quotes are doubled; no SQL mode-dependent escape sequences.
- Empty comment metadata remains empty; no unnecessary COMMENT clause.
- Incompatible comments cause explicit DDL failure rather than
  approximation, truncation or silent loss. Such schemas require external DDL.

MariaDB 12.3.3 comment probes on the dedicated schema established that
BMP Unicode and doubled quotes round-trip, while supplementary Unicode
did not round-trip faithfully. Backslash handling differed between the
standard SQL mode and NO_BACKSLASH_ESCAPES. Hex literals, character-set
introducers and constant expressions were rejected in COMMENT positions
in the tested server. The column/table length limits were checked with
ASCII and BMP Unicode. These are observations on the validated server,
not a promise about every MariaDB version or all possible comment strings.
The probe table was removed and the original fixture tables remained empty.

Model definitions accept optional `table` metadata with `name`,
`comment` and now `collation`, while field definitions preserve comments
on supported decorators. OBuild validates recognized keys and safe
physical names; generated source escapes comments without interpreting
template markers. `GenerateModelFromDBTask` recovers physical table names
and comments (including binary UTF-8 conversion of information_schema
metadata), preflights table/class identifiers and class-name collisions
before creating files, and does not overwrite existing models. It
preserves the physical name in OTable even when the class name differs.

A ninth native fixture, `orm_contract_schema__Records`, was installed
through the specifically authorized administrative SQL script
`tests/Fixtures/ORM/sql/c17a3c_mariadb_contract_schema.sql`.
`testNativeSchemaMetadataRoundTrip()` checks exact table/column comments
with quotes, BMP Unicode, template placeholders and the string "0",
physical naming, keys, timestamps and generated PHP/DDL. Metadata is
read under both SQL modes and utf8mb4/latin1 result character sets.
CRUD verifies that the generated model uses the original table.
The separate administrative replay
`tests/Fixtures/ORM/sql/c17a3c2_mariadb_contract_schema_replay.sql`
compares the corresponding CREATE TABLE against the original fixture
under both SQL modes. The maintainer confirmed the expected results.
It uses explicit authorization, root@localhost, strict checks and the
existing advisory lock, with pre/post schema and emptiness checks.
Replay is not part of PHPUnit. No application schema is used.

### C1.7b — Collations

| Block | State | Functional evidence |
| --- | --- | --- |
| C1.7b.1 | Declared table/column collations and SQL generation validated | [06849b0](https://github.com/osumionline/framework/commit/06849b01163ef0ccf82831018316b985a07f4f47) |
| C1.7b.2 | JSON-based generation and validation of collation declarations validated | [24e816a](https://github.com/osumionline/framework/commit/24e816ae6fbb6734681a58b34c0abf45798eef67) |
| C1.7b.3a | Physical column collation introspection validated | [8a0b935](https://github.com/osumionline/framework/commit/8a0b935c0246ba16cc78e757389bb3deb3e3b517) |
| C1.7b.3b | Physical table collation introspection | Next |
| C1.7b.4 | Expanded native validation/replay with differing table and column collations | Pending |

`OSqlCollation::DEFAULT_COLLATION` is `utf8mb4_unicode_ci`, preserving
historical DDL. `OSqlCollation::assertValid(?string)` accepts null or
a syntactically safe lowercase name matching
`\Autf8mb4_[a-z0-9]+(?:_[a-z0-9]+)*\z`. It does not check actual
server availability. No new dependency or general character-set support
is introduced.

OTable, OField and OPK expose optional `collation: ?string`, appended
to constructor parameters where necessary for compatibility. The
model schema retains declarations (`table_collation` and each field's
`collation`), including null, rather than replacing them with resolved
defaults. For supported text types, `toSQL()` explicitly emits the
column declaration when present, otherwise the table declaration,
otherwise the historical default. Table DDL uses utf8mb4 and the
effective table collation. Text types supported by this rule are
CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT, LONGTEXT and legacy TEXT (VARCHAR).
Existing field/primary/foreign-key validity restrictions still apply.
Non-text/JSON types cannot declare a non-null collation; automatic
timestamp attributes have no collation parameter. JSON keeps its
separate SQL representation and binary whole-document equality.
No Unicode normalization or collation-aware comparison is added in PHP;
ordinary database comparisons depend on actual MariaDB collations.
S15 caching semantics are unchanged. S03 prohibits DDL on managed models.

OBuild and JSON generation preserve optional table and field collations.
The shared field-definition validator permits collation metadata only
on OField/OPK, including null; a non-null collation requires a supported
textual field type (including inference of VARCHAR from a string
OField). Table collation may be a valid string or null. Unknown
table metadata is rejected. Automatic timestamp definitions reject the
collation key even if null.

C1.7b.3a obtains `CHARACTER_SET_NAME` and `COLLATION_NAME` from
information_schema.COLUMNS. For textual columns supported by the ORM,
`readColumnCollation()` requires charset utf8mb4 and a syntactically
valid physical collation; missing, invalid or unsupported metadata
fails instead of substituting the framework default. Generated columns
with supported textual types retain this metadata; S03 still prevents
DDL regeneration for those models. MariaDB JSON recognition remains
based on the supported physical representation/check metadata: recognized
JSON receives no column collation declaration, ordinary LONGTEXT does.
The character set used to recover COLUMN_DEFAULT metadata is a distinct
concern. Each supported introspected text column receives an explicit
physical collation even if it matches the table's default; the original
declared versus inherited distinction cannot be recovered reliably.

The current `getTables()` does **not** read TABLE_COLLATION and
`generateTable()` does not yet populate table.collation. A generated
model from a non-default physical table therefore cannot yet be relied on
to reproduce its table-level collation. Do not mark the overall
collation contract as complete.

Relevant tests (all under tests/):
- ORM/OModelTableMetadataTest.php and ORM/OModelCollationTest.php.
- Task/GenerateModelFromTableMetadataTest.php,
  Task/GenerateModelFromDBTableMetadataTest.php and
  Task/GenerateModelFromCollationTest.php.
- Task/GenerateModelFromDBCanonicalTypeTest.php,
  Task/GenerateModelFromDBTextTypeTest.php,
  Task/GenerateModelFromDBJsonTypeTest.php and
  Task/GenerateModelFromDBDatabaseManagedTest.php.
- Integration/ORM/OModelMariaDbContractTest.php:
  testNativeSchemaMetadataRoundTrip, testNativeTextualModelRoundTrip,
  testNativeGeneratedColumnMetadata and testNativeJsonIntrospectionOnEmptyTable.

C1.7a implementation/validation commits:
[0131cd5](https://github.com/osumionline/framework/commit/0131cd5a91f39dbcb5ac616697f57be98ebd02fc),
[907e638](https://github.com/osumionline/framework/commit/907e63826510eb258f328fd8ede1cf525956c600),
[3b132a0](https://github.com/osumionline/framework/commit/3b132a03f6659765bc0e3e17ad4eb180314ab3c7),
[e6dc45e](https://github.com/osumionline/framework/commit/e6dc45e9a7a8c2eff60206a36a17215dc3d48c71),
[75ec145](https://github.com/osumionline/framework/commit/75ec145f7ec0522affcf8a276b27f797db760637).

## Next development task

**C1.7b.3b — physical table collation introspection.** Audit the actual
HEAD first. The proposed small block is to read TABLE_COLLATION in
`GenerateModelFromDBTask::getTables()`, validate representability using
the already agreed utf8mb4 identifier contract and carry it through
getPK(), getRefs() and generateTable() into `OTable(collation: ...)`.
Review missing metadata (including non-table objects such as views) and
unsupported charsets without silently defaulting; no new policy for views
or arbitrary charset aliases has been agreed. Review MariaDB's UCA
collation naming only if actual physical metadata requires it; do not
relax the validator speculatively. Add mocked tests for valid differing
table/column collations and missing/invalid metadata, plus native
assertions in the existing protected schema round-trip. No DDL change
should be required for this first block; confirm this during the audit.

**C1.7b.4 — expanded native validation**: review a fixture with explicit
table and different textual column collations; verify generated
metadata, safe CREATE TABLE replay and behavior against real MariaDB,
including JSON's independent semantics where applicable. If DDL is
necessary, plan a separate authorized administrative change and maintain
the exact schema/cleanup contract. No automatic DDL from PHPUnit.

**Remaining S06**: the agreed design direction is to keep optional
`foreign_keys` and `indexes` arrays in OTable, with explicit names,
ordered physical column lists, referenced table/columns and uniqueness
for indexes. This is a design direction, not implemented API. Audit the
existing single-field ref behavior, compatibility and physical
constraints before specifying exact names, shapes, supported actions,
validation and DDL/introspection rules. Preserve existing legacy ref
behavior where compatible; do not silently drop unsupported constraints.
Review CHECK constraints and other metadata separately; complete
schema reconstruction and arbitrary SQL expressions are not assumed.
No S07 work is included here. Only close S06 after agreed acceptance
and native validation.

## Remaining development backlog (review, not automatic inclusion)

1. Complete S06 from C1.7b.3b (table collations, expanded native validation,
   explicit constraints/indexes and agreed acceptance).
2. S07 clock, workers and connection lifecycle.
3. S08 recursive routing discovery; S09 injected service identity.
4. S10–S14 HTTP/JSON responses and errors, CORS, JSON request validation,
   explicit DTO sources and structured validation errors.
5. S16–S18 database instrumentation, OCache robustness and strict
   environment configuration.
6. Deferred benchmarks including extended S15 comparison, global
   performance, regression and compatibility checks including PHP 8.5.
7. Final idempotent naming migration (legacy TEXT to VARCHAR, NUMBER to
   the appropriate canonical integer type) for PHP source, JSON model
   definitions and generated models. Only after safe migration may
   OField::TEXT mean actual SQL TEXT. Review byte/code-point and integer
   compatibility implications; no blind replacements.
8. Explicit release preparation, version update, publication on GitHub
   and Packagist, verification and smoke tests.
9. Resume Void Universe A1.2 ORM persistence and migrations using stable
   OFW 10.0, without vendor edits or forks.

OFW 10.1 remains reserved for MCP, 10.2 for OMetadata/OpenAPI/sitemap/robots,
10.3 for WebSockets. Do not bring these features forward.

## Native integration environment

- MariaDB 12.3.3, dedicated database `ofw10_orm_contract_test`.
- Effective test account `ofw10_orm_test@localhost`.
- Private configuration `/home/dunedain/.config/osumi-framework/orm-s05-mariadb.json`.
- Advisory lock `ofw10_orm_s05_contract`.
- Exact nine InnoDB tables: `orm_contract_generated_records`,
  `orm_contract_json_records`, `orm_contract_memberships`,
  `orm_contract_numeric_records`, `orm_contract_records`,
  `orm_contract_schema__Records`, `orm_contract_text_records`, `orm_contract_timestamps`,
  `orm_contract_unsigned_records`.
- Fixtures: `tests/Fixtures/ORM/sql/`. The S06 schema fixture/replay scripts
  are administrative operations only. The user dunedain is not in sudoers;
  use the actual root account only when a separately authorized DDL step
  requires it. Native suite:
  `tests/Integration/ORM/OModelMariaDbContractTest.php`.
- S04 additionally uses `withAuthorizedIndependentDatabase()` for distinct,
  independently verified PDO sessions; existing committed-fixture
  authorization applies, with bounded session lock waits and cleanup.
- Maintain existing `withAuthorizedDatabase()` / `assertDedicatedSchema()`,
  credential location, authorization, effective identity, constraints,
  advisory lock, rollback, cleanup by known identities and pre/post empty
  verification. DDL is separate and specifically authorized, never part
  of PHPUnit; no application database.

Full native suite (Debian):

```bash
cd /home/dunedain/composer/framework && \
OFW_ORM_S05_ENABLE=I_ALLOW_TEST_WRITES \
OFW_ORM_S05_CONFIG="$HOME/.config/osumi-framework/orm-s05-mariadb.json" \
OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS \
php vendor/bin/phpunit && \
git diff --check
```

## Working conventions

- Maintainer Iñigo Gorosabel applies, tests, commits and pushes each small
  block. Verify the actual branch before each next block. Do not claim
  changes applied until confirmed.
- PHP strict types and explicit typing. Code, comments, PHPDoc and
  commit messages in English; conversation and explanations in Spanish.
- Prefer complete files for new tests and exact anchors for partial
  changes; inline copyable code except for extensive artifacts.
- Windows / VSCode / CMD: `C:\Users\anacp\Documents\Angular\Osumi\framework`,
  PHP 8.6.0 and PHPUnit 13.5.5. Use `^` for CMD continuation.
- Debian / SSH / SFTP: `/home/dunedain/composer/framework` as dunedain;
  PHP 8.6.1 and MariaDB 12.3.3. dunedain is not in sudoers. Format only affected PHP files with the
  configured `prettier-php --write` alias, never all templates.
- Chain checks, tests, git diff --check, git add, cached diff --check,
  commit and push using && so a failure stops subsequent commands.
- No new dependencies without agreement. No version changes or publication
  until explicit release preparation.

## Reference documents

- [Roadmap](../../ROADMAP.md)
- [Original Void suggestions (S01–S18)](https://github.com/igorosabel/Void/blob/main/docs/technical/ofw-suggestions.md)
- [S04 acceptance](ofw10-s04-orm-transactions-and-locking.md)
- [Historical checkpoint C1.6g](ofw10-development-checkpoint-c16g.md)
- [Historical checkpoint C1.5h](ofw10-development-checkpoint-c15h.md)
- [S03 acceptance](ofw10-s03-orm-database-managed-fields.md)
- [C1.4e JSON](ofw10-c14e-orm-json-type.md)
- [C1.4d text](ofw10-c14d-orm-textual-types.md)
- [S05 ORM mapping](ofw10-s05-orm-contract.md)
- [S01 timestamps](ofw10-s01-orm-timestamp-precision.md)
- [S15 result cache](ofw10-s15-orm-results-cache.md)
- [Historical checkpoint C1.4d.1](ofw10-development-checkpoint-c14d1.md)

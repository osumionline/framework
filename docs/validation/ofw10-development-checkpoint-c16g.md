# OFW 10 - Development checkpoint C1.6g

## Status (2026-12-30)

- Repository: `osumionline/framework`; branch: `10.x-dev`.
- Last functional/validation commit: [d584ea1c15f409c9350b23f832febf322803a36c](https://github.com/osumionline/framework/commit/d584ea1c15f409c9350b23f832febf322803a36c).
- Reviewed pre-documentation HEAD: [cf68d8f9df7ad325bcee2c9e72801288cbd11b17](https://github.com/osumionline/framework/commit/cf68d8f9df7ad325bcee2c9e72801288cbd11b17).
- Maintainer confirmed tests passed and the changes were pushed. S04 has
  native MariaDB validation with independent authorized sessions.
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

## Next development task

**OFW-S06 — Schema metadata, comments and constraints (review).**
Begin with the original Void suggestions and audit existing OField, OModel,
JSON/model generation, OBuild, GenerateModelFromDBTask, toSQL() and the
native information_schema tests. Determine which existing metadata are
already preserved, which are missing, and which constraints, indexes,
comments or collations are feasible to support without generating
incomplete or unsafe DDL. Keep S03's external-DDL boundary for managed
fields unless explicitly agreed otherwise. Do not assume complete
schema reconstruction or all original suggestions are required for 10.0.
Keep S07 connection/worker lifecycle separate.

## Remaining development backlog (review, not automatic inclusion)

1. S06 schema metadata, comments and constraints.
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
- Exact eight InnoDB tables: `orm_contract_generated_records`,
  `orm_contract_json_records`, `orm_contract_memberships`,
  `orm_contract_numeric_records`, `orm_contract_records`,
  `orm_contract_text_records`, `orm_contract_timestamps`,
  `orm_contract_unsigned_records`.
- Fixtures: `tests/Fixtures/ORM/sql/`. Native suite:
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
  PHP 8.6.1 and MariaDB 12.3.3. Format only affected PHP files with the
  configured `prettier-php --write` alias, never all templates.
- Chain checks, tests, git diff --check, git add, cached diff --check,
  commit and push using && so a failure stops subsequent commands.
- No new dependencies without agreement. No version changes or publication
  until explicit release preparation.

## Reference documents

- [Roadmap](../../ROADMAP.md)
- [S04 acceptance](ofw10-s04-orm-transactions-and-locking.md)
- [Historical checkpoint C1.5h](ofw10-development-checkpoint-c15h.md)
- [S03 acceptance](ofw10-s03-orm-database-managed-fields.md)
- [C1.4e JSON](ofw10-c14e-orm-json-type.md)
- [C1.4d text](ofw10-c14d-orm-textual-types.md)
- [S05 ORM mapping](ofw10-s05-orm-contract.md)
- [S01 timestamps](ofw10-s01-orm-timestamp-precision.md)
- [S15 result cache](ofw10-s15-orm-results-cache.md)
- [Historical checkpoint C1.4d.1](ofw10-development-checkpoint-c14d1.md)

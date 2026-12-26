# OFW 10 — Development checkpoint C1.4d.1

## Status (2026-12-26)

- Repository: `osumionline/framework`.
- Branch: `10.x-dev`.
- Last functional commit before this documentation checkpoint:
  [`fc550c97674bc344015988c5d47a1963e579b81d`](https://github.com/osumionline/framework/commit/fc550c97674bc344015988c5d47a1963e579b81d)
  (`feat(orm): support char and Unicode-aware varchar fields`).
- Maintainer confirmed the full test suite passed and pushed the changes.
  The previous numeric block was also tested against native MariaDB on Debian.
  This checkpoint does not claim a fresh native CHAR test or an exact test count.
- Stable release: pending. The published baseline is 9.12.2.
  Do not change the Composer version, migration manifest or Packagist release as
  part of this checkpoint. The declared PHP minimum is 8.5.

## Completed work and acceptance boundaries

| Area | State | Evidence |
| --- | --- | --- |
| Routing, profiler, model and DTO metadata caches | Implemented development work; final release regression/performance review pending | `benchmarks/`, `benchmarks/results/`, existing tests |
| C1.1 — OFW-S05, physical table identity, recursive model discovery and composite keys | Accepted within scope | [S05 acceptance](ofw10-s05-orm-contract.md) |
| C1.2 — OFW-S01, timestamp precision | Accepted within scope | [S01 acceptance](ofw10-s01-orm-timestamp-precision.md) |
| C1.3 — OFW-S15, bounded result cache and consistency | Functional/native/initial benchmark acceptance; extended comparison deferred | [S15 acceptance](ofw10-s15-orm-results-cache.md) |
| C1.4 — Numeric contract, canonical integer types and generated identity | Implemented and tested | `OIntegerType`, `OModel`, `OModelNarrowIntegerTest`, `OModelInsertIdentityContractTest`, `OModelCanonicalTypeTest` |
| C1.4b — UNSIGNED integers | Native acceptance completed | `a965f48897cbcdc17f30857e17354a81830182c7` |
| C1.4c — FLOAT, DOUBLE and exact DECIMAL, including UNSIGNED | Native acceptance completed | `df7ae0c50f7163eb560febe634b4870ce957f20d` |
| C1.4d.1 — CHAR and Unicode VARCHAR | ORM implementation and regression tests completed; native character-type acceptance pending | `fc550c97674bc344015988c5d47a1963e579b81d` |

OLog concurrency fixes were released separately as 9.12.2 and merged into
10.x-dev. See [OLog validation](olog-9.12.2-benchmark.md).
This document adds development evidence; the older acceptance reports remain
historical and unchanged.

## Current field contract

| Canonical type | PHP property | Notes |
| --- | --- | --- |
| TINYINT, SMALLINT, MEDIUMINT, INT | `?int` | Signed and unsigned SQL ranges; INT UNSIGNED requires 64-bit PHP |
| BIGINT | `?int` | Signed form requires 64-bit PHP |
| BIGINT UNSIGNED | `?string` | Canonical exact decimal string; max 18446744073709551615 |
| FLOAT, DOUBLE | `?float` | Finite approximate numbers; unsigned supported; FLOAT storage may round |
| DECIMAL | `?string` | Default (10,2); precision 1–65, scale 0–30 and <= precision; unsigned supported; no rounding |
| CHAR | `?string` | UTF-8 code points, 1–255 max; no PHP padding or trimming |
| VARCHAR | `?string` | UTF-8 code points, positive max; server/row limits still apply |
| LONGTEXT | `?string` | Existing support; byte limit and encoding contract pending |
| DATE, DATETIME | `?string` | Canonical calendar/temporal values; DATETIME precision 0–6 |
| BOOL | `?bool` | SQL TINYINT(1) |

Legacy `OField::NUMBER` still maps to `INT(11)` and
`OField::TEXT` still maps to `VARCHAR(max)`. Both remain deprecated;
legacy TEXT retains the previous byte-based save validation.
`#[OPK]` defaults to INT, and inferred string fields use VARCHAR.
CHAR and VARCHAR can be non-incremental primary keys; DECIMAL cannot.
Auto-increment requires an integer type and no default.

Canonical integer, unsigned and approximate numeric validation already covers
normalization, persistence, query parameters, defaults and identity handling.
Exact DECIMAL / BIGINT UNSIGNED SQL casts protect query parameter precision.
CHAR and VARCHAR normalize through `OTextType` on construction, hydration,
query conditions and defaults, and validate direct property assignments before
writes. Invalid UTF-8 or excessive length is rejected. MariaDB may strip
trailing spaces on retrieving CHAR; PHP preserves the provided strings.
No new extension dependency (such as mbstring) was introduced.

## Next development task

**C1.4d.2 — TINYTEXT, MEDIUMTEXT and LONGTEXT in the ORM.**

1. Extend `src/ORM/OField.php`, `src/ORM/OTextType.php` and
   `src/ORM/OModel.php` with the native byte-limited text contracts.
2. Use byte lengths (255, 16777215, 4294967295 respectively), not the
   code-point limits used by CHAR/VARCHAR. Account for valid UTF-8, strict
   normalization, defaults, persistence, query handling and metadata, and the
   PHP/platform limits for LONGTEXT. Avoid huge memory allocations in tests.
3. Preserve existing legacy TEXT -> VARCHAR behavior for now. Do not assign
   a different meaning to `OField::TEXT` before the final migration.
4. Add targeted unit tests and run the complete suite.

Subsequent planned steps (do not mark as complete):

- C1.4d.3a: JSON-to-model generation and OBuild integration for text types
  (the JSON **model definition format**, not yet the SQL JSON column type).
- C1.4d.3b: database introspection for character/text types.
- C1.4d.4: native MariaDB character/text acceptance (including appropriate
  CHAR behavior, Unicode, length boundaries and model regeneration).
- C1.4e: native SQL JSON field contract and its model generation/introspection
  and persistence tests.
- Remaining ORM concerns (including generated/read-only columns and shared
  transaction coordination) must be reviewed against the agreed backlog;
  do not infer acceptance simply from the current test suite.
- Finish remaining performance comparisons and release regression/compatibility
  checks. S15 extended comparison is explicitly deferred to release validation.
- **Only at the end**, implement and test the versioned migration, converting
  old `OField::TEXT` short strings to `OField::VARCHAR` and old
  `OField::NUMBER` to the canonical integer name as appropriate, considering
  applications, JSON model definitions, generated models and idempotence.
  Native SQL TEXT will become `OField::TEXT` only once legacy usages are safely
  migrated. Reassess the compatibility implications, including historic byte
  length behavior and integer ranges. Do not perform blind string replacement.
- Prepare 10.0 release and verify Packagist/smoke tests before resuming the
  paused Void Universe A1.2 ORM work. Do not patch ApiVoid's vendor files.

## Local validation

Windows: PowerShell from the framework repository:

```powershell
php vendor/bin/phpunit tests/ORM/OModelCharacterTypeTest.php
php vendor/bin/phpunit tests/ORM
php vendor/bin/phpunit
```

Debian: use the guarded dedicated native integration configuration:

```bash
cd /home/dunedain/composer/framework
git pull --ff-only
OFW_ORM_S05_ENABLE=I_ALLOW_TEST_WRITES \
OFW_ORM_S05_CONFIG="$HOME/.config/osumi-framework/orm-s05-mariadb.json" \
OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS \
php vendor/bin/phpunit
```

The flags authorize the dedicated integration tests, including their committed
S15 fixtures. The existing private JSON file contains host/database/user/password;
do not commit it or disclose its password. Use only the dedicated synthetic
database (`ofw10_orm_contract_test`) and restricted account
(`ofw10_orm_test`), never an application database. Keep the existing identity,
schema, lock, empty-table, rollback and cleanup checks. Do not automatically
create/drop schemas or relax isolation. Unauthorized native tests skip by design.

Existing native acceptance fixtures:
- `tests/Fixtures/ORM/sql/s05_mariadb_contract_tables.sql`
- `tests/Fixtures/ORM/sql/s01_mariadb_contract_timestamps.sql`
- `tests/Fixtures/ORM/sql/c14b_mariadb_contract_unsigned.sql`
- `tests/Fixtures/ORM/sql/c14c_mariadb_contract_numeric.sql`
- `tests/Integration/ORM/OModelMariaDbContractTest.php`

## Working conventions

- PHP strict types and explicit typing; code, comments and commit messages in English.
- Explain development steps in Spanish. Prefer copyable code and exact insertion
  anchors; complete new test files and exact test/commit commands.
- Windows/VS Code: `C:\Users\anacp\Documents\Angular\Osumi\framework`.
  Debian/SSH/SFTP: `/home/dunedain/composer/framework`.
- Maintainer runs tests, commits and pushes. Inspect the current branch before
  proposing edits and do not assume future commits or tests have occurred.
- OFW 10.1 (MCP), 10.2 (OMetadata/OpenAPI/sitemap/robots), and 10.3
  (WebSockets) remain separate planned releases.

# OFW 10 — Development checkpoint C1.7c.6c

## Status (2027-01-01)

- Repository: `osumionline/framework`; branch: `10.x-dev`.
- Reviewed pre-documentation HEAD and last functional/validation commit:
  [4fdef770708a3ef351550ef8605851163efcda42](https://github.com/osumionline/framework/commit/4fdef770708a3ef351550ef8605851163efcda42).
- Maintainer confirmed the tests passed and the changes were pushed
  through C1.7c.6c. S06 is accepted within its scope; see
  [S06 acceptance](ofw10-s06-orm-schema-metadata.md).
  The reports describe maintainer validation, not a new execution
  performed while preparing this checkpoint.
- Composer still declares 9.12.2; declared PHP minimum is 8.5.
  No 10.0 version update or release has taken place.
- Historical checkpoints remain evidence of their own stages. This
  checkpoint supersedes their older pending-status statements.

## Completed work and acceptance boundaries

| Area | State | Evidence |
| --- | --- | --- |
| Routing, model/DTO metadata caches, profiler, benchmarks | Implemented; final comparison and regression pending | benchmarks and regression tests |
| OLog concurrency | Published separately in 9.12.2, merged into 10.x-dev | [OLog benchmark](olog-9.12.2-benchmark.md) |
| C1.1 — S05 table identity, recursive discovery, composite keys | Accepted within scope | [S05](ofw10-s05-orm-contract.md) |
| C1.2 — S01 timestamp precision | Accepted within scope | [S01](ofw10-s01-orm-timestamp-precision.md) |
| C1.3 — S15 bounded ORM result cache | Functional/native/initial benchmark acceptance; extended comparison deferred | [S15](ofw10-s15-orm-results-cache.md) |
| C1.4 — S02 canonical SQL types | Numeric, textual and JSON contracts accepted; final naming migration and native SQL TEXT pending | [C1.4d](ofw10-c14d-orm-textual-types.md), [C1.4e](ofw10-c14e-orm-json-type.md) |
| C1.5 — S03 generated and DB-managed fields | Accepted including native persistence, refresh and S15 behavior | [S03](ofw10-s03-orm-database-managed-fields.md) |
| C1.6 — S04 shared transactions and explicit locking | Accepted within scope | [S04](ofw10-s04-orm-transactions-and-locking.md) |
| C1.7 — S06 schema metadata | Accepted within scope; timestamp nullability follow-up before release | [S06](ofw10-s06-orm-schema-metadata.md) |

## Current ORM contract

Canonical signed/unsigned TINYINT, SMALLINT, MEDIUMINT, INT and BIGINT,
FLOAT, DOUBLE, exact DECIMAL, CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT,
LONGTEXT and JSON are supported within their documented boundaries.
BIGINT UNSIGNED and DECIMAL use exact strings. CHAR/VARCHAR count
Unicode code points; intrinsically byte-limited text types and JSON
use their byte limits. JSON is a validated encoded document, not an
implicitly decoded PHP value; document equality is binary.
Legacy NUMBER and TEXT remain compatibility types.

S03 explicit SELECT projections allow models to omit physical columns.
`OField(database_managed: true)` excludes fields from ORM writes;
`generated: OField::VIRTUAL`/ `OField::STORED` implies management.
The same-connection refresh follows INSERT, effective UPDATE and soft
delete, and explicitly via `refreshDatabaseManagedFields()`.
It does not reload ordinary fields or independently finalize transactions.
Managed models still require external physical DDL.

S04 default PDO identity is shared in a registered connection context.
`ODB::transaction(callable): mixed` coordinates owner begin/commit/
rollback, providing the actual PDO to the callback. Nested callbacks
participate with rollback-only on escaped nested failures, without
savepoints. Context guards reject detected connection-context changes.
Raw PDO transactions remain application-owned.
`findOneForUpdate()` and `where()`/`all()` with `for_update: true`
require an active transaction and bypass/invalidate S15. Managed scopes
invalidate S15 at entry/exit, including SQL-only callbacks. Raw PDO
transactions invisible to the ORM need explicit cache handling.
Rollback does not restore PHP objects. Exceptions live in src/Exceptions.

### S06 completion

OTable is optional, class-local, with name, comment, collation, indexes
and foreign_keys. It preserves supported physical names and comments;
the legacy explicit table-name override remains compatible when names
agree. Safe DDL comments have a narrower contract than model metadata.

Supported utf8mb4 table/column collations are generated and recovered
from physical MariaDB metadata. Effective text collation is column,
table, then utf8mb4_unicode_ci; JSON equality remains binary. The
original declared/inherited distinction is not recoverable.

Explicit named ordinary/unique ascending full-column BTREE indexes and
named simple/composite same-schema FKs preserve ordered column lists.
FK actions: NO ACTION, RESTRICT, CASCADE, SET NULL. A local supporting
leftmost PK/index is required; generated local columns and overlapping
legacy refs are rejected. JSON model generation and reverse generation
share the supported definitions; unsupported metadata fails explicitly.
Only unambiguous single-column inverse relationships yield automatic
helpers. Legacy compatible refs remain supported.

Native tests generate twelve models from the actual dedicated database,
load the three constraint models and check round trips, relationships and
persistence. Constraint DDL is tied to the exact administrative replay SQL
by a PHPUnit assertion. The separate replay validates both SQL modes and
the supported metadata without modifying the original fixtures.

**Pre-release review:** six source NOT NULL automatic timestamp columns
(created_at/updated_at) replay as nullable. Do not equate this accepted
exception with complete schema reconstruction. Review representation,
assignment/validation order and native/regression coverage before 10.0;
preserve nullable deleted_at. Arbitrary CHECK and complete schema
comparison/migration are not included in S06. See the
[S06 acceptance](ofw10-s06-orm-schema-metadata.md) for all limitations,
test references and commits.

## Next development task — S07

Start with an audit of current code and tests, not speculative
implementation. S07 originates in the Void requirement for independent
long-running CLI processes outside the normal `OCore::run()` HTTP cycle.
Review the original [Void suggestions](https://github.com/igorosabel/Void/blob/main/docs/technical/ofw-suggestions.md)
before deciding the API or dividing implementation into small blocks.

Audit ODB, ODBContainer, OCore, OModel (transaction context, clock and S15
cache), OConfig, OTask and OLog. Identify existing connection ownership,
release/reuse, reconnection, graceful cleanup, request context reset,
cache/memory limits and connection health mechanisms. Decide which
generic connection lifecycle utilities are missing, distinguishing
connection loss outside a transaction from the uncertain outcome of
a failed transaction. Never silently reconnect as if the original
transaction could continue. Preserve S04 identity, rollback-only,
context guarding and S15 invalidation guarantees.

Separate UTC wall-clock time for persisted timestamps from monotonic
time used for elapsed durations/deadlines; do not persist a monotonic
reading as UTC. Review existing timestamp contracts before proposing a
clock abstraction. Discuss API and scope with the maintainer before
implementing. Plan unit tests and protected native failure/recovery,
rollback, CLI reuse and bounded memory/cache validation as appropriate.
Coordinate with plugin WebSocket 2.x and later native WebSockets.
Void worker orchestration, leases, concurrency rules and Outbox are
application-domain concerns, not part of the framework core.
No S07 implementation is included in this checkpoint.

## Remaining development backlog (review, not automatic inclusion)

1. S07 clock, workers and connection lifecycle (next audit).
2. S08 recursive routing discovery; S09 injected service identity.
3. S10–S14 HTTP/JSON responses and errors, CORS, JSON request validation,
   explicit DTO sources and structured validation errors.
4. S16–S18 database instrumentation, OCache robustness and strict
   environment configuration.
5. Pre-release timestamp nullability review described in S06; deferred
   benchmarks including extended S15 comparison, global performance,
   regression and compatibility including PHP 8.5 and 8.6.
6. Final idempotent naming migration (legacy TEXT to VARCHAR, NUMBER to
   the appropriate canonical integer type) for PHP source, JSON model
   definitions and generated models. Only after safe migration may
   OField::TEXT mean actual SQL TEXT. Review byte/code-point and integer
   compatibility implications; no blind replacements.
7. Explicit release preparation, version update, publication on GitHub
   and Packagist, verification and smoke tests.
8. Resume Void Universe A1.2 ORM persistence and migrations using stable
   OFW 10.0, without vendor edits or forks.

OFW 10.1 remains reserved for MCP, 10.2 for OMetadata/OpenAPI/sitemap/robots,
10.3 for WebSockets. Do not bring these features forward.

## Native integration environment

- MariaDB 12.3.3, dedicated database `ofw10_orm_contract_test`.
- Effective test account `ofw10_orm_test@localhost`.
- Private config `/home/dunedain/.config/osumi-framework/orm-s05-mariadb.json`.
- Advisory lock `ofw10_orm_s05_contract`.
- Exact twelve InnoDB tables:
  - `orm_contract_constraint_customers`
  - `orm_contract_constraint_orders`
  - `orm_contract_constraint_regions`
  - `orm_contract_generated_records`
  - `orm_contract_json_records`
  - `orm_contract_memberships`
  - `orm_contract_numeric_records`
  - `orm_contract_records`
  - `orm_contract_schema__Records`
  - `orm_contract_text_records`
  - `orm_contract_timestamps`
  - `orm_contract_unsigned_records`
- Fixtures: `tests/Fixtures/ORM/sql/`. Administrative scripts expect
  the exact inventory at their own stage; do not rerun earlier scripts
  against the new inventory. Use root only for separately authorized DDL;
  dunedain is not in sudoers. PHPUnit does not execute DDL.
- Maintain `withAuthorizedDatabase()`, `assertDedicatedSchema()`,
  `withAuthorizedIndependentDatabase()`, effective identity, credentials,
  exact inventory/constraints, advisory locking, bounded session lock
  waits, rollback, authorized committed-fixture cleanup and pre/post
  empty verification. Never run against an application database.
- The constraint replay schema `ofw10_orm_constraint_replay` must not
  exist before authorized replay; it is removed only after successful
  verification. A failure retains it for manual inspection.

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

- Maintainer Iñigo Gorosabel applies, tests, commits and pushes each
  small block. Verify the actual branch before each next block.
- PHP strict types and explicit typing. Code, comments, PHPDoc and
  commit messages in English; conversation and explanations in Spanish.
- For functional code, provide exact paths, anchors, replacement
  snippets and complete small/new files in the message, explaining
  decisions so the maintainer can learn by applying the changes himself.
  Documentation-only checkpoints are the exception: provide a single
  guarded script with a non-writing --check mode, or an applicable patch.
- Windows / VSCode / CMD: `C:\Users\anacp\Documents\Angular\Osumi\framework`,
  PHP 8.6.0 and PHPUnit 13.5.5. Use CMD continuation where appropriate.
- Debian / SSH / SFTP: `/home/dunedain/composer/framework` as dunedain;
  PHP 8.6.1 and MariaDB 12.3.3. Format only affected executable PHP files
  with `prettier-php --write`, not PHP templates.
- Chain checks, tests, diff --check, git add, cached diff --check,
  commit and push using && so a failure stops subsequent commands.
- No new dependencies without agreement; no version change or publication
  until explicit release preparation.

## Reference documents

- [Roadmap](../../ROADMAP.md)
- [Original Void suggestions (S01–S18)](https://github.com/igorosabel/Void/blob/main/docs/technical/ofw-suggestions.md)
- [S06 acceptance](ofw10-s06-orm-schema-metadata.md)
- [Historical checkpoint C1.7b.3a](ofw10-development-checkpoint-c17b3a.md)
- [Historical checkpoint C1.6g](ofw10-development-checkpoint-c16g.md)
- [Historical checkpoint C1.5h](ofw10-development-checkpoint-c15h.md)
- [Historical checkpoint C1.4d.1](ofw10-development-checkpoint-c14d1.md)
- [S04 acceptance](ofw10-s04-orm-transactions-and-locking.md)
- [S03 acceptance](ofw10-s03-orm-database-managed-fields.md)
- [C1.4e JSON](ofw10-c14e-orm-json-type.md)
- [C1.4d text](ofw10-c14d-orm-textual-types.md)
- [S05 ORM mapping](ofw10-s05-orm-contract.md)
- [S01 timestamps](ofw10-s01-orm-timestamp-precision.md)
- [S15 result cache](ofw10-s15-orm-results-cache.md)

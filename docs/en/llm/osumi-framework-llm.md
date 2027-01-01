# Osumi Framework – LLM Context (All-in-One)

**Purpose**

This document provides compact but authoritative context for AI systems that explain or generate code for **Osumi Framework 10.0 development (`10.x-dev`; not released)**.

When framework behavior is not documented here, do not invent it.

## 0. Framework Identity

- **Name:** Osumi Framework
- **Version:** 10.0 development (`10.x-dev`; not released)
- **Language:** PHP
- **Minimum PHP:** 8.5+
- **Typing:** use `declare(strict_types=1);`
- **Style:** explicit, predictable and strongly typed wherever practical

## 1. Philosophy

Osumi Framework favors explicit code, predictable lifecycle, clear separation of responsibilities, small components, reusable services, typed DTOs, explicit Middleware phases and minimal hidden behavior.

## 2. Main Request Lifecycle

Traditional response:

```text
Request
↓
Routing
↓
before
↓
Component / ORequest / DTO
↓
Rendering
↓
afterRender
↓
Layout
↓
afterResponse
↓
HTTP response
```

Streamed response:

```text
Request
↓
Routing
↓
before
↓
Component → OStreamResponse
↓
afterRender
↓
afterResponse
↓
Close DB connections
↓
HTTP headers
↓
Chunked stream
```

Streaming skips layout processing and no stream bytes are emitted before post-component Middlewares complete.

404, 405 and OPTIONS handling remain outside the normal matched-route Middleware pipeline.

## 3. Routing (`ORoute`)

Methods: `get()`, `post()`, `put()`, `delete()`, `view()`.

Grouping: `prefix()`, `layout()`, `group()`.

Middleware definitions are grouped by phase. Nested groups accumulate them in global → outer group → inner group → route order.

## 4. Middlewares (`OMiddleware`)

Phases:

```php
OMiddleware::PHASE_BEFORE
OMiddleware::PHASE_AFTER_RENDER
OMiddleware::PHASE_AFTER_RESPONSE
```

Contract:

```php
final class ExampleMiddleware {
	/**
	 * Handle a middleware execution phase.
	 *
	 * @param string $phase Current middleware phase.
	 * @param array<string, mixed> $data Current middleware pipeline data.
	 *
	 * @return array<string, mixed> Middleware result.
	 */
	public static function handle(
		string $phase,
		array $data
	): array {
		return [];
	}
}
```

Result keys: `context`, `body`, `headers`, `status_code`, `stop`, `message`.

`body` can only replace materialized bodies. Returning `body` for a streamed response is invalid.

Relevant phase data:

```php
$data['is_streaming_response']
$data['is_error']
$data['error_phase']
$data['error_status_code']
$data['error_message']
```

During `afterRender` and `afterResponse` for an `OStreamResponse`, `is_streaming_response` is `true`. Middlewares may change context, headers and status or stop the response before emission starts.

## 5. Request (`ORequest`)

Typed access to parameters, headers, files and Middleware context through `getMiddleware()` and `getMiddlewareValue()`.

## 6. DTOs (`ODTO`)

DTOs extend `ODTO` and use `#[ODTOField]`. Values may come from request input, headers or Middleware context. `middleware` and `middlewareProperty` must be declared together and never fall back to client input.

## 7. Components (`OComponent`)

Supported `run()` parameter contracts:

```php
public function run(): void
public function run(ORequest $req): void
public function run(MyDTO $dto): void
```

Streaming variants:

```php
public function run(): OStreamResponse
public function run(ORequest $req): OStreamResponse
public function run(MyDTO $dto): OStreamResponse
```

If a component has no template, `run()` must explicitly declare and return `OStreamResponse`.

An `OStreamResponse` cannot be nested inside a template or converted to a string.

## 8. `OStreamResponse`

`Osumi\OsumiFramework\Web\OStreamResponse` encapsulates:

- a readable stream;
- `array<string, string>` headers;
- HTTP status, default 200;
- chunk size, default 1 MiB;
- framework stream ownership/automatic close, default `true`.

The framework validates the resource, readability, headers, status and chunk size. Framework-owned streams are closed on completion, discard or response destruction.

## 9. Templates and Pipes

Templates: `.php`, `.html`, `.json`, `.xml`.

Pipes: `date`, `number`, `string`, `plain`, `bool`, `scalar`.

## 10. Layouts

Layouts wrap traditional responses after `afterRender`. They are never applied to `OStreamResponse`.

## 11. Services (`OService`)

Use for reusable business/domain logic, multi-step operations and external integrations.

## 12. ORM (`OModel`)

Models use attributes such as `#[OPK]`, `#[OField]`, `#[OCreatedAt]`, `#[OUpdatedAt]` and `#[ODeletedAt]`.

Exact SQL `DECIMAL(p,s)` fields use `OField::DECIMAL` and PHP `?string` properties. They must never be represented as `float`.

Example:

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

`DECIMAL` rules:

- Default precision: `10`.
- Default scale: `2`.
- Maximum precision: `65`.
- Maximum scale: `30`.
- Scale cannot exceed precision.
- Both `.` and `,` are accepted as input decimal separators.
- The internal representation always uses `.` and fixed scale.
- `float`, `int`, scientific notation and thousands separators are not accepted.
- The ORM never performs automatic rounding.
- `DECIMAL` cannot be used in `#[OPK]`.

SQL `DATE` fields use `OField::DATE`, PHP `?string` properties and canonical `Y-m-d` format.

SQL `DATETIME` fields use `OField::DATETIME`, PHP `?string` properties and canonical `Y-m-d H:i:s` format.

`DATE` and `DATETIME` values are strictly validated. Invalid calendar dates and times are rejected.

`#[OCreatedAt]`, `#[OUpdatedAt]` and `#[ODeletedAt]` internally use `DATETIME`.

`OField::DATETIME` fields may use `default: OField::CURRENT_TIMESTAMP`. The ORM dynamically resolves this value to `Y-m-d H:i:s` when defaults are applied, while `toSQL()` emits it as unquoted `DEFAULT CURRENT_TIMESTAMP`. `OField::CURRENT_TIMESTAMP` is not a literal string and can only be used with `DATETIME`. `generateModelFromDB` recognizes `CURRENT_TIMESTAMP` and `CURRENT_TIMESTAMP()` for `DATETIME` columns; other dynamic SQL expressions remain unsupported.

Signed SQL `BIGINT` fields use `OField::BIGINT` and PHP `?int` properties. They require a 64-bit PHP environment and may be used in `#[OPK]`, including auto-increment primary keys.

Development status: 9.12.2 is the last release. Model discovery is recursive and the effective physical table can be specified with `#[OTable(name: 'physical_table')]` or the supported `protected static function getTableName(): string` override. Automatic timestamps inherit `orm.timestamp_precision` (default 0, range 0–6); ordinary DATETIME defaults to seconds unless explicitly overridden. The bounded result cache defaults to 128 entries and 65536 estimated bytes per entry, is bypassed in active transactions, and supports `findOneFresh()`, `where()`/`all()` with `['cache' => false]` and `OModel::invalidateResultsCache()`.

- Canonical integer types enforce their signed/unsigned SQL ranges. `unsigned: true` is supported on canonical integers, `FLOAT`, `DOUBLE` and `DECIMAL`, not on `NUMBER`, `BOOL` or text fields. `INT UNSIGNED` requires 64-bit PHP. `BIGINT UNSIGNED` uses exact decimal strings, including generated identities and query parameters; its range is `0` to `18446744073709551615`. Never convert it to PHP `float` or an out-of-range PHP `int`.
- `FLOAT` and `DOUBLE` are approximate; non-finite values and nonzero inputs that underflow to zero are rejected. MariaDB may round `FLOAT` to binary32 on storage. `DECIMAL` is exact, with no automatic rounding. Unsigned numeric fields reject negative values. `ZEROFILL` is not supported by database introspection.
- `CHAR` and `VARCHAR` use valid UTF-8 strings and count Unicode code points, not bytes or grapheme clusters. `CHAR` accepts `max` from 1 to 255; `VARCHAR` requires a positive `max`, subject to server/row limits. No automatic padding, trimming or Unicode normalization is performed by PHP; MariaDB may strip trailing spaces on `CHAR` retrieval. Length and encoding are checked on normalization (constructor, hydration, conditions, defaults) and before saving direct assignments.
- `TINYTEXT`, `MEDIUMTEXT` and `LONGTEXT` use valid UTF-8 strings with intrinsic byte limits of 255, 16777215 and 4294967295 respectively (subject to PHP/platform and server limits). These limits are independent of `max`. No mbstring dependency is required.
- `OField::JSON` uses `?string` containing an already encoded, valid UTF-8 JSON document (validated with `json_validate()`, depth parameter 512). PHP `null` is SQL NULL; `'null'` is a JSON document. No implicit encoding or decoding occurs. Exact document bytes, whitespace, duplicate keys and numeric representation are preserved. Document equality is binary, and serialization retains JSON documents as strings. The intrinsic LONGTEXT byte limit applies.
- Intrinsically byte-limited text fields and JSON cannot be primary or foreign keys.
- `NUMBER` and `TEXT` are deprecated compatibility types. At this checkpoint `TEXT` still generates `VARCHAR(max)` and retains the old byte-based save validation. Do not treat it as native SQL `TEXT` yet. The migration to canonical names will be implemented at the end of the development cycle.

Auto-increment requires an integer type and no default. `CHAR` and `VARCHAR` can be non-incremental primary keys; `DECIMAL` cannot be a primary key.

`generateModel`, JSON-based `generateModelFrom`, `OBuild` and `generateModelFromDB` support the canonical numeric types, `CHAR`, `VARCHAR`, `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT` and `JSON` within the accepted contracts. Native SQL `TEXT` and the compatibility migration remain pending. Generated and explicitly database-managed fields can be represented in generated PHP models, but SQL schema generation rejects models containing such fields; define their physical DDL separately.

S03: `OField(database_managed: true)` excludes a field from ORM writes; `generated: OField::VIRTUAL` / `OField::STORED` implies management. Use public nullable typed properties, not PHP readonly, and no non-null defaults. Managed fields cannot be primary or automatic timestamp attributes; generated fields cannot be foreign keys. Creation input rejects managed values (even null), while persisted hydration accepts them; save/delete reject tampering. Reads project declared fields only. Effective INSERT/UPDATE/soft delete refresh managed values on the same connection; no-op save does not refresh; hard delete resets them to null. `refreshDatabaseManagedFields()` requires persisted unchanged identity, bypasses/invalidates cached rows and updates only managed values, not pending ordinary edits. `Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException::wasWriteExecuted()` distinguishes a failed explicit refresh from a failure after successful SQL execution (not a commit guarantee). Post-write failure resets managed values to null; explicit failure preserves old values. No implicit transaction. Use `findOneFresh()` for a full reload. JSON model definitions accept `database_managed` (boolean) and `generated` (string `"OField::VIRTUAL"` / `"OField::STORED"` or null). Introspection detects generated modes without retaining expressions or assuming ordinary DB management. `toSQL()`/`generateModel` reject managed models; DDL stays in application SQL. Generated JSON model/list components use the `scalar` pipe for exact typed values. S03 is accepted within scope; immutability and PHP readonly remain distinct concerns, and transactions/locking are covered by S04.

S04 (OFW 10 development): `Osumi\OsumiFramework\ORM\ODB::transaction(callable): mixed` receives the original default PDO in its callback (signature callable(PDO): T), shares it with all ORM models, and returns the callback result after commit. False/null are normal results; throw to signal failure. Only the outermost scope finalizes the transaction; nested escaped failures mark it rollback-only even if caught by the owner; no savepoints. `ODB::inTransaction()` checks the actual default PDO. Do not adopt external active PDO transactions or manually finalize managed ones, change connection context, or use implicit-commit SQL; detected violations prevent commit. `Osumi\OsumiFramework\Exceptions\OTransactionException` retains the available cause via getPrevious() and additional cleanup failure via getRollbackFailure(). Do not infer commit/rollback outcome from an exception. `findOneForUpdate($conditions)`, `where($conditions, ['for_update' => true])` and `all(['for_update' => true])` require an active transaction and invalidate/bypass S15, even with cache true. The outer managed scope invalidates S15 at entry/exit, including SQL-only callbacks. External PDO transactions without ORM participation still require explicit invalidation/fresh reads. S03 refresh failures escaping a managed callback trigger owner cleanup; caught nested failures prevent commit; errors caught entirely within the owner may commit. Rollback does not restore PHP model instances. No multi-PDO atomicity, automatic retries, optimistic locking, savepoints or worker/connection lifecycle guarantees. See docs/validation/ofw10-s04-orm-transactions-and-locking.md.

S06 (accepted within scope, C1.7): optional class attribute `Osumi\OsumiFramework\ORM\OTable(name: null, comment: '', collation: null, indexes: [], foreign_keys: [])` declares physical table metadata. It is not inherited; one declaration per model. The legacy `getTableName()` override may coexist only if names agree. Supported physical identifiers preserve case and underscores. Comments are supported by OTable, OPK, OField and timestamp attributes; model generation preserves metadata independently of DDL. Safe DDL comments require valid UTF-8, maximum 2048 Unicode code points (table) or 1024 (column), no supplementary characters, backslashes or unsupported controls; TAB/LF/CR are allowed, quotes are doubled. Unsupported DDL requires external SQL. OTable, OField and OPK support optional lowercase utf8mb4 collations (syntactic validation, not server availability). Effective textual column collation: column, then table, then utf8mb4_unicode_ci; declared null is retained in model metadata. Supported text types are CHAR/VARCHAR/TINYTEXT/MEDIUMTEXT/LONGTEXT and legacy TEXT, subject to existing key restrictions. JSON remains independent with binary document equality, and non-text/JSON/automatic timestamp types do not accept non-null collations. No PHP collation comparisons or normalization. Indexes are ordered lists of definitions with name, columns (ordered physical names) and unique (boolean); ordinary/unique ascending full-column BTREE only. Foreign keys are ordered lists with name, columns, referenced_table, referenced_columns, optional on_delete/on_update (default NO ACTION); allowed actions NO ACTION, RESTRICT, CASCADE, SET NULL. SET NULL requires nullable non-PK local columns. FKs need a supporting leftmost local PK/index, cannot use generated local columns or overlap legacy field refs. JSON model definitions preserve optional table.name/comment/collation/indexes/foreign_keys and applicable field comments/collations. Database introspection preserves physical table and column collations (not original inheritance), supported indexes and grouped same-schema FKs; unrepresentable metadata fails explicitly. Only unambiguous single-column inverse relationships without name collisions generate helpers; a null parent identity returns an empty result. Legacy compatible refs remain available. Native replay validates the supported metadata, with a known exception: six source NOT NULL created_at/updated_at columns replay as nullable. Review before 10.0 release; no complete schema reconstruction, arbitrary CHECK/SQL expressions or cross-schema FK support is promised. S03 external DDL remains required for managed models. See docs/validation/ofw10-s06-orm-schema-metadata.md.

`where()` and `count()` conditions are also validated and normalized according to the field ORM type.

## 13. CLI and Migrations

Application CLI: `php of <task>`.

Migrator: `php vendor/bin/ofw-migrate --help`.

Options: `--from`, `--to`, `--dry-run`, `--force`, `--verbose`, `--no-interaction`, `--help`.

Authoritative migration state is stored in `.ofw-migrations.json` at the project root and must be versioned together with the application.

For compatibility with projects created before 9.12, when `.ofw-migrations.json` does not exist the runner can read `ofw/tmp/state.json`.

## 14. Legacy Filters

Filters predate 9.9 and are not part of the current runtime API. New code must use Middlewares. The 9.9 migration step can preserve legacy logic through adapters.

## 15. Strict Conventions

Prefer `declare(strict_types=1);`, explicit types, typed properties, complete PHPDoc on methods, `::class`, `OMiddleware::PHASE_*`, explicit null handling and small focused classes.

## 16. Do Not Assume

Do not invent helpers, automatic property injection, automatic relation loading, hidden serializers, legacy Filter APIs or `run()` signatures outside documented contracts.

## 17. Logging (`OLog`)

OLog uses `debug()`, `info()` and `error()` with boolean results. Levels are `ALL`, `DEBUG`, `INFO`, `ERROR`; filtered messages return `false`. Since 9.12.2, the stable `<log-name>.log.lock` sidecar protects existence/size checks, rotation and the complete write. Do not remove or rename it while writers run. A partial write returns `false`; failures are not transactional and successful results are not a durability guarantee. With `log.max_num_files = 1` retention is byte-based in a single active file; larger values specify the count of numbered histories in addition to the active file.

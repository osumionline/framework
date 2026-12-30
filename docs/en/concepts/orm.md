# ORM (Object-Relational Mapping)

> Development documentation for OFW 10.0 (`10.x-dev`), not a released version. The field type migration is pending.

The Osumi Framework includes a lightweight ORM that maps PHP classes to database tables using PHP Attributes. All models must extend the `OModel` class.

---

## Defining a Model

Models are stored in `src/Model/`. The framework automatically infers the table name from the class name using snake_case (e.g., `ProductCategory` class maps to `product_category` table).

Models may be organized recursively in namespaces below `src/Model/`. In OFW 10 development, prefer `#[OTable(name: 'physical_table')]` for an explicit physical name. The existing `protected static function getTableName(): string` override remains supported; if both specify a name, they must agree exactly. ORM reads and writes use this effective name.

### Mandatory Fields

For a model to be valid, it **must** define the following attributes:

- **At least one `#[OPK]`**: Defines the Primary Key (supports composite keys).
- **Exactly one `#[OCreatedAt]`**: Automatically stores the creation timestamp.
- **Exactly one `#[OUpdatedAt]`**: Automatically updates on every modification.

### Example Model

```php
<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Model;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

class User extends OModel {
  #[OPK(comment: 'Unique ID')]
  public ?int $id = null;

  #[OField(max: 100, nullable: false)]
  public ?string $name = null;

  #[OCreatedAt(comment: 'Creation date')]
  public ?string $created_at = null;

  #[OUpdatedAt(comment: 'Last update')]
  public ?string $updated_at = null;
}

```

---

## Core Attributes

| Attribute       | Description                                                                                                                          |
| --------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `#[OPK]`        | Primary Key. Can be used on multiple fields for composite keys. Defaults to auto-incremental, otherwise add `incr` value as `false`. |
| `#[OField]`     | Standard column. Supports `max`, `nullable`, and `ref`.                                                                              |
| `#[OCreatedAt]` | Mandatory field for record creation tracking.                                                                                        |
| `#[OUpdatedAt]` | Mandatory field for record update tracking.                                                                                          |

> **Note on `ref**`: The `ref`parameter (e.g.,`ref: 'user.id'`) is used to define foreign keys in the generated SQL (CREATE TABLE) but does not trigger automatic object loading.

---

## Working with Data

### Finding Records

Retreive data using static methods:

- **`where(array $criteria)`**: Returns an array of objects matching the criteria.
- **`findOne(array $criteria)`**: Returns a single object or `null`.

```php
  $user = User::where(['id' => 1]);
  if (!is_null($user)) {
    echo "User ".$user->name." found";
  }
```

### Result Cache

The ORM can cache query results returned by `findOne()`,
`where()` and `all()`.

Result caching is enabled by default, is local to the
PHP process and has configurable limits.

Results are hydrated into new model instances on each
retrieval.

To execute queries without reading from or populating
the result cache:

```php
$user = User::findOneFresh(['id' => 1]);

$users = User::where(
    ['active' => true],
    ['cache' => false]
);

$users = User::all(['cache' => false]);
```

These queries also invalidate previously cached
result rows.

Explicit invalidation is available:

```php
use Osumi\OsumiFramework\ORM\OModel;

OModel::invalidateResultsCache();
```

The result cache is invalidated when changes to the
connection, framework context or configuration object
are detected.

ORM write operations also invalidate cached results.

When the ORM detects an active transaction, it neither
reads from nor populates the result cache.

Writes performed through direct SQL, other connections
or other processes may require explicit invalidation
or fresh queries.

The cache does not provide cross-process synchronization.
Fresh queries remain subject to the database transaction
isolation level.

Applications requiring globally disabled result caching
can set `orm.results_cache_enabled` to `false`.

Disabling result caching does not disable model
metadata caching.

### Shared Transactions and Locking (S04, OFW 10 development)

`ODB::transaction(callable $callback): mixed` coordinates a transaction
on the registered default PDO. All ORM models using that connection
share the same database transaction. The callback receives the PDO;
its return value (including false or null) is returned after commit.
Throw on failure when a rollback is required.

```php
<?php

declare(strict_types=1);

use Osumi\OsumiFramework\ORM\ODB;

$user = ODB::transaction(static function (\PDO $pdo): User {
    $user = User::findOneForUpdate(['id' => 42]);
    if ($user === null) {
        throw new \RuntimeException('User not found.');
    }

    $user->name = 'Updated name';
    if (!$user->save()) {
        throw new \RuntimeException('User update failed.');
    }

    return $user;
});
```

- Nested calls use the same PDO; only the outer scope finalizes it.
  An escaping nested failure makes the whole scope rollback-only,
  even if caught by the outer callback. No savepoints.
- `ODB::getInstance(): PDO` returns the default PDO;
  `ODB::inTransaction(): bool` checks it. An already active external
  PDO transaction is not adopted by the managed API. The application
  retains ownership and must finalize it itself.
- Do not manually commit/rollback or change the framework connection
  context inside a managed scope. Detected context changes or
  different connections prevent commit. SQL causing implicit commits
  is outside the contract.
- On callback failure, the owner attempts rollback if still active.
  `Osumi\OsumiFramework\Exceptions\OTransactionException` reports
  coordination failures; `getPrevious()` preserves the cause when
  available, and `getRollbackFailure()` the additional cleanup error.
  A failure does not guarantee a particular database outcome.
- Locking reads require an active transaction on the default PDO.
  Use `findOneForUpdate()`, `where($conditions, ['for_update' => true])`
  or `all(['for_update' => true])`. The option is strictly boolean.
  These execute SELECT FOR UPDATE, invalidate cached results and
  never use or populate the cache, even with cache set to true.
  The database determines lock granularity and duration.
- The outer managed scope invalidates S15 at entry and exit, even
  with direct SQL only. Raw PDO transactions started and completed
  without ORM participation remain invisible; explicitly invalidate
  cached results around their boundaries. Fresh reads respect
  transaction isolation.
- S03 refreshes use the same PDO. SQL rollback does not restore PHP
  model instances; discard or reload affected instances. Exceptions
  caught entirely inside the owning callback need not cause rollback.

See the [S04 acceptance](../../validation/ofw10-s04-orm-transactions-and-locking.md)
for ownership, cache behavior, error semantics and limits.

### Saving and Updating

Use `create()` for new records and `from()` for persisted record data with a complete primary key. `save()` inserts new models or updates changed ordinary fields of persisted models; an unchanged save does not execute an UPDATE.

```php
$user = new User();
$user->name = 'New User';
$user->save(); // Performs an INSERT

$user = User::findOne(['id' => 1]);
$user->name = 'New name';
$user->save(); // Performs an UPDATE

```

### Validation

The framework calls `validate()` during the `save()` process. If a value exceeds `max` length or is `null` when not allowed, an **Exception** is thrown.

---

### Exact DECIMAL Fields

For values that must not pass through floating-point representation, such as monetary amounts, percentages or fixed-precision quantities, use `OField::DECIMAL`.

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false,
	comment: 'Amount'
)]
public ?string $amount = null;
```

`DECIMAL` fields are always represented by `?string`, never by `?float`.

The ORM accepts `.` and `,` as decimal separators on input and normalizes the value to `.` with a fixed scale:

```php
$model->amount = '12,5';
$model->save();

// $model->amount === '12.50'
```

No automatic rounding is performed. If a value exceeds the configured precision or scale, the ORM throws an error.

Query conditions follow the same rules:

```php
Payment::where([
	'amount' => '12,5'
]);
```

is internally normalized to `"12.50"`, while:

```php
Payment::where([
	'amount' => 12.5
]);
```

is invalid because a `float` cannot be used for a `DECIMAL` field.

`DECIMAL` fields cannot be used as primary keys.

---

### DATE and DATETIME Fields

Since Osumi Framework 9.12, SQL `DATE` and `DATETIME` types are represented independently.

An SQL `DATE` field uses `OField::DATE` and a PHP `?string` property:

```php
#[OField(
	type: OField::DATE,
	nullable: false
)]
public ?string $event_date = null;
```

Its canonical format is:

```text
Y-m-d
```

for example:

```text
2026-10-14
```

An SQL `DATETIME` field uses `OField::DATETIME`:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false
)]
public ?string $processed_at = null;
```

Its canonical format is:

```text
Y-m-d H:i:s
```

for example:

```text
2026-10-14 15:30:45
```

The ORM validates temporal values strictly. Invalid calendar dates such as `2026-02-30` and invalid times are rejected.

Automatic `#[OCreatedAt]`, `#[OUpdatedAt]` and `#[ODeletedAt]` fields internally use `DATETIME`.

Since Osumi Framework 9.12.1, `DATETIME` fields can use `OField::CURRENT_TIMESTAMP` as a dynamic default value:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	default: OField::CURRENT_TIMESTAMP
)]
public ?string $joined_at = null;
```

When generating the SQL schema, this definition produces:

```sql
`joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
```

For new models, the ORM resolves `OField::CURRENT_TIMESTAMP` to the current timestamp in `Y-m-d H:i:s` format when default values are applied.

`OField::CURRENT_TIMESTAMP` can only be used with `OField::DATETIME` fields. A literal string containing `CURRENT_TIMESTAMP` remains a normal string value and is not interpreted as an SQL expression.

`generateModelFromDB` recognizes both `CURRENT_TIMESTAMP` and `CURRENT_TIMESTAMP()` on `DATETIME` columns and generates `default: OField::CURRENT_TIMESTAMP`. Other dynamic SQL expressions remain unsupported and are explicitly rejected.

The `get()` method can format both temporal types with an explicit mask:

```php
$model->get(
	'event_date',
	'd/m/Y'
);

$model->get(
	'processed_at',
	'd/m/Y H:i'
);
```

The template `date` pipe also supports both formats. Without an explicit mask:

- `DATE` uses `d/m/Y`;
- `DATETIME` uses `d/m/Y H:i:s`.

### DATETIME Field Precision

Since Osumi Framework 10, DATETIME fields support between
0 and 6 fractional-second digits.

The previous examples use the default precision of 0.

An explicit precision can be declared for each field:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	timestamp_precision: 6
)]
public ?string $processed_at = null;
```

Automatic timestamp precision can also be overridden:

```php
#[OCreatedAt(timestamp_precision: 3)]
public ?string $created_at = null;

#[OUpdatedAt(timestamp_precision: 6)]
public ?string $updated_at = null;

#[ODeletedAt]
public ?string $deleted_at = null;
```

In this example, `created_at` uses milliseconds,
`updated_at` uses microseconds, and `deleted_at` inherits
the global ORM configuration.

Canonical value examples:

| Precision | Value                        |
| --------- | ---------------------------- |
| 0         | `2026-10-14 15:30:45`        |
| 3         | `2026-10-14 15:30:45.123`    |
| 6         | `2026-10-14 15:30:45.123456` |

Automatically generated timestamps are truncated to the
corresponding precision rather than rounded.

Application-provided values are normalized whenever they
can be represented without information loss.
Non-representable values are rejected.

`OField::CURRENT_TIMESTAMP` also respects the declared
precision:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	default: OField::CURRENT_TIMESTAMP,
	timestamp_precision: 6
)]
public ?string $processed_at = null;
```

The resulting SQL definition is:

```sql
`processed_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
```

Model generation from JSON and database introspection
preserve timestamp precision.

PHP date format masks can be used to display fractional
seconds through `get()`:

```php
$model->get('processed_at', 'Y-m-d H:i:s.u');
```

Timestamp precision is independent of DECIMAL precision
and scale.

**Important:** enabling higher precision requires compatible
database columns. The ORM does not automatically alter
existing tables.

---

### BIGINT Fields

Signed SQL `BIGINT` columns use `OField::BIGINT` and PHP `?int` properties:

```php
#[OField(
	type: OField::BIGINT
)]
public ?int $external_id = null;
```

They may also be used as primary keys:

```php
#[OPK(
	type: OField::BIGINT
)]
public ?int $id = null;
```

`BIGINT` requires a 64-bit PHP environment.

### Canonical SQL field types (OFW 10 development)

| Field type                                | PHP property                                       | MariaDB type                |
| ----------------------------------------- | -------------------------------------------------- | --------------------------- |
| `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT` | `?int`                                             | Same SQL type               |
| `BIGINT`                                  | `?int` (signed, 64-bit PHP) / `?string` (unsigned) | `BIGINT`                    |
| `FLOAT`, `DOUBLE`                         | `?float`                                           | `FLOAT`, `DOUBLE`           |
| `DECIMAL`                                 | `?string`                                          | `DECIMAL(precision,scale)`  |
| `CHAR`, `VARCHAR`                         | `?string`                                          | `CHAR(max)`, `VARCHAR(max)` |
| `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT`      | `?string`                                          | Same SQL type               |
| `JSON`                                    | `?string`                                          | `JSON`                      |
| `BOOL`                                    | `?bool`                                            | `TINYINT(1)`                |
| `DATE`, `DATETIME`                        | `?string`                                          | `DATE`, `DATETIME`          |
| `NUMBER` (legacy)                         | `?int`                                             | `INT(11)`                   |
| `TEXT` (legacy)                           | `?string`                                          | `VARCHAR(max)`              |

- Canonical integer types enforce their signed/unsigned SQL ranges. `unsigned: true` is supported on canonical integers, `FLOAT`, `DOUBLE` and `DECIMAL`, not on `NUMBER`, `BOOL` or text fields. `INT UNSIGNED` requires 64-bit PHP. `BIGINT UNSIGNED` uses exact decimal strings, including generated identities and query parameters; its range is `0` to `18446744073709551615`. Never convert it to PHP `float` or an out-of-range PHP `int`.
- `FLOAT` and `DOUBLE` are approximate; non-finite values and nonzero inputs that underflow to zero are rejected. MariaDB may round `FLOAT` to binary32 on storage. `DECIMAL` is exact, with no automatic rounding. Unsigned numeric fields reject negative values. `ZEROFILL` is not supported by database introspection.
- `CHAR` and `VARCHAR` use valid UTF-8 strings and count Unicode code points, not bytes or grapheme clusters. `CHAR` accepts `max` from 1 to 255; `VARCHAR` requires a positive `max`, subject to server/row limits. No automatic padding, trimming or Unicode normalization is performed by PHP; MariaDB may strip trailing spaces on `CHAR` retrieval. Length and encoding are checked on normalization (constructor, hydration, conditions, defaults) and before saving direct assignments.
- `TINYTEXT`, `MEDIUMTEXT` and `LONGTEXT` use valid UTF-8 strings with intrinsic byte limits of 255, 16777215 and 4294967295 respectively (subject to PHP/platform and server limits). These limits are independent of `max`. No mbstring dependency is required.
- `OField::JSON` uses `?string` containing an already encoded, valid UTF-8 JSON document (validated with `json_validate()`, depth parameter 512). PHP `null` is SQL NULL; `'null'` is a JSON document. No implicit encoding or decoding occurs. Exact document bytes, whitespace, duplicate keys and numeric representation are preserved. Document equality is binary, and serialization retains JSON documents as strings. The intrinsic LONGTEXT byte limit applies.
- Intrinsically byte-limited text fields and JSON cannot be primary or foreign keys.
- `NUMBER` and `TEXT` are deprecated compatibility types. At this checkpoint `TEXT` still generates `VARCHAR(max)` and retains the old byte-based save validation. Do not treat it as native SQL `TEXT` yet. The migration to canonical names will be implemented at the end of the development cycle.

Auto-increment requires an integer type and no default. `CHAR` and `VARCHAR` can be non-incremental primary keys; `DECIMAL` cannot be a primary key.

`generateModel`, JSON-based `generateModelFrom`, `OBuild` and `generateModelFromDB` support the canonical numeric types, `CHAR`, `VARCHAR`, `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT` and `JSON` within the accepted contracts. Native SQL `TEXT` and the compatibility migration remain pending. Generated and explicitly database-managed fields can be represented in generated PHP models, but SQL schema generation rejects models containing such fields; define their physical DDL separately.

### Generated and database-managed fields (S03)

Use `#[OField(database_managed: true)]` to map a column whose value the database supplies or controls. Use `generated: OField::VIRTUAL` or `generated: OField::STORED` for computed columns; either mode implies `database_managed: true`. MariaDB PERSISTENT is represented as STORED. Keep the physical expressions and DDL in application SQL.

```php
#[OField(type: OField::DECIMAL, precision: 22, scale: 4, generated: OField::STORED)]
public ?string $stored_amount = null;

#[OField(type: OField::DATETIME, nullable: false, timestamp_precision: 6, database_managed: true)]
public ?string $managed_at = null;
```

- Managed properties use the nullable PHP scalar type of their ORM field, even when the SQL column is NOT NULL. They cannot use PHP readonly, non-null PHP or ORM defaults, primary-key attributes or automatic timestamp attributes. Generated fields cannot define foreign-key references; ordinary managed fields retain supported reference rules.
- Creation input cannot supply managed values, even null. Existing rows can be hydrated with managed values; direct changes to those values are rejected on save/delete. They remain readable and queryable using the normal type rules.
- After a successful INSERT, effective UPDATE or soft delete, the ORM reads the managed fields using the same PDO connection. A no-op save neither writes nor implicitly refreshes; a hard delete resets managed values to null.
- `refreshDatabaseManagedFields(): void` requires an existing model with an unchanged, complete primary key (models without managed fields need no refresh). It bypasses and invalidates the result cache, reads only managed fields, and updates their snapshot. Ordinary fields and pending edits are untouched. Use `findOneFresh()` to reload the entire record.
- Catch `Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException` if a refresh fails. `wasWriteExecuted()` is true when the preceding write succeeded, false for a failed explicit refresh. It does not imply a commit or rollback. Failed post-write refresh leaves managed values unavailable (null) and synchronizes the persisted write state; failed explicit refresh preserves the prior values. Do not retry a successful write blindly. The ORM does not create an implicit transaction for refresh.
- Reads project only declared model fields, not SELECT \*. Physical columns can be omitted from a model if the application does not need them; ordinary SQL constraints still apply to writes. Unknown condition or input fields are rejected.
- JSON model definitions use boolean `database_managed` and `generated` values `"OField::VIRTUAL"`, `"OField::STORED"` or null. MariaDB introspection identifies generated column modes, not arbitrary business-managed defaults, triggers or expressions. Expressions are not reconstructed. `toSQL()`/`generateModel` reject models with managed fields.
- Generated model/list JSON components use the `scalar` pipe for managed fields, preserving null, booleans, numbers and exact strings without formatting or reinterpreting template markers. Normal components retain their existing formatting rules.

See the [S03 acceptance](../../validation/ofw10-s03-orm-database-managed-fields.md) for the full scope and limitations.

---

### Table metadata, comments and collations (S06, OFW 10 development)

`Osumi\OsumiFramework\ORM\OTable` is an optional class attribute. It is not inherited by subclasses and may be declared only once per model. The attributes `name`, `comment` and `collation` are optional; omitting them retains inferred naming, an empty table comment and the historic DDL default respectively. For example, on a model:

```php
#[OTable(name: 'catalog_items', comment: 'Catalog items', collation: 'utf8mb4_bin')]
```

- Explicit physical names preserve case and underscores; the supported identifier syntax is ASCII letters/underscore followed by ASCII letters, digits or underscores. Existing `getTableName()` overrides remain valid; conflicting names fail. Introspection preserves the original physical name even when PHP class naming differs, and rejects class-name collisions.
- `comment` is supported on `OTable`, `OPK`, `OField` and the automatic timestamp attributes. ORM metadata and PHP model generation preserve comments separately from DDL serialization. `toSQL()` only serializes the safe MariaDB subset: valid UTF-8, at most 2048 Unicode code points for table comments and 1024 for column comments; no supplementary Unicode, backslashes or unsupported control characters (TAB, LF and CR are allowed). Single quotes are doubled. Unsupported DDL comments fail explicitly rather than being truncated or changed; use external DDL where necessary.
- Table and column collations are nullable declarations. For supported text types, DDL uses the explicit column collation, then the table collation, then `utf8mb4_unicode_ci`. Table DDL uses `utf8mb4`. Names must match the supported lowercase `utf8mb4_...` identifier syntax; this does not verify availability on a specific MariaDB server.
- `OField` and `OPK` support an explicit collation for canonical CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT and LONGTEXT and legacy TEXT (VARCHAR), subject to existing primary/foreign-key type restrictions. Non-text fields, automatic timestamp attributes and JSON do not support a non-null column collation. JSON retains its independent binary document comparison contract. No PHP normalization or comparison implementation is added; ordinary SQL comparisons follow the database.
- JSON model definitions accept optional `table: { "name": "...", "comment": "...", "collation": "utf8mb4_bin" }` and field-level `comment`/`collation` metadata for the corresponding attributes. The generators preserve these declarations. `generateModelFromDB` now recovers physical table names, table/column comments and supported physical **column** collations; it rejects unsupported or missing character-set/collation metadata for textual columns. Physical column collations are declared explicitly in generated models, even when equal to the table default, because original inheritance cannot be recovered. The table collation is **not yet introspected** at this checkpoint.
- This is not a general schema reconstruction contract. S03 still forbids DDL generation for managed fields. Explicit named/composite foreign keys, index metadata, arbitrary CHECK constraints and other schema features are not covered by this checkpoint.

See the [C1.7b.3a development checkpoint](../../validation/ofw10-development-checkpoint-c17b3a.md) for evidence, remaining work and limitations.

---

## CLI Integration

- **`generateModel`**: Generates the SQL structure from model definitions, including `DECIMAL(precision,scale)`, `DATE`, `DATETIME` and `BIGINT`.
- **`generateModelFrom`**: Generates models from a JSON definition and supports `OField::DECIMAL`, `OField::DATE`, `OField::DATETIME` and `OField::BIGINT`.
- **`generateModelFromDB`**: Interprets SQL `DECIMAL(p,s)`, `DATE`, `DATETIME` and `BIGINT` columns, preserving the types and metadata supported by the ORM.

---

## Best Practices

- **Typed Properties**: Use public nullable typed properties (e.g., `public ?string $name = null`) for clean initialization.
- **Default Values**: Always initialize properties to `null` to avoid "uninitialized property" errors.

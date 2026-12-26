# ORM Attributes Reference

> Development documentation for OFW 10.0 (`10.x-dev`), not a released version. The field type migration is pending.

In Osumi Framework, database mappings are defined using PHP Attributes on model class properties. This document details all available attributes, their parameters, and expected behaviors.

---

## `#[OPK]`

Defines a Primary Key field. Every model must have at least one.

| Parameter  | Type     | Default          | Description                                      |
| :--------- | :------- | :--------------- | :----------------------------------------------- |
| `type`     | `string` | `OField::INT` | Data type (see Types below).                     |
| `incr`     | `bool`   | `true`           | Whether the field is auto-incremental.           |
| `comment`  | `string` | `''`             | Comment for the database column.                 |
| `ref`      | `string` | `''`             | Foreign key reference (format: `'table.field'`). |
| `nullable` | `bool`   | `false`           | Whether the field can store `null` values.       |
| `default`  | `mixed`  | `null`           | Default value for the column.                    |
| `max` | `int` | `50` | Maximum length for textual primary keys. |
| `unsigned` | `bool` | `false` | Whether the supported numeric field is unsigned. |

---

## `#[OField]`

Defines a standard database column.

| Parameter   | Type     | Default | Description                                                                                                     |
| :---------- | :------- | :------ | :-------------------------------------------------------------------------------------------------------------- |
| `type`      | `?string` | `null`  | Data type; inferred from the PHP property when `null`. |
| `nullable`  | `bool`   | `true`  | Whether the field can store `null` values.                                                                      |
| `default`   | `mixed`  | `null`  | Default value for the column.                                                                                   |
| `max`       | `int`    | `50`    | Maximum characters for `CHAR`/`VARCHAR`; legacy `TEXT` uses bytes. |
| `comment`   | `string` | `''`    | Comment for the database column.                                                                                |
| `visible`   | `bool`   | `true`  | Whether the field is included when serializing the model.                                                       |
| `ref`       | `string` | `''`    | Foreign key reference (format: `'table.field'`).                                                                |
| `precision` | `?int`   | `null`  | Total precision of a `DECIMAL` field. Only valid with `OField::DECIMAL`; when omitted, `10` is used.            |
| `scale`     | `?int`   | `null`  | Number of fractional digits of a `DECIMAL` field. Only valid with `OField::DECIMAL`; when omitted, `2` is used. |
| `timestamp_precision` | `?int` | `null` | DATETIME fractional-second precision (0–6); `null` uses 0. |
| `unsigned` | `bool` | `false` | Whether the supported numeric field is unsigned. |

---

## Temporal Attributes

These attributes handle automatic timestamping. Each model **must** have exactly one `#[OCreatedAt]` and one `#[OUpdatedAt]`.

### `#[OCreatedAt]`

Automatically set when a record is first created (INSERT).

- **Parameter**: `comment` (string) - Column comment.

### `#[OUpdatedAt]`

Automatically updated whenever the record is modified (UPDATE).

- **Parameter**: `comment` (string) - Column comment.

### `#[ODeletedAt]`

Used for soft-delete functionality (tracking when a record was "removed").

- **Parameter**: `comment` (string) - Column comment.

Automatic timestamp fields also accept `timestamp_precision` (`?int`, 0–6). When omitted, they inherit the global ORM timestamp precision.

---

## Data Types (`OField` Constants)

| Field type | PHP property | MariaDB type |
| --- | --- | --- |
| `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT` | `?int` | Same SQL type |
| `BIGINT` | `?int` (signed, 64-bit PHP) / `?string` (unsigned) | `BIGINT` |
| `FLOAT`, `DOUBLE` | `?float` | `FLOAT`, `DOUBLE` |
| `DECIMAL` | `?string` | `DECIMAL(precision,scale)` |
| `CHAR`, `VARCHAR` | `?string` | `CHAR(max)`, `VARCHAR(max)` |
| `LONGTEXT` | `?string` | `LONGTEXT` |
| `BOOL` | `?bool` | `TINYINT(1)` |
| `DATE`, `DATETIME` | `?string` | `DATE`, `DATETIME` |
| `NUMBER` (legacy) | `?int` | `INT(11)` |
| `TEXT` (legacy) | `?string` | `VARCHAR(max)` |

- Canonical integer types enforce their signed/unsigned SQL ranges. `unsigned: true` is supported on canonical integers, `FLOAT`, `DOUBLE` and `DECIMAL`, not on `NUMBER`, `BOOL` or text fields. `INT UNSIGNED` requires 64-bit PHP. `BIGINT UNSIGNED` uses exact decimal strings, including generated identities and query parameters; its range is `0` to `18446744073709551615`. Never convert it to PHP `float` or an out-of-range PHP `int`.
- `FLOAT` and `DOUBLE` are approximate; non-finite values and nonzero inputs that underflow to zero are rejected. MariaDB may round `FLOAT` to binary32 on storage. `DECIMAL` is exact, with no automatic rounding. Unsigned numeric fields reject negative values. `ZEROFILL` is not supported by database introspection.
- `CHAR` and `VARCHAR` use valid UTF-8 strings and count Unicode code points, not bytes or grapheme clusters. `CHAR` accepts `max` from 1 to 255; `VARCHAR` requires a positive `max`, subject to server/row limits. No automatic padding, trimming or Unicode normalization is performed by PHP; MariaDB may strip trailing spaces on `CHAR` retrieval. Length and encoding are checked on normalization (constructor, hydration, conditions, defaults) and before saving direct assignments.
- `NUMBER` and `TEXT` are deprecated compatibility types. At this checkpoint `TEXT` still generates `VARCHAR(max)` and retains the old byte-based save validation. Do not treat it as native SQL `TEXT` yet. The migration to canonical names will be implemented at the end of the development cycle.

Auto-increment requires an integer type and no default. `CHAR` and `VARCHAR` can be non-incremental primary keys; `DECIMAL` cannot be a primary key.

`generateModel` already emits canonical numeric types and `CHAR`/`VARCHAR`. JSON-based `generateModelFrom`, `OBuild` and `generateModelFromDB` support the canonical numeric types and `VARCHAR`; `CHAR` generation and database introspection are still pending. Native `TINYTEXT`, `TEXT`, `MEDIUMTEXT` and JSON support are not complete.

### DECIMAL Fields

`OField::DECIMAL` must always use a `?string` property. The ORM does not accept `float` or `int` values for these fields, avoiding intermediate floating-point conversions.

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

The default precision is `10` and the default scale is `2`. Valid precision ranges from `1` to `65`; valid scale ranges from `0` to `30`, and scale can never exceed precision.

Both `.` and `,` are accepted as decimal separators on input:

```text
"12"    → "12.00"
"12.5"  → "12.50"
"12,5"  → "12.50"
"-0,50" → "-0.50"
```

The internal representation always uses `.` and exactly the number of fractional digits defined by `scale`.

Scientific notation, thousands separators and values requiring rounding are not accepted. A value with more fractional digits than allowed causes an error.

`precision` and `scale` can only be used with `OField::DECIMAL`. Using them with any other type causes a model definition error.

`OField::DECIMAL` is not allowed in `#[OPK]`.

---

## Usage Example

```php
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

class Product extends OModel {
    #[OPK(comment: 'Unique product ID')]
    public ?int $id = null;

    #[OField(type: OField::VARCHAR, max: 150, nullable: false, comment: 'Product name')]
    public ?string $name = null;

    #[OField(type: OField::INT, ref: 'category.id', comment: 'Link to category')]
    public ?int $id_category = null;

    #[OCreatedAt(comment: 'Creation timestamp')]
    public ?string $created_at = null;

    #[OUpdatedAt(comment: 'Last update timestamp')]
    public ?string $updated_at = null;
}
```

---

## Validation Logic

The `OModel` base class uses these attributes during the `save()` process:

1. **Length and encoding**: Canonical `CHAR`/`VARCHAR` use UTF-8 code points; legacy `TEXT` still uses bytes. Invalid normalized values may be rejected before `save()`.
2. **Nullability**: If a property is `null` but `nullable` is set to `false`, an exception is thrown.
3. **Primary Key**: Ensures at least one `#[OPK]` is defined before proceeding.

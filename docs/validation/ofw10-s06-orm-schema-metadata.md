# OFW 10 — S06 ORM schema metadata acceptance (C1.7)

## Status (2027-01-01)

S06 is **accepted within its agreed scope** on the development branch
`10.x-dev` of `osumionline/framework`. The final functional/validation
commit is [4fdef77](https://github.com/osumionline/framework/commit/4fdef770708a3ef351550ef8605851163efcda42)
(`test(orm): verify native constraint DDL replay`).

The maintainer confirmed the tests and administrative validation passed
and pushed the changes. Native execution evidence comes from the
maintainer's runs on MariaDB 12.3.3, not from a new run performed while
writing this report. This is development acceptance, not a 10.0 release
or a general guarantee of lossless schema reconstruction.

## Accepted contract

### Physical table identity and comments (C1.7a)

An optional, class-local `Osumi\OsumiFramework\ORM\OTable` attribute
accepts `name: ?string = null`, `comment: string = ''`,
`collation: ?string = null`, `indexes: array = []` and
`foreign_keys: array = []`. It is not inherited; multiple declarations
are invalid. A legacy `getTableName()` override may coexist when explicit
names agree exactly; historical inference remains the fallback.
Supported physical identifiers preserve case and underscores.

OTable, OPK, OField and automatic timestamp attributes retain comments.
Comment metadata generation is distinct from safe DDL serialization:
`OSqlComment::quote()` accepts valid UTF-8, at most 2048 Unicode code
points for table comments and 1024 for column comments, with no
supplementary characters, backslashes or unsupported C0/C1 controls
(TAB/LF/CR are allowed). Single quotes are doubled. Unsupported DDL
comments fail explicitly rather than being silently lost or changed.
Use external SQL for unrepresentable DDL. See the historical
[C1.7b.3a checkpoint](ofw10-development-checkpoint-c17b3a.md)
for MariaDB comment probes and the detailed C1.7a evidence.

### Collations (C1.7b)

- OTable, OField and OPK support a syntactically valid lowercase utf8mb4
  collation name or null; server availability is a separate concern.
  Declared metadata retains null. Effective text column collation is
  column declaration, then table declaration, then the historical
  `utf8mb4_unicode_ci`. Generated DDL explicitly emits the effective
  collation for supported text columns, as well as table charset/collation.
- CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT, LONGTEXT and legacy TEXT are
  supported within their existing type/key restrictions. Non-text, JSON
  and automatic timestamp fields do not support non-null collation
  declarations. JSON's physical representation and binary document
  equality remain independent of text collation. No PHP normalization
  or collation-aware comparison is introduced.
- JSON model definitions preserve optional table and applicable field
  collations; invalid definitions fail before generation.
- Database introspection preserves physical table and supported textual
  column collations (utf8mb4 only), including when different. It rejects
  missing/unrepresentable metadata rather than defaulting. Each recovered
  textual column has an explicit physical collation; introspection cannot
  recover whether it was originally inherited or explicitly declared.
- Native comparison and replay validated mixed table/column collations
  and JSON's independent equality under the dedicated test contract.
  The collation fixture upgrade and separate replay are in
  `tests/Fixtures/ORM/sql/c17b4b_mariadb_contract_collation_upgrade.sql`
  and `c17b4b_mariadb_contract_collation_replay.sql`.

### Explicit indexes and foreign keys (C1.7c)

The OTable metadata uses ordered lists of named definitions. Example:

```php
#[OTable(
    name: 'orders',
    indexes: [
        ['name' => 'ix_order_customer', 'columns' => ['tenant_id', 'customer_code'], 'unique' => false],
        ['name' => 'uq_order_code', 'columns' => ['tenant_id', 'order_code'], 'unique' => true]
    ],
    foreign_keys: [
        [
            'name' => 'fk_order_customer',
            'columns' => ['tenant_id', 'customer_code'],
            'referenced_table' => 'customers',
            'referenced_columns' => ['tenant_id', 'code'],
            'on_delete' => 'RESTRICT',
            'on_update' => 'CASCADE'
        ]
    ]
)]
```

- Indexes are ordinary or unique ascending, full-column BTREE indexes
  (including composite indexes). Names and column order are preserved.
  `unique` is a required boolean. PRIMARY is represented by OPK, not as
  a duplicated explicit index. Invalid names, duplicate names/columns,
  unknown local fields and unsupported full-column types are rejected.
- Foreign keys may be simple or composite, preserving the named target
  table and the order of local and referenced physical columns. Supported
  actions are NO ACTION, RESTRICT, CASCADE and SET NULL (NO ACTION by
  default); the latter
  requires nullable, non-PK local columns. Generated columns cannot
  be local FK columns. A declared local primary key or index must cover
  the FK columns as its leftmost ordered prefix. There is no implicit
  creation of a supporting index by the model. The same local column
  must not also declare the legacy field-level ref.
- The model definition/DDL validates the local model contract; MariaDB
  remains authoritative for target compatibility, physical index limits
  and enforcement. Legacy field refs remain available where compatible.
- JSON generation supports optional table.indexes and table.foreign_keys
  with the same definitions, shared normalization and validation.
- `generateModelFromDB` reads index metadata from information_schema
  STATISTICS, checks primary-index consistency with OPK metadata and
  groups foreign keys from REFERENTIAL_CONSTRAINTS/KEY_COLUMN_USAGE.
  Unsupported index types, prefixes, descending/ignored/packed indexes,
  index comments, cross-schema FKs, unsupported match metadata,
  generated referenced columns or inconsistent metadata fail explicitly.
  Supported constraints recover exact names, columns/order and actions.
- Inverse relationship helpers are generated only for unambiguous
  single-column relationships without name collisions. Null parent
  identity yields an empty result. Composite and ambiguous relationships
  retain metadata without inventing misleading helpers.

## Validation

Relevant automated tests include `tests/ORM/OModelTableMetadataTest.php`,
`tests/ORM/OModelCollationTest.php`,
`tests/Task/GenerateModelFromConstraintsTest.php`, the table/column
metadata and canonical type generation tests, and
`tests/Integration/ORM/OModelMariaDbContractTest.php`.

The protected native suite uses twelve exact InnoDB tables in
`ofw10_orm_contract_test`. The three constraint fixtures
`orm_contract_constraint_customers`, `orm_contract_constraint_orders`
and `orm_contract_constraint_regions` are installed via the separate
administrative script
`tests/Fixtures/ORM/sql/c17c6a_mariadb_contract_constraints.sql`.

`testNativeConstraintMetadataRoundTrip()` and
`testNativeGeneratedConstraintRelationships()` introspect the whole
database (12 generated models; three constraint model classes loaded),
assert exact metadata/DDL and exercise real persistence and supported
inverse relationships. They run inside the authorized rollback wrapper.
A temporary row in `orm_contract_text_records`, deliberately containing
values different from the defaults, enables exact supplementary Unicode
text default recovery. The row is rolled back; the tests must not replace
metadata recovery with a guessed default or weaken the safety guard.

`c17c6c_mariadb_contract_constraints_replay.sql`, under
`tests/Fixtures/ORM/sql/`, is a separate administrative validation,
not a PHPUnit DDL operation. The native test checks the exact generated
SQL against its BEGIN/END GENERATED DDL block. Replay uses a distinct
`ofw10_orm_constraint_replay` schema with original table names and
requires explicit administrative authorization. The maintainer validated
the standard SQL mode and NO_BACKSLASH_ESCAPES scenarios.

The replay compares 3 tables, 14 columns, 10 index entries, 6 table
constraints, 2 foreign keys and 3 foreign-key columns. It records the
explicit automatic timestamp nullability exception below, verifies the
original fixtures and removes the replay schema on success; a failed
verification preserves the replay schema for manual inspection.
The dedicated advisory lock and identity/inventory/emptiness guards remain
in force.

## Explicit limits and pre-release follow-up

**Automatic timestamp nullability:** six created_at/updated_at columns
in the constraint source fixtures are NOT NULL, while ORM-generated
DDL replays them as nullable. This is the explicitly tolerated column
metadata difference, not exact schema fidelity. Current automatic
timestamp attributes cannot express that physical nullability.
Review it separately before OFW 10.0 release: OModel save validation
currently precedes automatic timestamp assignment, so introducing a
non-null requirement naively may break new saves. Preserve nullable
soft-delete semantics and add appropriate regression/native coverage.
Do not weaken the replay or misstate the demonstrated result.

Arbitrary CHECK constraints, unsupported index/FK features, arbitrary
character sets or expressions, cross-schema FKs, complete schema
comparison/migration and lossless reconstruction of every MariaDB schema
are outside this acceptance. Recognized JSON CHECK metadata is an
independent supported contract. S03 still requires external DDL for
database-managed/generated models; S04/S15 behavior remains unchanged.
The legacy TEXT/NUMBER naming migration and native SQL TEXT remain
pending. No version change or publication is made by this acceptance.

## Implementation and validation references

| Area | Commit |
| --- | --- |
| C1.7a physical names and comments | [0131cd5](https://github.com/osumionline/framework/commit/0131cd5a91f39dbcb5ac616697f57be98ebd02fc), [907e638](https://github.com/osumionline/framework/commit/907e63826510eb258f328fd8ede1cf525956c600), [3b132a0](https://github.com/osumionline/framework/commit/3b132a03f6659765bc0e3e17ad4eb180314ab3c7), [75ec145](https://github.com/osumionline/framework/commit/75ec145f7ec0522affcf8a276b27f797db760637) |
| Table and column collations | [06849b0](https://github.com/osumionline/framework/commit/06849b01163ef0ccf82831018316b985a07f4f47), [24e816a](https://github.com/osumionline/framework/commit/24e816ae6fbb6734681a58b34c0abf45798eef67), [8a0b935](https://github.com/osumionline/framework/commit/8a0b935c0246ba16cc78e757389bb3deb3e3b517), [ac9a25b](https://github.com/osumionline/framework/commit/ac9a25b4765ea99ee8d374244bf3f30b441ce505) |
| Native collation/JSON semantics and replay | [2f80e9d](https://github.com/osumionline/framework/commit/2f80e9dfad0e8ffaaff69f8a3183a34d10d667a7), [a444b13](https://github.com/osumionline/framework/commit/a444b13c63390166d329c1ccaede783815a877ab), [c1fed24](https://github.com/osumionline/framework/commit/c1fed24680e955bb511d30dbbd398ee24dc14a85) |
| Explicit indexes and FKs | [d2bf9c4](https://github.com/osumionline/framework/commit/d2bf9c4527a133743111cd3c982e2197db579e80), [01a382a](https://github.com/osumionline/framework/commit/01a382a564c70b5c77ed11080df7dc1798d0e995) |
| JSON constraint generation | [2dde888](https://github.com/osumionline/framework/commit/2dde88885ddb81253bd9389b5ee2e36bb7cec485) |
| Physical metadata readers | [72e471f](https://github.com/osumionline/framework/commit/72e471fd1f5a51489e9f52b674f1bb9b852e96cb), [41595eb](https://github.com/osumionline/framework/commit/41595eb54eb6a2a8e84bec2a672022bca6d96964), [c6f4ed7](https://github.com/osumionline/framework/commit/c6f4ed789a50b95fb4dc68be97d4a10437c4f0b4) |
| Native fixtures, round trip and replay | [4b85441](https://github.com/osumionline/framework/commit/4b854414f2b9cd2729ae5852d85801edee176ea2), [ba5e83d](https://github.com/osumionline/framework/commit/ba5e83d6d68330d6c24466a9edbc6d965d0e10b6), [4fdef77](https://github.com/osumionline/framework/commit/4fdef770708a3ef351550ef8605851163efcda42) |

See the [current development checkpoint](ofw10-development-checkpoint-c17c6c.md)
for continuity and the next S07 audit.

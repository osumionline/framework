# OFW 10 - S05 ORM contract validation

## Status

- Development branch: `10.x-dev`.
- Development block: C1.1.
- Native MariaDB acceptance: PASS.
- Validation date: 2026-12-23.
- Release status: pending OFW 10 stable release.

## Background

The original regression was identified during the development
of Void Universe using Osumi Framework 9.12.2.

Namespaced ORM models overriding their physical table name
could perform write operations correctly, but read operations
could resolve the legacy inferred table name instead of the
explicit physical table name.

## Completed development blocks

| Block | Description                                          | Status |
| ----- | ---------------------------------------------------- | ------ |
| C1.0  | ORM regression contract                              | PASS   |
| C1.1a | Effective table metadata                             | PASS   |
| C1.1b | Recursive model discovery                            | PASS   |
| C1.1c | Namespaced model resolution and component generation | PASS   |
| C1.1d | Result cache identity and composite primary keys     | PASS   |
| C1.1e | Native MariaDB acceptance                            | PASS   |

## Validated behavior

- Explicit physical table names.
- Legacy inferred table names.
- Namespaced model identity.
- Effective table metadata validation.
- Recursive model discovery.
- Qualified model resolution.
- Namespaced component generation.
- Result cache separation by model identity.
- Composite primary key metadata and persistence.
- Native ORM insertion, update and deletion.
- Native ORM findOne, where, all and count operations.
- Filtered and unfiltered count operations.
- Unicode string persistence.
- Result cache invalidation after ORM writes.

## Native integration environment

The integration tests use a dedicated MariaDB database,
independent of application databases.

The database contains two synthetic InnoDB tables:

| Table                    | Primary key                  |
| ------------------------ | ---------------------------- |
| orm_contract_records     | Auto-increment integer       |
| orm_contract_memberships | Composite integer and string |

Both tables use the utf8mb4 character set.

The validated MariaDB environment uses the
utf8mb4_uca1400_ai_ci collation.

Timestamp columns use DATETIME(3).

At the time of the original S05 acceptance, ORM timestamp
generation still used second precision.

Configurable fractional-second precision was subsequently
implemented and validated in
[S01](ofw10-s01-orm-timestamp-precision.md).

## Security and isolation

- Dedicated database and database account.
- Explicit authorization before integration test execution.
- Credentials stored outside the repository.
- Restricted database privileges.
- Effective database and account identity verification.
- Exact synthetic schema validation.
- Empty table verification before execution.
- Exclusive advisory lock.
- Transaction rollback after test execution.
- Independent verification of empty tables after execution.
- No automatic schema creation or deletion.

The integration tests are skipped by default.

No application database is required or modified.

## Test references

Unit contract:

    tests/ORM/OModelTableMappingContractTest.php

Native MariaDB contract:

    tests/Integration/ORM/OModelMariaDbContractTest.php

Synthetic SQL schema:

    tests/Fixtures/ORM/sql/s05_mariadb_contract_tables.sql

## Acceptance results

The maintainer confirmed the following results on Debian:

- Native plural-table CRUD contract: PASS.
- Native composite-primary-key CRUD contract: PASS.
- Both integration tests executed successfully.
- No integration tests skipped during authorized execution.
- No residual records after execution.
- Full regression suite completed without failures.
- Integration tests skipped during unauthorized execution.

## Limitations

This acceptance covers the C1.1 model identity and physical
table mapping contract.

It does not establish complete acceptance of all future
ORM features.

Configurable timestamp precision was subsequently
implemented and validated in
[S01](ofw10-s01-orm-timestamp-precision.md).

Broader result cache consistency was subsequently
implemented and functionally validated in
[S15](ofw10-s15-orm-results-cache.md).

The following concerns remain separate development blocks:

- Additional SQL field types.
- Generated and read-only columns.
- Shared transaction coordination.

The native MariaDB integration environment will continue
to be reused for subsequent ORM acceptance tests.

## Conclusion

The original explicit-table read regression is resolved
and validated against native MariaDB.

C1.1 is accepted within its defined scope.

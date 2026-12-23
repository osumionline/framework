# OFW 10 - S01 ORM timestamp precision validation

## Status

- Development branch: `10.x-dev`.
- Development block: C1.2.
- Functional acceptance: PASS.
- Native MariaDB acceptance: PASS.
- Performance optimization: completed.
- Residual performance overhead: accepted and documented.
- Validation date: 2026-12-23.
- Release status: pending OFW 10 stable release.

## Background

The original ORM generated automatic timestamps using
second precision.

Applications requiring higher temporal precision, including
Void Universe, need configurable fractional-second precision
without bypassing the native ORM persistence contract.

S01 introduces fractional-second support while preserving
second precision as the default configuration.

## Completed development blocks

| Block    | Description                                    | Status |
| -------- | ---------------------------------------------- | ------ |
| C1.2a    | Precision configuration and temporal utilities | PASS   |
| C1.2b    | ORM attribute precision declarations           | PASS   |
| C1.2c    | Effective schema metadata and SQL generation   | PASS   |
| C1.2d    | Automatic timestamp persistence                | PASS   |
| C1.2e    | Canonical temporal normalization               | PASS   |
| C1.2f.1  | Native MariaDB timestamp round-trip            | PASS   |
| C1.2f.2a | Database-to-model generation                   | PASS   |
| C1.2f.2b | JSON-to-model generation                       | PASS   |
| C1.2f.3  | Initial performance benchmark                  | PASS   |
| C1.2f.4a | Temporal and metadata optimizations            | PASS   |
| C1.2f.4b | Repeated performance comparison                | PASS   |
| C1.2g    | Documentation and acceptance                   | PASS   |

## Configuration contract

The global ORM timestamp precision is configured as follows:

```json
{
	"orm": {
		"timestamp_precision": 3
	}
}
```

Supported precision values are integers between 0 and 6.

The default value is 0.

Automatic timestamp attributes inherit the configured
precision unless an explicit field-level override exists.

Ordinary DATETIME fields retain second precision unless
an explicit precision is declared.

Timestamp precision is independent of DECIMAL precision
and scale.

## Validated behavior

- Global automatic timestamp precision.
- Explicit field-level precision overrides.
- Mixed timestamp precisions within a single model.
- Backward-compatible second-precision default representation.
- Canonical DATETIME string normalization.
- Strict calendar and time validation.
- Rejection of non-representable fractional values.
- Truncation rather than rounding of generated timestamps.
- Preservation of the configured PHP timezone.
- Shared timestamp instant for automatic creation and update
  fields during insertion.
- Preservation of creation timestamps during updates.
- No automatic update timestamp changes for unchanged saves.
- Precision-aware soft deletion.
- Fractional timestamp persistence and hydration.
- Precision-aware dynamic CURRENT_TIMESTAMP defaults.
- Generation of DATETIME(n) SQL definitions.
- Generation of CURRENT_TIMESTAMP(n) SQL expressions.
- Native database metadata introspection.
- JSON model generation with timestamp precision.
- Effective model metadata cache isolation.

## Native integration acceptance

The existing dedicated MariaDB integration environment
introduced during S05 was extended with the synthetic
`orm_contract_timestamps` table.

The integration contract covers mixed-precision column
definitions, native persistence, hydration, automatic
timestamp behavior and database metadata introspection.

The existing database isolation, explicit authorization,
restricted account, advisory lock and rollback requirements
remain applicable.

No application database is required or modified.

The maintainer confirmed successful execution of the
regression suite on Windows and Debian, including authorized
native MariaDB integration tests on Debian.

## Performance methodology

The timestamp benchmark compares framework source snapshots
using a shared benchmark harness and synthetic SQL execution.

It does not measure native database execution or network
latency.

The repeated comparison alternates execution order across
multiple rounds to reduce sensitivity to system load.

Framework revisions:

| Profile                 | Revision                                   |
| ----------------------- | ------------------------------------------ |
| Pre-S01 baseline        | `b64b9de00f1f90972d272ecd3debec94774d42cf` |
| S01 before optimization | `3b373b32f37a27564ca549556e8639faa5cdcfae` |
| S01 after optimization  | `0c60081f3a3f1723b8218eb6bac9b45eb319f50e` |

The repeated benchmark results were committed in revision
`edd43335b3c976e40e90a7f1d72e2b131ede15ed`.

## Performance results

Median execution times in microseconds per operation:

| Scenario                 | Baseline | Optimized P0 | Optimized P3 | Optimized P6 |
| ------------------------ | -------: | -----------: | -----------: | -----------: |
| orm.create_warm          |    1.266 |        3.365 |        3.388 |        3.408 |
| orm.from_warm            |    2.138 |        9.725 |       10.220 |       10.140 |
| orm.create_and_insert    |   11.171 |       15.540 |       15.656 |       15.568 |
| orm.update               |   10.587 |       12.581 |       13.135 |       13.255 |
| orm.unchanged_save       |    8.179 |        9.531 |        9.982 |        9.909 |
| orm.from_and_soft_delete |    5.359 |       13.575 |       14.027 |       14.096 |
| orm.get_model            |    0.073 |        0.284 |        0.282 |        0.277 |
| orm.to_sql               |    2.098 |        2.717 |        2.855 |        2.764 |

Paired execution time changes after optimization:

| Scenario                 |      P0 |      P3 |      P6 |
| ------------------------ | ------: | ------: | ------: |
| orm.create_warm          | -10.89% |  -8.46% |  -8.81% |
| orm.from_warm            | -12.29% | -18.12% | -20.89% |
| orm.create_and_insert    |  -7.01% | -12.61% |  -6.96% |
| orm.update               |  -9.47% | -32.62% | -18.84% |
| orm.unchanged_save       | -13.17% | -22.65% | -20.94% |
| orm.from_and_soft_delete |  -8.23% | -16.22% |  -7.87% |
| orm.get_model            | -80.70% | -83.62% | -81.51% |
| orm.to_sql               |  -0.77% |  -2.93% |  -3.31% |

Negative values indicate reduced execution time.

All eight benchmark scenarios improved in the paired
comparison at all three evaluated precisions.

## Performance limitations

The optimized implementation remains slower than the
pre-S01 baseline.

Model hydration exhibits the largest substantial residual
absolute overhead because the new implementation performs
additional temporal validation and normalization.

Metadata retrieval exhibits a high relative overhead
against the baseline, but its absolute execution time
remains below one microsecond in this benchmark.

Some scenarios exhibit substantial variation between rounds.
Individual percentage improvements must therefore not be
treated as guaranteed production performance.

The benchmark does not establish the performance impact
of S01 on complete application requests or native SQL
workloads.

Further optimizations should be driven by representative
application profiling rather than synthetic repeated
timestamp values.

Temporal correctness must not be weakened to improve
benchmark results.

## Compatibility and migration

The default precision remains 0.

Existing applications do not need to enable fractional
timestamps.

Applications enabling higher precision must ensure that
their physical database column definitions are compatible
with their effective ORM timestamp precisions.

The ORM does not automatically alter existing database
tables.

Previously accepted invalid temporal values or values
requiring fractional information loss may now be rejected
by strict normalization.

Timestamp precision does not implement optimistic locking
or record versioning.

## Evidence

- `tests/ORM/OTimestampPrecisionTest.php`
- `tests/ORM/OTimestampPrecisionAttributesTest.php`
- `tests/ORM/OTimestampPrecisionSchemaTest.php`
- `tests/ORM/OTimestampPrecisionPersistenceTest.php`
- `tests/ORM/OTimestampPrecisionNormalizationTest.php`
- `tests/Core/OConfigTest.php`
- `tests/Task/GenerateModelFromDBTimestampPrecisionTest.php`
- `tests/Task/GenerateModelFromTaskTest.php`
- `tests/Integration/ORM/OModelMariaDbContractTest.php`
- `tests/Fixtures/ORM/sql/s01_mariadb_contract_timestamps.sql`
- `tests/Benchmark/ORMTimestampBenchmarkTest.php`
- `benchmarks/orm-timestamp.php`
- `benchmarks/orm-timestamp-compare.py`
- `benchmarks/results/ofw-10-orm-s01-optimization-linux.json`

## Conclusion

S01 is accepted within its defined functional scope.

The required automatic timestamp precision contract has
been implemented and validated against native MariaDB.

The residual performance overhead is documented and
accepted without weakening temporal consistency guarantees.

S01 does not block the subsequent OFW 10 development
stages.

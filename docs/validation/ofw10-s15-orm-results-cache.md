# OFW 10 - S15 ORM result cache validation

## Status

- Development branch: `10.x-dev`.
- Development block: C1.3.
- Functional acceptance: PASS.
- Native MariaDB acceptance: PASS.
- Initial performance benchmark: PASS.
- Initial memory retention benchmark: PASS.
- Extended comparative benchmark: pending release validation.
- Validation date: 2026-12-23.
- Release status: pending OFW 10 stable release.

## Background

The original ORM result cache retained database result rows
within the PHP process without explicit memory limits or
application-level cache configuration.

This behavior required additional consistency guarantees
for long-running CLI processes, workers and applications
using multiple database connections or transactions.

S15 introduces explicit cache controls, connection and
transaction awareness, and bounded result retention.

## Completed development blocks

| Block   | Description                              | Status   |
| ------- | ---------------------------------------- | -------- |
| C1.3a   | Global policy and explicit invalidation  | PASS     |
| C1.3b   | Connection and transaction awareness     | PASS     |
| C1.3c   | Fresh queries and cache limits           | PASS     |
| C1.3d   | Native MariaDB consistency validation    | PASS     |
| C1.3e.1 | Timing and memory benchmark harness      | PASS     |
| C1.3e.2 | Extended comparative benchmark           | DEFERRED |
| C1.3f   | Documentation and functional acceptance  | PASS     |

## Configuration contract

The result cache is configured through the `orm` section:

```json
{
    "orm": {
        "results_cache_enabled": true,
        "results_cache_max_entries": 128,
        "results_cache_max_entry_bytes": 65536
    }
}
```

These are the default configuration values.

The enabled setting accepts boolean values only.

Both limits must be strictly positive integers.

Changing any of these configuration values invalidates
previously cached result rows without clearing model
metadata caches.

## Public API

Runtime configuration:

- `OConfig::setOrmResultsCacheEnabled()`
- `OConfig::getOrmResultsCacheEnabled()`
- `OConfig::setOrmResultsCacheMaxEntries()`
- `OConfig::getOrmResultsCacheMaxEntries()`
- `OConfig::setOrmResultsCacheMaxEntryBytes()`
- `OConfig::getOrmResultsCacheMaxEntryBytes()`

Explicit invalidation:

- `OModel::invalidateResultsCache()`

Fresh query operations:

- `OModel::findOneFresh()`
- `OModel::where()` with `['cache' => false]` in its options.
- `OModel::all()` with `['cache' => false]` in its options.

The existing `findOne()` method signature is preserved.

The query cache option must be a boolean.

An explicit cache value of `true` does not override the
global cache policy or transaction restrictions.

Fresh queries invalidate previously cached result rows
and neither read from nor populate the result cache.

## Cache identity and consistency

The result cache is associated with a single active
framework context, configuration object and PDO connection.

Weak references are used to track these objects without
extending their lifetimes.

The cache is invalidated when an ORM operation observes
a different connection, framework context or configuration
object.

The cache is not used or populated during active
transactions.

Existing result rows are invalidated when an ORM operation
observes an active transaction.

Successful ORM writes continue to invalidate cached
result rows.

Only successfully executed and hydrated query results
are eligible for caching.

Cached rows are hydrated into new model instances on
each retrieval.

Model identity, physical table identity, query conditions
and query options participate in cache identity.

## Memory limits

The default maximum number of retained query results
is 128.

The default maximum estimated size of an individual
cache entry is 65536 bytes.

These limits apply to cached query results, not individual
database records.

When the maximum entry count is reached, the oldest
entries are discarded first using FIFO eviction.

Cache hits do not update eviction order.

Results exceeding the estimated entry size limit are
returned normally without being cached.

The entry size estimation includes cache key lengths,
field names, string values and fixed row and field costs.

This estimation is not an exact measurement of PHP
heap allocation or operating system resident memory.

The default configuration provides a nominal estimated
entry budget of 8 MiB across retained entries. It does
not establish an absolute PHP process memory limit.

## Native MariaDB acceptance

The dedicated S05 native MariaDB integration environment
was extended with result cache consistency scenarios.

The contract covers:

- Transactional reads and direct SQL writes.
- Explicit result cache invalidation.
- Global cache policy changes.
- Fresh query operations.
- Writes through an independent PDO connection.
- Reads after transaction commit and rollback.

Native integration tests require the existing explicit
S05 authorization.

Scenarios that commit synthetic fixture records require
additional explicit S15 authorization:

`OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS`.

Committed fixtures are isolated to the dedicated test
database and cleaned up using their exact record identity.

The existing database identity verification, restricted
account, advisory lock and empty table verification
requirements remain applicable.

No application database is required or modified.

The maintainer confirmed successful regression testing
on Windows and Debian, including native integration
validation on Debian.

## Initial benchmark methodology

Benchmark revision:

`5d33d9f39efba9b942aa5745dc66e5ca5ae0c168`

Framework revisions selected for future extended comparison:

| Profile  | Revision                                 |
| -------- | ---------------------------------------- |
| Pre-S15  | `ed96b635ea27a0c8ee9bbd6473626109247485d9` |
| Post-S15 | `a1e6e21c9ee4bcf45b7f8432dde505f141a5522b` |

The initial benchmark was executed on Debian using
PHP 8.6.1.

Timing configuration:

- 100 operations per sample.
- 5 measured samples.
- 2 warmup batches.
- Timestamp precision: 3.
- Timezone: UTC.
- One PHP process per benchmark mode.
- Synthetic PDO execution without a native database.

The benchmark validates both hydrated result counts
and SQL query counts.

The miss scenario includes explicit cache invalidation
before each operation.

## Initial timing results

Median execution times in microseconds per operation:

| Scenario     | Hit    | Miss   | Disabled | Fresh  | Transaction |
| ------------ | -----: | -----: | -------: | -----: | ----------: |
| orm.find_one | 10.447 |  8.040 |    6.383 |  6.554 |       6.538 |
| orm.where    | 51.202 | 42.531 |   47.843 | 31.301 |      31.677 |
| orm.all      | 47.998 | 37.956 |   45.988 | 30.300 |      48.324 |

P95 execution times in microseconds per operation:

| Scenario     | Hit    | Miss   | Disabled | Fresh  | Transaction |
| ------------ | -----: | -----: | -------: | -----: | ----------: |
| orm.find_one | 10.571 | 11.471 |    8.518 |  7.066 |       6.658 |
| orm.where    | 51.441 | 47.933 |   48.324 | 31.454 |      43.167 |
| orm.all      | 51.329 | 44.478 |   46.982 | 35.470 |      48.500 |

SQL queries per scenario, including warmup operations:

| Mode        | Expected | Observed |
| ----------- | -------: | -------: |
| Hit         |        0 |        0 |
| Miss        |      700 |      700 |
| Disabled    |      700 |      700 |
| Fresh       |      700 |      700 |
| Transaction |      700 |      700 |

All benchmark SQL execution contracts were satisfied.

## Initial memory retention results

The initial memory benchmark executed 1000 distinct
ORM queries in each PHP process.

Memory usage in KiB:

| Operations | Enabled entries | Enabled memory | Disabled entries | Disabled memory |
| ---------- | --------------: | -------------: | ---------------: | --------------: |
|          0 |               0 |        1188.96 |                0 |         1188.65 |
|        200 |             128 |        1309.73 |                0 |         1189.23 |
|        400 |             128 |        1310.10 |                0 |         1189.59 |
|        600 |             128 |        1310.47 |                0 |         1189.96 |
|        800 |             128 |        1310.84 |                0 |         1190.33 |
|       1000 |             128 |        1311.20 |                0 |         1190.70 |

Summary:

| Measurement                | Enabled    | Disabled |
| -------------------------- | ---------: | -------: |
| Retained memory delta      | 122.24 KiB | 2.05 KiB |
| Allocated memory delta     |   0.00 KiB | 0.00 KiB |
| Released by invalidation   | 119.83 KiB | -0.37 KiB |
| Entries after invalidation |          0 |        0 |

Allocated PHP memory remained at 2048 KiB in both
benchmark processes.

The result cache respected the configured maximum of
128 entries.

No result cache entries were retained when caching
was disabled.

The small negative released-memory measurement in the
disabled mode is consistent with measurement and reporting
overhead rather than retained result cache entries.

## Performance limitations

These initial measurements are synthetic smoke benchmarks,
not comparative performance acceptance results.

The PDO spy does not represent database network latency,
server execution time or native driver costs.

Cache hit timings may therefore exceed cache miss timings
without implying that caching is detrimental in production.

The initial benchmark does not establish a performance
regression or improvement relative to pre-S15 revisions.

The extended comparison is deferred to the OFW 10
pre-release performance validation stage.

That comparison must include:

- Paired pre-S15 and post-S15 timing measurements.
- Multiple alternating benchmark rounds.
- Round-to-round timing variation.
- At least 50000 distinct queries per memory workload.
- Pre-S15 unbounded cache retention.
- Post-S15 bounded cache retention.
- Post-S15 disabled cache retention.
- A versioned JSON result artifact.

## Consistency limitations

The result cache is local to the current PHP process.

It is not a distributed cache and does not provide
cross-process invalidation.

External SQL writes and writes performed by another
connection or process may require explicit invalidation,
a fresh query or disabled result caching.

A transaction started and completed through raw PDO
without any intervening ORM operation cannot be detected
retroactively by the ORM.

Changes to database session state through the same PDO
connection may require explicit invalidation.

Fresh queries remain subject to the database transaction
isolation level.

S15 itself does not implement optimistic locking, pessimistic
locking or shared transaction coordination. Subsequent
[S04 acceptance](ofw10-s04-orm-transactions-and-locking.md)
adds managed default-PDO transaction callbacks and explicit
FOR UPDATE reads. Managed outer scopes invalidate all cached
rows before begin and on exit, including direct-SQL-only
callbacks, commit, rollback and coordination errors.
Locking reads invalidate and bypass the cache, regardless of
the cache option, and require an active transaction.
External PDO transactions that never interact with the ORM
still require explicit invalidation or fresh reads. No
distributed coherence or optimistic locking is introduced.

Applications requiring strict freshness should select
the appropriate database consistency and cache policies.

## Compatibility

Result caching remains enabled by default.

Existing ORM read method signatures are preserved.

Applications do not need to configure new cache settings
unless they require different behavior or limits.

The new default limits may cause previously retained
results to be evicted or bypassed.

Result caching is no longer permitted when the ORM
observes an active transaction.

Model metadata caching is independent of result caching.

## Evidence

- `tests/Core/OConfigTest.php`
- `tests/ORM/OModelResultsCacheTest.php`
- `tests/ORM/OModelResultsCacheContextTest.php`
- `tests/ORM/OModelResultsCacheLimitsTest.php`
- `tests/Integration/ORM/OModelMariaDbContractTest.php`
- `tests/Benchmark/ORMResultsCacheBenchmarkTest.php`
- `benchmarks/Fixtures/BenchmarkResultsCacheRecord.php`
- `benchmarks/orm-results-cache.php`

## Conclusion

S15 is functionally accepted within its defined scope.

The ORM result cache now provides explicit cache policies,
connection awareness, transaction awareness, fresh query
operations and bounded result retention.

The regression suite and initial timing and memory
benchmarks have completed successfully.

Extended comparative performance validation remains
pending before the OFW 10 stable release.

S15 does not block the subsequent feature development
stages.

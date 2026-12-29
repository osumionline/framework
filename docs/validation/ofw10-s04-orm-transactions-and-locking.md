# OFW 10 - S04 shared ORM transactions and explicit locking

## Status

Accepted within the scope of C1.6 on 2026-12-30, on branch `10.x-dev`.
The maintainer confirmed the Windows regression suite and Debian native
MariaDB validations during development and confirmed the final block was
tested and pushed. The last functional/validation commit is
[d584ea1](https://github.com/osumionline/framework/commit/d584ea1c15f409c9350b23f832febf322803a36c);
the reviewed pre-documentation HEAD is
[cf68d8f](https://github.com/osumionline/framework/commit/cf68d8f9df7ad325bcee2c9e72801288cbd11b17),
which includes formatting of the final integration tests.

The accepted contract is narrower than all proposals in
[Void Universe OFW suggestions](https://github.com/igorosabel/Void/blob/main/docs/technical/ofw-suggestions.md).
No Void-specific logic, additional dependency, version bump or release
is introduced.

## Connection identity

- ORM reads, writes and S03 refreshes obtain the default PDO through
  `ODB::getInstance(): PDO`. Models do not own independent database
  connections. Different ODB wrappers need not be the same object.
- The active core's ODBContainer lazily registers connections by the
  complete tuple driver, host, user, password, database and charset,
  using an opaque SHA-256 index over length-prefixed values.
  Matching settings in the same container reuse the identical PDO.
  Different settings or independent containers can yield separate PDOs.
- `ODBContainer::getConnectionByIndex(string): ?array` is a non-creating
  lookup returning the registered index and link or null.
- An existing ODB wrapper's `connect()` verifies the original PDO
  registration; removal or replacement is rejected instead of silently
  moving that wrapper to another connection. Removing a registry
  reference does not forcibly disconnect PDOs retained elsewhere.
- `ODB::inTransaction(): bool` checks the default PDO, including the
  managed context when present. Connection acquisition or context
  validation may throw. It is not a global test of every connection.

## Managed transaction API

`ODB::transaction(callable $callback): mixed` owns the outermost
transaction on the framework's default connection. The callback receives
that exact PDO and its return value is returned unchanged after a
successful commit, including false, null and other mixed values.

Example with application-defined models (both writes use the default PDO):

```php
<?php

declare(strict_types=1);

use Osumi\OsumiFramework\ORM\ODB;

ODB::transaction(static function (\PDO $pdo): void {
    $user = User::findOneForUpdate(['id' => 42]);
    if ($user === null) {
        throw new \RuntimeException('User not found.');
    }

    $user->name = 'Updated name';
    if (!$user->save()) {
        throw new \RuntimeException('User update failed.');
    }

    $audit = AuditEntry::create(['user_id' => 42, 'action' => 'rename']);
    if (!$audit->save()) {
        throw new \RuntimeException('Audit insert failed.');
    }
});
```

The example assumes transactional tables and declared model fields.
Returning false is not a rollback signal: explicitly throw when a
failed operation must prevent commit. A callback may also execute
prepared SQL through its PDO. Only transactional work on that PDO
belongs to the atomic unit; external effects do not roll back.

The coordinator verifies begin and commit results and transaction
state. An escaping Throwable triggers rollback if PDO reports an active
transaction. It preserves the original failure when cleanup succeeds;
coordination failures use
`Osumi\OsumiFramework\Exceptions\OTransactionException`.
If rollback fails or cannot be verified, the exception retains the
original failure via `getPrevious()` and the additional cleanup failure
via `getRollbackFailure(): ?Throwable`. A coordination failure does not
prove that the server committed or rolled back; do not blindly retry.
Coordinator ownership and cached rows are cleared when the outer scope
finishes, even after errors.

## External transactions and ownership

An application may use `ODB::getInstance()` and PDO's
`beginTransaction()`, `commit()` and `rollBack()` directly. ORM work
on that same registered PDO participates in the active transaction.
Ordinary ORM writes and S03 refreshes do not own or finalize it.

The managed API refuses to adopt an already active externally owned
transaction (LogicException), without beginning, committing or rolling
it back or invoking the callback. Applications remain responsible for
external transaction lifecycle, failures and explicit S15 cache
invalidation. Transactions on an independent PDO are not joined.

## Nested participation and rollback-only

A nested `ODB::transaction()` participates in the original managed
transaction on the same connection. It returns its own callback result,
but only the outermost scope can finalize the physical transaction.
There are no savepoints and no partial commit/rollback guarantees.

A Throwable escaping a nested callback marks the outer transaction
rollback-only, with the first recorded cause. Catching it in an outer
callback does not restore commit eligibility. Further nested
participation is rejected; the outer scope cannot commit, and attempts
rollback even if its own callback returns normally. The coordinator
does not generally prevent otherwise valid SQL in a rollback-only
scope. Stop work and propagate the failure.

An exception caught entirely within a callback is not, solely by being
thrown, reported to the coordinator. A normal return can commit unless
rollback-only or another coordination failure has been established.
Do not swallow a persistence failure when the transaction must roll back.

## Context guard and its boundaries

The internal OTransaction coordinator captures the core, OConfig,
ODBContainer, connection settings, registration index and exact PDO
identities at entry. Context checks protect default connection
acquisition, ODB construction/connect/query, nested participation and
outer commit. Detected replacement/removal, configuration changes,
different connection requests or invalid transaction state reject the
operation and mark the active managed transaction rollback-only.
A context change detected before commit also prevents commit even if
no further ORM operation occurred. Cleanup uses the captured original PDO.

Do not replace core/config/container, switch settings, remove or replace
the connection, manually finalize or start transactions, or execute
SQL that implicitly commits during a managed callback. Context/state
checks are not an event log: a change restored between checks, or an
external commit followed by a new begin before a check, cannot be
reliably identified. Direct container calls and raw PDO access are not
intercepted; they must respect the same application contract. This
is not an isolation boundary against arbitrary application code.

## Locking reads

Public ORM API:

- `findOneForUpdate(array $conditions): ?static`.
- `where(array $conditions, array $options = []): array` with
  `['for_update' => true]`.
- `all(array $options = []): array` with the same option.

The option must be a boolean. Omitting it or explicitly passing false
preserves ordinary behavior and cache identity. An empty where condition
delegates to all. The ordinary condition/type/projection/table contracts
remain active; FOR UPDATE follows ORDER BY, LIMIT and OFFSET.
findOneForUpdate uses LIMIT 1 and returns null for no matching row.
count() is unchanged.

A locking read requires an active transaction on the actual default PDO,
whether application-owned or managed. Without one it throws
LogicException before preparing/executing the SELECT. The lock is
acquired by MariaDB, not by PHP. Reads hydrate new models and invalidate
all cached result rows; they never consume or populate the result
cache, even when cache is explicitly true. Failures after entering the
query path do not restore invalidated rows. Native PDO errors propagate
to the caller; an escaping error in a managed callback triggers its
owner's cleanup, not cleanup of another connection.

The SQL engine, transaction isolation, query execution plan and schema
determine the records/ranges locked, contention and wait behavior.
There is no guarantee of a particular lock granularity or acquisition
order, and fresh does not mean bypassing isolation. Do not hold locks
during unnecessary slow operations. No optimistic locking, shared
locks, NOWAIT, SKIP LOCKED, automatic retry or deadlock recovery policy
is added.

## S15 consistency

The outer managed scope clears the local result cache before beginning
and again when it exits, including SQL-only callbacks, callback errors
and transaction coordination errors. Active transactions bypass normal
result caching; explicit locking reads also invalidate and bypass it.
Positive and negative cached results from all model classes are affected.
Model metadata caching is not disabled.

For raw PDO transactions which begin and end without ORM participation,
the ORM cannot detect the lifecycle retroactively. Explicitly invalidate
results around external transaction boundaries (including in failure
cleanup), or use fresh reads or disable the result cache where appropriate.
Other connections/processes and direct external SQL still require
application-managed coherence. The cache remains local and bounded.
See [S15](ofw10-s15-orm-results-cache.md); extended benchmarks are deferred.

## S03 interaction

The ordinary write and its automatic managed-field refresh execute on
the same PDO inside the caller's transaction. No implicit commit or
rollback is added by save/delete/refresh. The existing
`ODatabaseManagedRefreshException::wasWriteExecuted()` flag describes
successful SQL execution, not a commit or affected-row guarantee.

If a refresh failure escapes the owning callback, the coordinator
attempts rollback. If it escapes a nested callback and is caught by
the outer callback, rollback-only prevents commit. Catching it entirely
inside the owner and returning normally can commit a successful write.
An application-owned transaction retains its external owner.

A database rollback is not an in-memory object rollback: PHP models,
generated identities, snapshots and refreshed values can describe
the executed writes rather than the resulting database state. Discard
affected instances or reload with a fresh query after resolving the
transaction. See [S03](ofw10-s03-orm-database-managed-fields.md).
No change to the S03 refresh exception's meaning is made.

## Native MariaDB acceptance

The existing eight-table, dedicated InnoDB test schema is unchanged.
The secondary PDO is created with an independent ODBContainer while
the primary remains the framework default. Both sessions are authorized
and checked for effective identity, database, schema, constraints,
driver, distinct CONNECTION_ID(), and the same advisory lock owned
by the primary. Test-only session settings bound InnoDB row lock waits
to 1 second and metadata lock waits to 3 seconds; no server or
application defaults are changed. Committed fixtures retain the existing
additional explicit authorization, known-key cleanup in finally,
rollback of active sessions and empty-schema verification.

The following native tests establish:

- `testNativeIndependentConnectionsTransactionState`,
  `testNativeIndependentConnectionsFailureCleanup`: independent
  transaction state and cleanup with two authorized PDO sessions.
- `testNativeForUpdateAcquiresAndReleasesLock`: four cases covering
  external/managed commit and rollback and findOneForUpdate/where/all.
  Conflicting reads/writes on the independent session time out while
  the primary owns the lock; the lock becomes available after completion.
- `testNativeForUpdateReportsConnectionContention`: an independent
  owner's native lock timeout propagates through a managed ORM read;
  cleanup does not finalize that independent transaction. The read can
  succeed after the independent lock is released.
- `testNativeManagedTransactionAtomicity`: ordinary and generated
  model writes across nested callbacks, same-PDO refresh, isolation
  from an independent observer, commit, escaped failure and caught
  nested failure, including post-transaction S15 positive/negative rows.
- `testNativeManagedSqlOnlyTransactionCacheBoundaries`: commit and
  rollback of direct SQL without ORM operations inside the callback;
  old cached rows and misses are not reused at the boundary.

Native timeout assertions use MariaDB error 1205 / SQLSTATE HY000;
these tests do not promise a portable lock error code across engines.

Unit/regression evidence:
`tests/ORM/ODBContainerTest.php`, `tests/ORM/ODBTest.php`,
`tests/ORM/ODBTransactionTest.php`,
`tests/ORM/ODBTransactionNestingTest.php`,
`tests/ORM/ODBTransactionContextTest.php`,
`tests/ORM/OModelLockingReadTest.php`,
`tests/ORM/OModelDatabaseManagedPersistenceTest.php`
(including testManagedTransactionRefreshFailure), and existing S15 tests.
Native evidence is in `tests/Integration/ORM/OModelMariaDbContractTest.php`.

Reproduce the full authorized regression on Debian:

```bash
cd /home/dunedain/composer/framework && \
OFW_ORM_S05_ENABLE=I_ALLOW_TEST_WRITES \
OFW_ORM_S05_CONFIG="$HOME/.config/osumi-framework/orm-s05-mariadb.json" \
OFW_ORM_S15_ENABLE_COMMITTED_FIXTURES=I_ALLOW_COMMITTED_TEST_ROWS \
php vendor/bin/phpunit && \
git diff --check
```

Do not run the native suite against application databases. No PHPUnit
DDL is introduced. Unauthorized native cases intentionally skip.

## Implementation history

| Commit | Description |
| --- | --- |
| [9e76a74](https://github.com/osumionline/framework/commit/9e76a74d56cf8483acbe615bb110d9b9432f4b1e) | Preserve registered PDO identity |
| [c9431c9](https://github.com/osumionline/framework/commit/c9431c96254c26ff66a13ebaea78a5d88c2d244c) | Callback-based transaction coordination |
| [fd8bedc](https://github.com/osumionline/framework/commit/fd8bedcdc06f1e0a83323e843958f9d693c14de8) | Centralize framework-specific exceptions |
| [6e62ad0](https://github.com/osumionline/framework/commit/6e62ad0663c8d2f76746fa3082ff5d540be33c26) | Nested rollback-only transactions |
| [204abf2](https://github.com/osumionline/framework/commit/204abf224ce8820f15cfcfbe04c3ee8bafd26279) | Guard managed transaction context |
| [f7c4afb](https://github.com/osumionline/framework/commit/f7c4afb636c82efbc7526eb897755c1a49cabe8b) | Explicit FOR UPDATE reads |
| [6cd5d15](https://github.com/osumionline/framework/commit/6cd5d15de5321bffbdc394674e4b6a6f5b1aa3c9) | Authorized independent sessions |
| [9d4e5e6](https://github.com/osumionline/framework/commit/9d4e5e67bffdffafcd03b89b747e652318f826f9) | Native locking and release |
| [d584ea1](https://github.com/osumionline/framework/commit/d584ea1c15f409c9350b23f832febf322803a36c) | Native atomicity and S03/S15 integration |

Formatting and file-move cleanup commits are included in the reviewed
HEAD but omitted from this functional table. The framework-owned
exceptions now reside in `src/Exceptions`: OInsertIdentityException,
ODatabaseManagedRefreshException and OTransactionException. Use their
new namespace when importing them in development code.

## Acceptance boundaries and continuity

S04 does not guarantee distributed/multi-connection atomicity,
savepoints, rollback of in-memory state, asynchronous or Fiber-local
transaction ownership, automatic reconnect, automatic recovery of damaged
sessions or durable external effects. Connection/worker cleanup,
reinitialization, session lifecycle and clock policy remain subjects
for S07. Schema metadata, constraints and DDL preservation remain
subjects for S06. The final PHP 8.5 regression and extended
performance comparisons remain pending. Composer stays at 9.12.2,
PHP minimum 8.5. No release has taken place.

Next: audit S06 rather than assuming every suggestion is accepted.
See the [C1.6g development checkpoint](ofw10-development-checkpoint-c16g.md).

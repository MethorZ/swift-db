# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Proposed as 1.4.0 (additive API, bug fixes for connection loss).

### Added
- `TransactionLostException` (extends `ConnectionException`), thrown when the session of an open transaction ends. `isCommitOutcomeUnknown()` is true when it ended during COMMIT or during any statement that can commit (COMMIT, DDL and other implicitly committing statements, CALL, SET, or a failure SwiftDb could not attribute to a statement); "nothing was committed" is only claimed when the failing statement cannot commit.
- `Connection::getSessionGeneration(): int` - changes when a session opens and as soon as SwiftDb sees it end (`disconnect()`, a lost connection on any statement); a holder of session state (`GET_LOCK`, temporary tables, session variables) compares it before relying on that state.
- `Connection::getTransactionSerial(): int` - changes at every transaction boundary SwiftDb sees (used by `BulkInsert`).
- `Connection::isTransactionLost(): bool` and `Connection::acknowledgeTransactionLoss(): void` (explicit reset without `rollback()`).
- `Connection::executeWithoutReconnect(callable $op): mixed` - runs an operation without reconnecting, but with transaction-loss detection.

### Changed
- `ConnectionException` is no longer `final`, so `TransactionLostException` can extend it.
- `QueryBuilder`, `AbstractRepository` and `BulkInsert` run their statements through `executeWithoutReconnect()` (outside a transaction their behaviour is unchanged: no reconnect, same exceptions).
- `getPdo()` returns a guarded subclass of `PDO`, and statements it prepares use a guarded subclass of `PDOStatement` (unless the configuration sets its own `PDO::ATTR_STATEMENT_CLASS` or uses `PDO::ATTR_PERSISTENT`, for which PDO refuses a statement class). Statements run directly on that PDO, and statements prepared earlier and executed later, record losses and server rollbacks like every other path and are refused after a loss. A ROLLBACK statement, `rollBack()` on the PDO, `Connection::rollback()` or `acknowledgeTransactionLoss()` clears the loss. Outside a transaction they behave like plain PDO.
- `BulkInsert::__destruct()` only writes pending rows in the transaction context they were added in, and never throws: after a rollback, a commit or a transaction loss the rows are discarded (writing them would autocommit them outside their transaction), and a failed flush discards them with an error-log entry instead of replacing an exception that is unwinding the stack (which broke whole-unit deadlock retries). Call `flush()` explicitly.

### Fixed
- **Data integrity**: a lost connection inside a transaction was silently reconnected by `executeWithReconnect()` (and so by `prepare()`, `query()`, `execute()`, `fetchOne()`, `fetchAll()`). The server had already rolled the transaction back, the failed statement was repeated on the new session and every later statement autocommitted, so the second half of a transaction was committed piece by piece and `commit()`/`rollback()` only reported "There is no active transaction". Inside a transaction (begun through `Connection`, directly on the PDO from `getPdo()` or with `START TRANSACTION`) a lost session now throws `TransactionLostException`, the statement is not repeated, and every further statement, `getPdo()`, `beginTransaction()` and `commit()` is refused until `rollback()` or `acknowledgeTransactionLoss()`. `rollback()` after a loss returns `true` instead of throwing, so it never masks the original error in a catch block. `disconnect()`, `reconnect()` and `connect()` with an open transaction count as a loss as well. An inactivity disconnect (`4031`) or a server shutdown (`1053`) inside a transaction is recognised as a loss too.
- A connection lost during `commit()` throws `TransactionLostException` with `isCommitOutcomeUnknown()` instead of a raw `PDOException`; the COMMIT is never repeated and the later `rollback()` no longer fails with "MySQL server has gone away".
- `Connection::execute()` no longer repeats a write whose connection was lost while it executed (the server may already have applied it): the `PDOException` is rethrown. A connection that is already lost when the statement is prepared is still reconnected, so the first write after an idle disconnect keeps working (with native prepares, the package default). `BulkInsert` batches are never repeated either. Reads (`fetchOne()`, `fetchAll()`, `query()`, `prepare()`) keep the reconnect-and-retry behaviour.
- **Data integrity**: `AbstractRepository::executeWithDeadlockRetry()` (used by `save()`) repeated a single statement inside an open transaction after a deadlock (`1213`), which rolls the whole InnoDB transaction back, so the repeated statement and everything after it autocommitted. The same happened after a lock wait timeout (`1205`) on servers with `innodb_rollback_on_timeout=ON`. Inside a transaction such a failure is no longer retried: the `DeadlockException` (or the original `PDOException` on `Connection` methods) reaches the caller, the transaction counts as lost (`isTransactionLost()`), and every further statement and `commit()` is refused with `TransactionLostException` until `rollback()`; that `rollback()` keeps the live session. A lock wait timeout that only rolled back the statement (`innodb_rollback_on_timeout=OFF`, the default) keeps the transaction and is still retried; the server setting is read once per session. Retrying outside a transaction, including a whole `transaction()` unit wrapped in the retry, is unchanged.
- Outside a transaction, `query()`, `fetchOne()` and `fetchAll()` repeated any statement after a lost reply, including writes the server may already have applied. A statement is now only repeated when it clearly only reads (`SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN`, `TABLE`, `VALUES`, without `INTO`, `ANALYZE` or the lock functions `GET_LOCK`/`RELEASE_LOCK`/`RELEASE_ALL_LOCKS`) or when it never ran because its prepare already lost the connection (native prepares, the default). Everything else is sent once and the `PDOException` is rethrown. `prepare()` and `executeWithReconnect()` (whose caller declares the operation repeatable) are unchanged.
- A session with autocommit switched off (`SET autocommit = 0` or `PDO::ATTR_AUTOCOMMIT => false`) is treated like an open transaction: a lost connection is not reconnected, so later statements cannot silently autocommit on a new session.
- Error `1206` (lock table full) inside a transaction is handled like a deadlock: InnoDB rolls the whole transaction back.
- `executeWithReconnect()` retried without limit when every attempt lost the connection (for example a packet above `max_allowed_packet`): the attempt counter was reset by every successful reconnect. It now reconnects at most three times per operation.

## [1.3.1] - 2026-11-30

### Security
- PHP requirement raised to `~8.4.28 || ~8.5.13 || ~8.6.0`. PHP 8.4.28 and 8.5.13 fix use-after-free bugs that can lead to remote code execution (CVE-2026-129474, CVE-2026-129496), PHP-FPM request smuggling (CVE-2026-129289) and a PHP-FPM local privilege escalation (CVE-2026-129291), among others.

### Added
- PHP 8.6 support, tested in CI.

### Changed
- CI runs on PHP 8.4.28, 8.5.13 and 8.6.0; code style and static analysis run on 8.6.0. The integration-test PHP service uses `php:8.6.0-cli-trixie`, and the obsolete `version` key is removed from `docker-compose.yml`.

### Fixed
- Removed `!== false` checks on `PDOStatement::fetchAll()` results in `QueryBuilder::get()` and `AbstractRepository::fetchAll()`. `fetchAll()` always returns an array since PHP 8.0, and current PHPStan reports the checks as errors.

## [1.3.0] - 2026-10-22

### Changed
- PHP requirement raised to `~8.4.27 || ~8.5.12` (releases patched for php2shell: CVE-2026-109618, CVE-2026-109619). PHP 8.3 is no longer supported.
- Updated dependencies: ramsey/uuid ^4.9; development: phpunit/phpunit ^13.4, phpstan/phpstan ^2.3, slevomat/coding-standard ^8.31, squizlabs/php_codesniffer ^4.0.1.
- `ConnectionConfig` default options use `Pdo\Mysql::ATTR_FOUND_ROWS` instead of `PDO::MYSQL_ATTR_FOUND_ROWS`, which PHP 8.5 deprecates (same value, no behaviour change). SECURITY.md examples use `Pdo\Mysql::ATTR_SSL_*`.
- Integration-test services use `mysql:8.4` (LTS) and `php:8.5.12-cli-trixie`; removed the `--default-authentication-plugin` flag that MySQL 8.4 no longer accepts.
- `AbstractEntity::getDirtyFields()` compares extracted values strictly instead of by string cast, so changes such as `null` to `''` or `0` to `null` are now detected as dirty.

## [1.2.0] - 2026-02-19

### Added
- **Connection convenience methods** with automatic reconnection support:
  - `prepare(string $sql): PDOStatement` - Prepare statement with reconnect
  - `query(string $sql): PDOStatement` - Execute raw query with reconnect
  - `execute(string $sql, array $params): int` - Execute and return affected rows
  - `fetchOne(string $sql, array $params): ?array` - Fetch single row or null
  - `fetchAll(string $sql, array $params): array` - Fetch all matching rows

### Changed
- `BulkInsert::execute()` now uses `Connection::prepare()` instead of `getPdo()->prepare()` for reconnect support

### Removed
- Unused `$maxQuerySize` property from `BulkInsert`

### Fixed
- **README**: `BulkInsert` API table now correctly documents `add(array|EntityInterface)` instead of separate `add()` + `addRow()` methods
- **README**: Removed non-existent `setBatchSize()` from BulkInsert API table (batch size is constructor parameter)
- **README**: Added missing `addMany()` and `getPendingCount()` to BulkInsert API table
- **README**: Added missing `updateColumn()` and `incrementOnDuplicate()` to BulkUpsert API table
- **README**: Added missing `findAll()` and `paginate()` to AbstractRepository API table
- **README**: Added Connection API reference section

## [1.1.1] - 2026-02-04

### Added
- `PaginatedResult::itemCount()` for the number of items on the current page, with documentation of `count()` versus `itemCount()`

### Fixed
- `paginate()` no longer mutates the QueryBuilder it is called on; the items query runs on a clone

## [1.1.0] - 2026-02-04

### Added
- **Pagination support** with `paginate()` method on QueryBuilder and AbstractRepository
  - Returns `PaginatedResult` value object implementing `Countable` and `IteratorAggregate`
  - Supports all query conditions (where, orderBy, join, etc.)
  - Helper methods: `lastPage()`, `hasMorePages()`, `hasPreviousPage()`, `isEmpty()`, `firstItem()`, `lastItem()`

## [1.0.1] - 2026-01-02

### Added
- `ConfigProvider` registers a factory for `Connection` (the default connection of the `ConnectionManager`), so repositories can inject it directly, including through `ReflectionBasedAbstractFactory`

## [1.0.0] - 2025-12-15

First public release. It contains the internal development versions 1.0.0 and 1.1.0 (both 2024-12-08) and the `or*` convenience methods.

### Added

- **Entity Pattern** with dirty tracking for efficient updates
- **Repository Pattern** with fluent query builder
- **Bulk Operations**
  - Multi-row INSERT with automatic batching
  - INSERT...ON DUPLICATE KEY UPDATE (upsert)
  - INSERT IGNORE support
- **Connection Management**
  - Master/slave routing
  - Automatic reconnection on connection loss
  - Lazy connection initialization
- **Optimistic Locking** via VersionTrait
- **Identity Map** (optional) for object identity within request
- **Deadlock Handling** with automatic retry and exponential backoff
- **Query Logging** for debugging and monitoring
- **Traits**
  - TimestampsTrait for created_at/updated_at
  - UuidTrait for UUID generation
  - VersionTrait for optimistic locking
- **Mapping Cache** for reflection caching in production
- **Laravel-style QueryBuilder API**
  - Implicit equality operator: `->where('column', $value)`
  - Array syntax: `->where(['col1' => $val1, 'col2' => $val2])`
  - Nested conditions with closures: `->where(function ($q) { ... })`
  - `whereColumn()` for column-to-column comparisons
  - `whereExists()` and `whereNotExists()` for subqueries
  - `whereIn()` with subquery closure support
  - `when()` and `unless()` for conditional building
  - `tap()` for side effects without modifying the builder
  - `orderByAsc()` and `orderByDesc()` convenience methods
  - `take()` and `skip()` aliases for `limit()` and `offset()`
  - `union()` and `unionAll()` for combining queries
  - `doesntExist()` as inverse of `exists()`
  - `clone()` and `newQuery()` for query manipulation
- Complete set of `or*` convenience methods for QueryBuilder:
  - `orWhereLike()` - OR WHERE LIKE for cleaner search queries
  - `orWhereBetween()` and `orWhereNotBetween()` - OR BETWEEN/NOT BETWEEN
  - `orWhereIn()` and `orWhereNotIn()` - OR IN/NOT IN (with subquery support)
  - `orWhereExists()` and `orWhereNotExists()` - OR EXISTS/NOT EXISTS
  - `orWhereRaw()` - OR raw WHERE clause
- **JoinClause** helper class for complex join conditions
  - `on()`, `orOn()` for column comparisons
  - `where()`, `orWhere()` for value conditions in joins
  - `whereNull()`, `whereNotNull()` for NULL checks in joins
- **Documentation**: Practical examples for all OR convenience methods in README, and a performance tip about using them for cleaner and more efficient SQL
- **Comprehensive test coverage**
  - 246 unit tests covering all features
  - Integration tests for master/slave routing
  - Trait tests for Timestamps and UUID

### Notes

- Requires PHP 8.3 or 8.4
- MySQL 8.0+ optimized
- Zero ORM overhead - direct PDO execution

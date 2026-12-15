# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [3.0.1] - 2026-12-15

### Changed

- Copyright holder in LICENSE is now MethorZ.

## [3.0.0] - 2026-12-15

Major release: MySQL 8.0.19 or newer is required, and `BulkUpsert` uses a row alias, so custom expressions that read a column unqualified fail. See [UPGRADE.md](UPGRADE.md).

### Fixed
- **Duplicate entries**: `save()`, `insert()` and the repository's `execute()` raised a plain `QueryException` for MySQL error 1062 (a dead `catch` in `insert()` never ran). They now throw `DuplicateEntryException` (also for 1569 and 1586) and `DeadlockException` for deadlocks. `fetchOne()` and `fetchAll()` map the same way, so a deadlock in a read is retried like any other. The original `PDOException` is kept as `getPrevious()` (also from `QueryException::executionFailed()`).
- **`transaction()`**: the rollback is skipped when the transaction already ended (for example through DDL that MySQL commits implicitly), and a failing rollback never replaces the callback's exception: the original exception is always rethrown. A nested call (a `transaction()` inside an open transaction) throws `DatabaseException` before anything is sent instead of failing in PDO or committing the outer work early; the open transaction stays untouched.
- **`QueryBuilder::count()` with `groupBy()` or `union()`** returned the size of the first group; it now counts the rows of the grouped or combined query through a subquery. `count('col')` with `groupBy()`/`union()` throws `InvalidArgumentException`. `distinct()->count()` counts distinct rows. `paginate()` takes its total from `count()` and so counts groups; with `union()` it throws `InvalidArgumentException` instead of returning a wrong total.
- `whereIn()`/`whereNotIn()` with a string-keyed array bound the values under the array's keys and failed; they now use the values only. `whereRaw('')`/`orWhereRaw('')` and `update([])` throw `InvalidArgumentException` instead of producing invalid or unrestricted SQL.
- `BulkInsert` validates rows: a row whose column names differ from the first row's, an empty row, a list without column names and a row with more than 65535 columns throw `InvalidArgumentException` (before, columns were silently shifted or dropped). A value that cannot be JSON-encoded throws instead of being stored as `false`. A batch is flushed before it would pass MySQL's limit of 65535 placeholders per statement.
- `AbstractRepository::insert()` removed the null primary key from the INSERT only when it was set; the check could never be true and is now `array_key_exists()`.

### Changed
- **BREAKING: MySQL 8.0.19 or newer is required** (documented minimum raised from 8.0): `BulkUpsert` writes `INSERT ... VALUES ... AS swiftdb_new ON DUPLICATE KEY UPDATE col = swiftdb_new.col` instead of the `VALUES(col)` function, which MySQL deprecated in 8.0.20 and may remove. `incrementOnDuplicate()` and the list form of `onDuplicateKeyUpdate()` are unchanged for callers; **custom expressions that read a column unqualified (`'stock + VALUES(stock)'`) now fail with MySQL error 1052 (ambiguous column), because the alias has the same column names**: write `` `table`.`stock` + `swiftdb_new`.`stock` `` (`BulkUpsert::ROW_ALIAS`); `VALUES(col)` itself still runs on 8.4 with a deprecation warning. See [UPGRADE.md](UPGRADE.md).
- `QueryLogger` keeps only the newest 1000 queries in memory (constructor argument `maxQueries`, config `database.max_logged_queries`, `0` keeps none); every query still reaches the PSR-3 logger. A negative value throws `InvalidArgumentException`.
- `docker-compose` (v1) is replaced by `docker compose` (v2) in the Makefile and CONTRIBUTING.md. Documentation and CI use MySQL 8.4, as `docker-compose.yml` already did.
- `phpstan.neon`: the global `booleanAnd.alwaysFalse` and `identical.alwaysFalse` ignores are gone (the code and tests they hid are fixed), and the two remaining ignores are scoped to the one file each applies to, with the reason next to them.
- The redundant `MethorZ\SwiftDb\Tests\Integration\` entry is removed from `autoload-dev` in `composer.json` (the `Tests\` prefix already maps `tests/Integration/`).

### Added
- CI job `integration`: runs the integration and security suites against a `mysql:8.4` service on PHP 8.4.28, 8.5.13 and 8.6.0. With `CI=true`, an unreachable database fails these tests instead of skipping them (`tests/Integration/DatabaseGuard.php`); locally they still skip. Action SHAs and `permissions: contents: read` are unchanged.

### Documentation
- README: new "Raw SQL sinks" section lists every method that inserts SQL verbatim (`selectRaw()`, `whereRaw()`/`orWhereRaw()`, `orderByRaw()`, `groupByRaw()`, `BulkUpsert::updateColumn()` and the string-keyed values of `BulkUpsert::onDuplicateKeyUpdate()`) and states that none may receive untrusted input.
- README documents the `transaction()` rules (rethrow, no nesting, no retry), `count()`/`paginate()` with `groupBy()` and `union()`, `BulkInsert` row validation, the exception mapping, and that `QueryException::getParams()` holds the bound values in clear text (do not log them). The PHPStan badge says level 9, as configured.

## [2.0.1] - 2026-12-14

### Security
- **Unsafe client character set from the server default**: when the DSN named no `charset` and the MySQL server's default character set was `gbk` (likewise `big5`, `cp932`, `gb18030`, `sjis`), the session ran in it and `ConnectionConfig` accepted it, so a crafted identifier such as an `orderBy()` column could close its backtick quoting early and append SQL. Every MySQL connection (including reconnects and read replicas) now reads the session's `@@character_set_client` when it opens and throws `ConnectionException` for these character sets, whatever set them (DSN, server default, `init_connect`).
- A statement run through SwiftDb or its PDO that switches the client character set to one of them is undone and refused with `ConnectionException`. Which statements are checked is decided by statement type, so unknown spellings are checked too: every `SET` and `EXECUTE`, statements that do not start with a known harmless keyword, executable comments anywhere and strings that are, in any SQL mode, several statements. If the previous character set cannot be restored, the session is retired: the `Connection` opens a new one, an open transaction counts as lost, and the old PDO and its statements refuse further statements. With your own `PDO::ATTR_STATEMENT_CLASS` or `PDO::ATTR_PERSISTENT`, a prepared statement is checked before the next statement instead of when it executes.

### Changed
- One extra query per MySQL connect, and one after each checked statement (see above). Ordinary `SELECT`, `INSERT`, `UPDATE`, `DELETE` and the other known statement types trigger none, so `lastInsertId()`, `ROW_COUNT()` and `FOUND_ROWS()` stay intact after them; after a statement checked at once they describe the check query. An ordinary statement that is one statement in one SQL mode and several in another (a backslash before a quote and a `;` after it, as `PDO::quote("it's; x")` writes) is checked before the next statement instead: its `lastInsertId()` stays intact, but `ROW_COUNT()`, `FOUND_ROWS()` and `SHOW WARNINGS` in the next statement describe the check query. See [UPGRADE.md](UPGRADE.md).
- A check that cannot read the character set right after a statement does not report that statement as failed; it is repeated before the next statement.

### Documentation
- README, UPGRADE.md, SECURITY.md and the `Grammar` docblock now state that `BulkUpsert::onDuplicateKeyUpdate()` inserts the values of string keys as raw SQL (never pass request data there); its behaviour is unchanged.
- SECURITY.md lists what stays the caller's responsibility for the client character set.

## [2.0.0] - 2026-12-14

### Security
- **SQL injection through identifiers and keywords**: sort directions, comparison operators, column names (including those with spaces or parentheses), `count()` columns, table names and join types were interpolated into SQL unchecked in `QueryBuilder` and `JoinClause`, and column and table names were not escaped in `BulkInsert`, `BulkUpsert` and `AbstractRepository`. Identifiers are now validated (`name`, `table.column`, `schema.table.column`, `*`, `table.*`, `name AS alias`) and backtick-quoted with embedded backticks doubled; operators, directions and join types are checked against allowlists. Anything else throws `InvalidArgumentException` before a statement is built. See [UPGRADE.md](UPGRADE.md).
- `QueryLogger` no longer records bound parameters by default: they are replaced by `[REDACTED]` in `getQueries()` and in the PSR-3 log context. Opt in with `new QueryLogger($logger, logParameters: true)` or the `database.log_query_parameters` setting (`true` only).
- **Conditions dropped silently**: `where()`/`orWhere()` skipped condition-array entries they could not use, including a numeric column key such as `'5'` (PHP turns it into the integer `5`), and nested closures that added no condition, so `update()`/`delete()` could affect every row. Such input now throws `InvalidArgumentException`, as does an empty condition array. `update()` and `delete()` refuse an empty `whereNotIn()`/`orWhereNotIn()` list (it matches every row); an empty `whereIn()` still matches nothing.
- **Writes ignored builder clauses**: `update()` and `delete()` dropped `join()`, `limit()`, `offset()`, `orderBy()`, `groupBy()`, `union()`, `distinct()` and `select()`, so `join(...)->delete()` or `limit(1000)->delete()` affected every row matching the WHERE alone. They now throw `InvalidArgumentException` when any of these is set.
- **Subqueries widening writes**: the empty-`NOT IN` refusal now follows `whereIn()`/`whereExists()` subqueries, and `update()`/`delete()` also refuse a `whereNotIn()`/`whereNotExists()` subquery that returns no row by construction (an empty `whereIn()` list or `limit(0)` inside), since such an exclusion matches every row.
- **Subqueries without conditions**: in `update()`/`delete()`, a `whereExists()` or `whereIn()` subquery with no condition (for example because a `when()` branch did not apply), or with a `union()` branch that has none, is refused, as is an empty `whereNotIn()` inside a `union()` branch of such a subquery. An unfiltered `EXISTS` is true for every row.
- **Clauses dropped inside where() groups**: a `where(function ($q) { ... })` group compiles its conditions only, so `join()`, `limit()`, `offset()`, `orderBy()`, `groupBy()`, `union()`, `distinct()`, `select()` or another `table()` inside it were dropped silently. They now throw `InvalidArgumentException`.
- **NULL comparisons**: `where('x', '!=', null)` compiled to `` `x` = ? `` with the string `'!='` bound (likewise `'='`, `'<>'` and every other operator), matching the wrong rows. `where('x', null)`, `where('x', '=', null)` and `['x' => null]` now compile to `IS NULL`, `'!='`/`'<>'` with `null` to `IS NOT NULL`; `'<=>'` keeps the null-safe comparison, other operators with `null` and `where('x')` without a value throw. The same applies to `JoinClause::where()`/`orWhere()`.
- **Raw conditions escaping their group**: `whereRaw()`/`orWhereRaw()` SQL was inserted unparenthesized, so `where('tenant_id', 1)->whereRaw('a OR b')` produced `tenant_id = ? AND a OR b` and matched other tenants' rows. Raw conditions are now wrapped in parentheses.
- `ConnectionConfig` rejects client character sets in which a backtick can be the trail byte of a multi-byte character (`big5`, `cp932`, `gb18030`, `gbk`, `sjis`), in any DSN `charset` key (a repeated key is checked too) or in `Pdo\Mysql::ATTR_INIT_COMMAND`: identifier quoting is not safe there. Use `utf8mb4`.
- `docker-compose.yml` binds the development MySQL port to `127.0.0.1` only, so its throwaway credentials are not reachable from the network.

### Added
- `QueryBuilder::orderByRaw(string $expression)` and `QueryBuilder::groupByRaw(string $expression)` for SQL expressions in ORDER BY and GROUP BY.
- `QueryLogger` constructor parameter `bool $logParameters = false` and the `database.log_query_parameters` configuration key.

### Changed
- **Breaking**: `select()`, `addSelect()`, `where*()`, `orderBy()`, `groupBy()`, `count()`, `table()`/`from()`, joins and `JoinClause` reject SQL expressions, unknown operators, sort directions and join types with `InvalidArgumentException`. Use `selectRaw()`, `whereRaw()`, `orderByRaw()` or `groupByRaw()` for expressions.
- **Breaking**: `where()`/`orWhere()` throw for an empty condition array, malformed or numeric-keyed entries and closures without conditions; `update()`/`delete()` throw for an empty `whereNotIn()` list; `ConnectionConfig` throws for the character sets listed under Security.
- **Breaking**: `update()`/`delete()` throw when `join()`, `limit()`, `offset()`, `orderBy()`, `groupBy()`, `union()`, `distinct()` or `select()` is set, or when a subquery condition matches every row by construction (see Security).
- `whereRaw()`/`orWhereRaw()` conditions are emitted in parentheses: tests comparing SQL strings need new expectations.
- **Breaking**: `where($column, null)` (and `= null`, `['col' => null]`) means `IS NULL`, `!= null`/`<> null` means `IS NOT NULL`; before, they matched no row or next to none. A write with a value that can be `null` now affects the NULL rows, or with `!=`/`<>` every non-NULL row (see UPGRADE.md). `where($column)` without a value, other operators against `null`, a non-string operator and non-condition clauses inside a `where()` closure throw `InvalidArgumentException`. Three arguments always mean column, operator, value.
- **Breaking**: `update()`/`delete()` throw for a `whereExists()`/`whereIn()` subquery without conditions (see Security).
- `getBindings()` returns the bindings of `toSql()` in placeholder order, including joins, `selectSub()` and unions; before, it returned the WHERE bindings only, and the bindings of `selectSub()` columns and of unions and joins inside `whereIn()`/`whereExists()` subqueries were lost, failing with a parameter-count error. **Breaking**: it compiles the whole SELECT, so it throws `InvalidArgumentException` when no table is set.
- `examples/Repository/ProductRepository.php` no longer calls the non-existent `JoinClause::whereRaw()`.
- Refusal messages ask to check the input (value, list, subquery condition) before suggesting a wider alternative.
- `first()` and `count()` restore the builder's limit and columns even when the query throws.
- `composer.json` branch alias `dev-main` is now `2.0-dev`.
- Dependabot checks Composer and GitHub Actions updates weekly (`.github/dependabot.yml`).
- **Breaking**: `QueryLogger` redacts bound parameters unless explicitly enabled (see Security).
- Generated SQL quotes every identifier (`` `product`.`product_id` ``, `` `product` AS `p` ``) and writes subquery aliases as `` ) AS `alias` ``; operators and directions are normalised to upper case. Code that compares generated SQL strings must be updated; query results are unchanged.
- Development dependency floors raised: phpunit/phpunit ^13.5, phpstan/phpstan ^2.4, slevomat/coding-standard ^8.32, squizlabs/php_codesniffer ^4.0.4.
- CI uses Composer 2.11.4, pins every GitHub Action to a commit SHA and runs with a read-only token (`contents: read`).

## [1.4.0] - 2026-11-30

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

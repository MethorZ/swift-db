# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

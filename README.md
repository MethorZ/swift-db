# MethorZ SwiftDb

[![CI](https://github.com/methorz/swift-db/actions/workflows/ci.yml/badge.svg)](https://github.com/methorz/swift-db/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/methorz/swift-db/branch/main/graph/badge.svg)](https://codecov.io/gh/methorz/swift-db)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg?style=flat)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/php-~8.4.28%20%7C%7C%20~8.5.13%20%7C%7C%20~8.6.0-blue)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

High-performance MySQL database layer with bulk operations, built on PDO.

## Features

- **High Performance**: Direct PDO with no abstraction overhead
- **Bulk Operations**: Multi-row INSERT, INSERT...ON DUPLICATE KEY UPDATE
- **Entity Pattern**: Clean entity classes with dirty tracking
- **Repository Pattern**: Type-safe repositories with query builder
- **MySQL Optimized**: Designed specifically for MySQL
- **Deadlock Handling**: Automatic retry with exponential backoff
- **Connection Management**: Master/slave support, reconnection handling
- **Query Logging**: Built-in debugging and monitoring

## Installation

```bash
composer require methorz/swift-db
```

## Quick Start

### Configuration

```php
// config/autoload/database.global.php
return [
    'database' => [
        'connections' => [
            'default' => [
                // Always set charset=utf8mb4: big5, cp932, gb18030, gbk and sjis are rejected (unsafe quoting)
                'dsn' => 'mysql:host=localhost;dbname=myapp;charset=utf8mb4',
                'username' => 'root',
                'password' => '',
            ],
            'replica' => [
                'dsn' => 'mysql:host=replica;dbname=myapp;charset=utf8mb4',
                'username' => 'readonly',
                'password' => '',
            ],
        ],
        'default' => 'default',
        'read_from' => 'replica',  // Optional: route reads to replica
        'write_to' => 'default',   // Optional: route writes to master
        'cache_dir' => 'data/cache/database',  // Optional: for reflection cache
        'log_query_parameters' => false,  // Optional: QueryLogger records bound values (default: redacted)
        'max_logged_queries' => 1000,     // Optional: queries the QueryLogger keeps in memory (default: 1000, 0 = none)
    ],
];
```

### Define an Entity

```php
<?php

declare(strict_types=1);

namespace App\Domain\Entity;

use MethorZ\SwiftDb\Entity\AbstractEntity;
use MethorZ\SwiftDb\Trait\TimestampsTrait;
use MethorZ\SwiftDb\Trait\UuidTrait;
use DateTimeImmutable;

class Product extends AbstractEntity
{
    use TimestampsTrait;
    use UuidTrait;

    public ?int $id = null;
    public string $name = '';
    public float $price = 0.0;
    public int $stock = 0;

    public static function getTableName(): string
    {
        return 'product';
    }

    public function getColumnMapping(): array
    {
        return [
            'id' => 'product_id',
            'name' => 'product_name',
            'price' => 'product_price',
            'stock' => 'product_stock',
            ...$this->getTimestampMapping(),
            ...$this->getUuidMapping(),
        ];
    }
}
```

### Define a Repository

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Product;
use MethorZ\SwiftDb\Repository\AbstractRepository;

/**
 * @extends AbstractRepository<Product>
 */
class ProductRepository extends AbstractRepository
{
    public function getTableName(): string
    {
        return 'product';
    }

    public function getEntityClass(): string
    {
        return Product::class;
    }

    /**
     * Find products by category with price range
     *
     * @return array<Product>
     */
    public function findByCategory(int $categoryId, float $minPrice, float $maxPrice): array
    {
        $rows = $this->query()
            ->where('product_category_id', $categoryId)
            ->whereBetween('product_price', $minPrice, $maxPrice)
            ->orderBy('product_price', 'ASC')
            ->get();

        return array_map(fn (array $row) => $this->hydrateEntity($row), $rows);
    }
}
```

### Basic Usage

```php
// Get repository from container
$repository = $container->get(ProductRepository::class);

// Create and save
$product = $repository->create();
$product->name = 'Widget';
$product->price = 29.99;
$product->stock = 100;
$repository->save($product);

// Find
$product = $repository->find(1);
$product = $repository->findOrFail(1);  // Throws if not found

// Update
$product->price = 24.99;
$repository->save($product);  // Only updates changed fields

// Delete
$repository->delete($product);
// or
$repository->deleteById(1);

// Query builder
$products = $repository->query()
    ->where('product_price', '>', 10)
    ->whereNotNull('product_stock')
    ->orderBy('product_created', 'DESC')
    ->limit(10)
    ->get();
```

### Pagination

```php
// Simple pagination
$result = $repository->paginate(perPage: 15, page: 1);

// Access items
foreach ($result as $row) {
    echo $row['product_name'];
}

// Or use items property
$items = $result->items;

// Pagination metadata
$result->total;             // Total records
$result->perPage;           // Items per page
$result->currentPage;       // Current page number
$result->lastPage();        // Last page number
$result->hasMorePages();    // Has next page?
$result->hasPreviousPage(); // Has previous page?

// SPL interfaces
count($result);             // Returns total (Countable)
foreach ($result as $row) { // Iterates items (IteratorAggregate)
    // ...
}

// With query conditions
$result = $repository->query()
    ->where('active', true)
    ->orderBy('created_at', 'DESC')
    ->paginate(20, 2);
```

### Bulk Operations

```php
// Bulk insert - fast!
$bulk = $repository->bulkInsert();
foreach ($products as $product) {
    $bulk->add($product);
}
$bulk->flush();  // Executes in batches of 1000

// Bulk upsert (INSERT ... ON DUPLICATE KEY UPDATE)
$bulk = $repository->bulkUpsert()
    ->onDuplicateKeyUpdate(['product_price', 'product_stock'])
    ->touchUpdatedOnDuplicate('product_updated');

foreach ($products as $product) {
    $bulk->add($product);
}
$bulk->flush();

// INSERT IGNORE
$bulk = $repository->bulkInsert()->ignore();
```

### Transactions

```php
// Manual
$repository->beginTransaction();
try {
    $repository->save($product1);
    $repository->save($product2);
    $repository->commit();
} catch (\Throwable $e) {
    $repository->rollback();
    throw $e;
}

// Or use the helper
$repository->transaction(function () use ($repository, $product1, $product2) {
    $repository->save($product1);
    $repository->save($product2);
});
```

`transaction()` commits when the callback returns and rolls back when it throws. It always rethrows the callback's
own exception: a rollback that has nothing left to do (the transaction already ended, for example through DDL such
as `CREATE TABLE`, which MySQL commits implicitly) is skipped, and a rollback that fails never replaces it.

Transactions do not nest. Calling `transaction()` while a transaction is open (from `beginTransaction()` or an
outer `transaction()` callback) throws `DatabaseException` before anything is sent; the open transaction stays
untouched. Do the nested work directly in the outer callback. `transaction()` does not retry on a deadlock, because
it would repeat the callback's side effects; `save()` retries a deadlock when it runs outside a transaction.

#### Connection loss inside a transaction

The server rolls back an uncommitted transaction (and drops session state such as `GET_LOCK` locks) when its session ends. SwiftDb therefore never reconnects or repeats a statement inside a transaction, whether it was begun through `Connection`, directly on `getPdo()`, with `START TRANSACTION`, or implied by autocommit switched off:

- The statement throws `TransactionLostException` (a `ConnectionException`) and is not repeated.
- Every further statement is refused with `TransactionLostException`: on `Connection`, on the PDO returned by `getPdo()` and on statements prepared earlier, as well as `beginTransaction()` and `commit()`. A ROLLBACK (`rollback()`, `rollBack()` on the PDO, a `ROLLBACK` statement) or `acknowledgeTransactionLoss()` clears it, so nothing can autocommit on a new session.
- `rollback()` after a loss returns `true`, so the usual `catch { rollback(); throw; }` keeps the original exception.
- `isCommitOutcomeUnknown() === true` means the transaction may or may not be committed, so check the data before repeating the work. That is the case when the session ended during COMMIT or during any statement that can commit (a `COMMIT` statement, DDL and other implicitly committing statements, `CALL`, `SET`, or a failure SwiftDb could not attribute to a statement). "Nothing was committed" is only claimed when the failing statement cannot commit (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, ...).

The same applies when the server itself rolls the transaction back on a live session: a deadlock (`1213`) always does, a lock wait timeout (`1205`) does when the server runs with `innodb_rollback_on_timeout=ON`. Lock table full (`1206`) is handled the same way. The original error (`DeadlockException` from repositories, the `PDOException` everywhere else) reaches the caller unretried, further statements and `commit()` are refused until a ROLLBACK, and that ROLLBACK keeps the live session. Deadlock retries therefore belong around the whole unit of work:

```php
// Retried as a whole: the retry starts outside the transaction
$this->executeWithDeadlockRetry(fn () => $this->transaction(function () { /* ... */ }));
```

Outside a transaction, clear reads still reconnect and retry. Any other statement (writes through `execute()`, `query()` or the fetch methods, bulk batches, lock functions) is only resent when SwiftDb knows it never ran (its prepare lost the connection); a statement whose reply was lost is reported, not repeated.

Known limits:

- Statements prepared on the PDO are guarded through its statement class. If your configuration sets its own `PDO::ATTR_STATEMENT_CLASS` or uses `PDO::ATTR_PERSISTENT` (PDO refuses a statement class on persistent connections), statements executed outside SwiftDb are not checked as they fail; wrap them in `executeWithoutReconnect()`.
- Outside a transaction, `query()`, `fetchOne()` and `fetchAll()` repeat a statement after a lost reply only when it clearly only reads (`SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN`, `TABLE`, `VALUES`, without `INTO`, `ANALYZE` or `GET_LOCK`/`RELEASE_LOCK`/`RELEASE_ALL_LOCKS`), or when it never ran because its prepare failed. Anything else is sent once. A stored function called from a `SELECT` that writes cannot be detected; send such statements through `execute()`.
- `BulkInsert` writes pending rows on destruction only in the transaction they were added in, and never throws there; call `flush()` explicitly.
- Outside a transaction, MySQL 8.0.24+ closes idle sessions with error `4031` ("disconnected by the server because of inactivity", see `wait_timeout`). This error is not a reconnect trigger: the statement throws instead of reconnecting. Inside a transaction it counts as a lost transaction.

Code that relies on session state can detect a replaced session with the session generation:

```php
$connection->fetchOne('SELECT GET_LOCK(?, 10) AS acquired', [$name]);
$lockSession = $connection->getSessionGeneration();

// ... work ...

if ($connection->getSessionGeneration() !== $lockSession) {
    throw new RuntimeException('The lock was lost with its session');
}
$connection->commit();
```

### Optimistic Locking

```php
use MethorZ\SwiftDb\Trait\VersionTrait;

class Product extends AbstractEntity
{
    use VersionTrait;

    // ...

    public function getColumnMapping(): array
    {
        return [
            // ...
            ...$this->getVersionMapping(),
        ];
    }
}

// Now updates will check the version
try {
    $repository->save($product);
} catch (OptimisticLockException $e) {
    // Entity was modified by another process
}
```

## Performance Tips

1. **Use bulk operations** for multiple inserts/updates
2. **Use dirty tracking** - only changed fields are updated
3. **Batch your queries** - use `findMany()` instead of multiple `find()` calls
4. **Use the query builder** for complex queries instead of multiple simple queries
5. **Enable the mapping cache** in production for faster hydration
6. **Use convenience methods** - `whereBetween()` generates more efficient SQL than two separate `where()` calls, and `orWhereLike()` is clearer than `orWhere('col', 'LIKE', '?')`

## Development

### Quick Start

```bash
# Install dependencies
composer install

# Run unit tests
make test-unit
# or
vendor/bin/phpunit --testsuite=unit

# Run integration tests (requires Docker)
make test-integration

# Run all quality checks
make quality
```

### Docker Setup

The package includes a Docker setup for running integration tests with a real MySQL database.

```bash
# Start the database container
make start

# Run integration tests
make test-integration

# Stop containers
make stop

# View logs
make logs

# Access MySQL shell
make db-shell
```

The Makefile uses Docker Compose v2 (`docker compose`). The database credentials in `docker-compose.yml` are
throwaway test credentials, and the port is published on `127.0.0.1` only.

Without a database the integration suite skips locally. With `CI=true` in the environment it fails instead, so a
pipeline can never pass without having run it. The GitHub Actions workflow runs it against a `mysql:8.4` service.
Two cases in `DeadlockIntegrationTest` skip by design: each needs the opposite value of the server setting
`innodb_rollback_on_timeout`, so one of the two always skips.

### Test Structure

```
tests/
├── Unit tests (default, no database required)
│   ├── Entity/
│   ├── Query/
│   ├── Bulk/
│   ├── Connection/
│   ├── Cache/
│   └── Exception/
└── Integration/  (requires Docker database)
    ├── Repository/
    ├── Bulk/
    └── Query/
```

### Makefile Commands

| Command | Description |
|---------|-------------|
| `make start` | Start Docker containers |
| `make stop` | Stop Docker containers |
| `make test` | Run all tests |
| `make test-unit` | Run unit tests only |
| `make test-integration` | Run integration tests |
| `make quality` | Run CS fix, CS check, and PHPStan |
| `make cs-check` | Check code style |
| `make cs-fix` | Fix code style |
| `make analyze` | Run PHPStan |
| `make shell` | Open PHP shell |
| `make db-shell` | Open MySQL shell |

## API Reference

### AbstractEntity

Base class for all entities.

| Method | Description |
|--------|-------------|
| `getId(): mixed` | Get primary key value |
| `setId(mixed $id): void` | Set primary key value |
| `hydrate(array $data): void` | Populate entity from database row |
| `extract(): array` | Extract entity data for persistence |
| `isDirty(): bool` | Check if entity has unsaved changes |
| `getDirtyFields(): array` | Get only changed fields |
| `markPersisted(): void` | Mark entity as saved |
| `getColumnMapping(): array` | Define property-to-column mapping |
| `getPrimaryKeyColumn(): string` | Get primary key column name |

### AbstractRepository

Base class for all repositories.

| Method | Description |
|--------|-------------|
| `find(mixed $id): ?T` | Find by primary key |
| `findOrFail(mixed $id): T` | Find or throw exception |
| `findMany(array $ids): array` | Find multiple by IDs |
| `findAll(): array` | Find all records |
| `save(EntityInterface $entity): void` | Insert or update entity |
| `delete(EntityInterface $entity): bool` | Delete entity |
| `deleteById(mixed $id): bool` | Delete by primary key |
| `create(): T` | Create new entity instance |
| `count(): int` | Count all records |
| `query(): QueryBuilder` | Create query builder |
| `paginate(int $perPage, int $page): PaginatedResult` | Paginate all records |
| `bulkInsert(int $batchSize): BulkInsert` | Create bulk insert operation |
| `bulkUpsert(int $batchSize): BulkUpsert` | Create bulk upsert operation |
| `beginTransaction(): void` | Start transaction |
| `commit(): void` | Commit transaction |
| `rollback(): void` | Rollback transaction |
| `transaction(callable $callback): mixed` | Execute in transaction |

### QueryBuilder

Fluent query builder for MySQL with Laravel-style syntax.

#### Identifier safety

Every argument that names a table, column or alias, every operator, every sort direction and every join type is
validated and quoted; it can never change the structure of the statement.

- Identifiers: `name`, `table.column`, `schema.table.column`, `*` and `table.*` (where a column list allows it),
  and aliases written as `name AS alias` or `name alias` in `select()`, `table()` and joins. Names may already be
  backtick-quoted. Everything else (functions, parentheses, quotes, comments, semicolons) throws
  `InvalidArgumentException`.
- Operators: `=`, `<`, `>`, `<=`, `>=`, `<>`, `!=`, `<=>`, `LIKE`, `NOT LIKE`, `REGEXP`, `NOT REGEXP`, `RLIKE`,
  `NOT RLIKE` (case-insensitive). Directions: `ASC`, `DESC`. Join types: `INNER`, `LEFT`, `RIGHT`.
- Nothing is dropped silently: an empty condition array, a malformed or numeric-keyed entry (`['5' => 'x']`
  becomes the integer key `5` in PHP) and a `where()` closure without conditions throw. `update()`/`delete()`
  refuse an empty `whereNotIn()` list, which would match every row, and the same in subqueries (an empty
  `whereIn()` inside a `whereNotIn()`/`whereNotExists()` subquery excludes nothing).
- `update()`/`delete()` throw when `join()`, `limit()`, `offset()`, `orderBy()`, `groupBy()`, `union()`,
  `distinct()` or `select()` is set: the statements cannot carry these clauses, and ignoring them would change which
  rows are written. Select the keys first and write with `whereIn()`.
- `whereRaw()`/`orWhereRaw()` conditions are wrapped in parentheses, so an `OR` inside them stays inside.
- A `where()` closure holds conditions only: a join, limit, order, grouping, union, select or table inside it
  throws. In `update()`/`delete()`, a `whereExists()`/`whereIn()` subquery without conditions throws.
- Connections must use an ASCII-safe character set such as `utf8mb4`: `big5`, `cp932`, `gb18030`, `gbk` and
  `sjis` are rejected, because a backtick can be part of a multi-byte character there. SwiftDb checks the
  character set the session really runs with when it connects, so a server default or `init_connect` is caught
  too. After every `SET`, `EXECUTE`, multi-statement string or statement type it does not know, it checks again,
  and undoes and refuses a switch to one of them (`ConnectionException`). With your own `PDO::ATTR_STATEMENT_CLASS`
  or `PDO::ATTR_PERSISTENT`, a prepared statement is checked before the next statement instead of when it
  executes (see [SECURITY.md](SECURITY.md)).
- SQL expressions go through the raw SQL sinks described [below](#raw-sql-sinks).
- `whereIn()`/`whereNotIn()` take the values of an array and ignore its keys; `whereRaw('')`/`orWhereRaw('')` and
  `update([])` throw `InvalidArgumentException` instead of building a broken or unrestricted statement.

See [UPGRADE.md](UPGRADE.md) for migrating code that passed expressions to the identifier methods.

#### Raw SQL sinks

These methods insert SQL verbatim. **They must never receive untrusted input** (request data, user names, anything
not written by the developer): the identifier checks above do not apply to them. Bind values with `?` instead.

| Sink | Takes raw SQL |
|------|---------------|
| `QueryBuilder::selectRaw()` | The select expression |
| `QueryBuilder::whereRaw()` / `orWhereRaw()` | The condition (bind values with `?`) |
| `QueryBuilder::orderByRaw()` | The ORDER BY expression |
| `QueryBuilder::groupByRaw()` | The GROUP BY expression |
| `BulkUpsert::updateColumn()` | The update expression |
| `BulkUpsert::onDuplicateKeyUpdate()` | The values of entries with string keys (`['stock' => '...']`); only the list form (`['price', 'stock']`) quotes its entries as column names |

`BulkUpsert::incrementOnDuplicate()` and `touchUpdatedOnDuplicate()` quote the column name and build their own
expression, so they are not sinks.

#### Basic Methods

| Method | Description |
|--------|-------------|
| `table(string $table): self` | Set table name |
| `from(string $table): self` | Alias for table() |
| `select(array\|string $columns): self` | Set columns to select |
| `addSelect(string ...$columns): self` | Add columns |
| `selectSub(Closure $callback, string $as): self` | Add subquery column |
| `selectRaw(string $expression): self` | Add raw select (SQL verbatim, never user input) |
| `distinct(): self` | Select distinct rows |

#### WHERE Clauses (Laravel-style)

| Method | Description |
|--------|-------------|
| `where($column, $value)` | Implicit '=' operator (`null` gives IS NULL) |
| `where($column, $operator, $value)` | Explicit operator (`=`/`!=`/`<>` with `null` give IS NULL/IS NOT NULL) |
| `where(['col' => $val, ...])` | Array of conditions |
| `where(Closure $callback)` | Nested conditions |
| `orWhere(...)` | OR variant of where() |
| `whereColumn($first, $second)` | Compare two columns |
| `orWhereColumn(...)` | OR variant of whereColumn() |
| `whereIn($column, $values\|Closure)` | IN clause or subquery |
| `orWhereIn($column, $values\|Closure)` | OR WHERE IN |
| `whereNotIn($column, $values\|Closure)` | NOT IN clause |
| `orWhereNotIn($column, $values\|Closure)` | OR WHERE NOT IN |
| `whereNull($column)` | IS NULL |
| `orWhereNull($column)` | OR WHERE IS NULL |
| `whereNotNull($column)` | IS NOT NULL |
| `orWhereNotNull($column)` | OR WHERE IS NOT NULL |
| `whereBetween($column, $min, $max)` | BETWEEN |
| `orWhereBetween($column, $min, $max)` | OR WHERE BETWEEN |
| `whereNotBetween($column, $min, $max)` | NOT BETWEEN |
| `orWhereNotBetween($column, $min, $max)` | OR WHERE NOT BETWEEN |
| `whereLike($column, $pattern)` | LIKE pattern |
| `orWhereLike($column, $pattern)` | OR WHERE LIKE |
| `whereExists(Closure $callback)` | EXISTS subquery |
| `orWhereExists(Closure $callback)` | OR WHERE EXISTS |
| `whereNotExists(Closure $callback)` | NOT EXISTS |
| `orWhereNotExists(Closure $callback)` | OR WHERE NOT EXISTS |
| `whereRaw($sql, $bindings)` | Raw WHERE clause |
| `orWhereRaw($sql, $bindings)` | OR raw WHERE clause |

#### JOINs (with closure support)

| Method | Description |
|--------|-------------|
| `join($table, $first, $second)` | INNER JOIN (implicit '=') |
| `join($table, $first, $op, $second)` | INNER JOIN with operator |
| `join($table, Closure $callback)` | Complex join conditions |
| `leftJoin(...)` | LEFT JOIN variants |
| `rightJoin(...)` | RIGHT JOIN variants |

#### Ordering & Grouping

| Method | Description |
|--------|-------------|
| `orderBy($column, $direction)` | ORDER BY |
| `orderBy(['col' => 'dir', ...])` | Multiple columns |
| `orderByAsc($column)` | ORDER BY ASC |
| `orderByDesc($column)` | ORDER BY DESC |
| `orderByRaw(string $expression)` | ORDER BY raw SQL (verbatim, never user input) |
| `groupBy($columns)` | GROUP BY |
| `groupByRaw(string $expression)` | GROUP BY raw SQL (verbatim, never user input) |
| `limit($n)` / `take($n)` | Set LIMIT |
| `offset($n)` / `skip($n)` | Set OFFSET |

#### Unions

| Method | Description |
|--------|-------------|
| `union(QueryBuilder $query)` | UNION |
| `unionAll(QueryBuilder $query)` | UNION ALL |

#### Conditional Building

| Method | Description |
|--------|-------------|
| `when($condition, Closure $callback, ?Closure $default)` | Apply if truthy |
| `unless($condition, Closure $callback)` | Apply if falsy |
| `tap(Closure $callback)` | Execute side effect |

#### Execution

| Method | Description |
|--------|-------------|
| `get(): array` | Get all rows |
| `first(): ?array` | Get first row |
| `count(): int` | COUNT query. With `groupBy()` or `union()` it counts the grouped rows (the number of groups) through a subquery; a column other than `*` throws there |
| `exists(): bool` | Check existence |
| `doesntExist(): bool` | Check non-existence |
| `update(array $values): int` | UPDATE query (WHERE only: throws if joins, limit, order etc. are set) |
| `delete(): int` | DELETE query (WHERE only: throws if joins, limit, order etc. are set) |
| `insert(array $values): bool` | INSERT query |
| `toSql(): string` | Get SQL string |
| `getBindings(): array` | Bindings of `toSql()` in placeholder order |
| `paginate(int $perPage, int $page): PaginatedResult` | Paginate results (total from `count()`, so `groupBy()` counts groups); throws `InvalidArgumentException` with `union()` |

#### Query Builder Examples

```php
// Implicit equals (Laravel-style)
$rows = $this->query()
    ->where('product_active', true)
    ->where('product_category_id', $categoryId)
    ->get();

// Array syntax
$rows = $this->query()
    ->where([
        'product_active' => true,
        'product_status' => 'published',
    ])
    ->get();

// Nested conditions (AND with OR inside)
// WHERE active = 1 AND (price < 10 OR featured = 1)
$rows = $this->query()
    ->where('product_active', true)
    ->where(function ($q) {
        $q->where('product_price', '<', 10)
          ->orWhere('product_featured', true);
    })
    ->get();

// Conditional building
$rows = $this->query()
    ->where('product_active', true)
    ->when($categoryId, fn($q, $id) => $q->where('product_category_id', $id))
    ->when($minPrice, fn($q, $min) => $q->where('product_price', '>=', $min))
    ->get();

// Join with conditions
$rows = $this->query()
    ->leftJoin('discount', function ($join) use ($today) {
        $join->on('product.product_id', 'discount.discount_product_id')
             ->where('discount.discount_active', true)
             ->where('discount.discount_start', '<=', $today);
    })
    ->get();

// Subquery in whereIn
$rows = $this->query()
    ->whereIn('product_category_id', function ($sub) {
        $sub->table('category')
            ->select('category_id')
            ->where('category_active', true);
    })
    ->get();

// EXISTS subquery
$rows = $this->query()
    ->whereExists(function ($sub) {
        $sub->table('inventory')
            ->select('1')
            ->whereColumn('inventory.product_id', 'product.product_id')
            ->where('inventory.quantity', '>', 0);
    })
    ->get();

// OR convenience methods - Multi-field search
// WHERE active = 1 AND (name LIKE ? OR sku LIKE ?)
$rows = $this->query()
    ->where('product_active', true)
    ->where(function ($q) use ($searchTerm) {
        $q->whereLike('product_name', "%{$searchTerm}%")
          ->orWhereLike('product_sku', "%{$searchTerm}%");
    })
    ->get();

// OR BETWEEN - Price range or high stock
// WHERE (price BETWEEN 10 AND 50) OR (stock BETWEEN 100 AND 500)
$rows = $this->query()
    ->whereBetween('product_price', 10.0, 50.0)
    ->orWhereBetween('product_stock', 100, 500)
    ->get();

// OR NOT BETWEEN - Exclude middle range
// WHERE price NOT BETWEEN 50 AND 100 OR stock NOT BETWEEN 10 AND 50
$rows = $this->query()
    ->whereNotBetween('product_price', 50.0, 100.0)
    ->orWhereNotBetween('product_stock', 10, 50)
    ->get();

// OR IN - Multiple category sets
// WHERE category_id IN (1, 2) OR status IN ('active', 'featured')
$rows = $this->query()
    ->whereIn('product_category_id', [1, 2])
    ->orWhereIn('product_status', ['active', 'featured'])
    ->get();

// OR NOT IN - Exclude multiple sets
// WHERE status NOT IN ('deleted', 'archived') OR category_id NOT IN (5, 6)
$rows = $this->query()
    ->whereNotIn('product_status', ['deleted', 'archived'])
    ->orWhereNotIn('product_category_id', [5, 6])
    ->get();

// OR IN with subquery - Active categories OR featured tags
$rows = $this->query()
    ->whereIn('product_category_id', function ($sub) {
        $sub->table('category')->select('category_id')->where('category_active', true);
    })
    ->orWhereIn('product_tag_id', function ($sub) {
        $sub->table('tag')->select('tag_id')->where('tag_featured', true);
    })
    ->get();

// OR EXISTS - Has inventory OR has pre-orders
$rows = $this->query()
    ->whereExists(function ($sub) {
        $sub->table('inventory')
            ->select('1')
            ->whereColumn('inventory.product_id', 'product.product_id')
            ->where('inventory.quantity', '>', 0);
    })
    ->orWhereExists(function ($sub) {
        $sub->table('pre_order')
            ->select('1')
            ->whereColumn('pre_order.product_id', 'product.product_id');
    })
    ->get();

// OR NOT EXISTS - No reviews OR no ratings
$rows = $this->query()
    ->whereNotExists(function ($sub) {
        $sub->table('review')->select('1')->whereColumn('review.product_id', 'product.product_id');
    })
    ->orWhereNotExists(function ($sub) {
        $sub->table('rating')->select('1')->whereColumn('rating.product_id', 'product.product_id');
    })
    ->get();

// OR RAW - Complex business logic
// WHERE ((price - cost) / price > ?) OR (price * ? < cost): each raw condition is parenthesized
$rows = $this->query()
    ->whereRaw('(product_price - product_cost) / product_price > ?', [0.2])
    ->orWhereRaw('product_price * ? < product_cost', [0.8])
    ->get();
```

### PaginatedResult

Paginated result set implementing `Countable` and `IteratorAggregate`.

| Property/Method | Description |
|-----------------|-------------|
| `$items` | Array of result rows |
| `$total` | Total record count |
| `$perPage` | Items per page |
| `$currentPage` | Current page number |
| `lastPage(): int` | Calculate last page number |
| `hasMorePages(): bool` | Check if more pages exist |
| `hasPreviousPage(): bool` | Check if previous page exists |
| `isEmpty(): bool` | Check if result is empty |
| `isNotEmpty(): bool` | Check if result has items |
| `firstItem(): ?int` | Get first item index (1-based) |
| `lastItem(): ?int` | Get last item index (1-based) |

### Connection

Database connection wrapper with lazy initialization and automatic reconnection outside transactions (see [Connection loss inside a transaction](#connection-loss-inside-a-transaction)).

| Method | Description |
|--------|-------------|
| `getPdo(): PDO` | Get underlying PDO (lazy-init) |
| `prepare(string $sql): PDOStatement` | Prepare statement with reconnect |
| `query(string $sql): PDOStatement` | Execute raw query with reconnect |
| `execute(string $sql, array $params): int` | Execute and return affected rows |
| `fetchOne(string $sql, array $params): ?array` | Fetch single row or null |
| `fetchAll(string $sql, array $params): array` | Fetch all matching rows |
| `beginTransaction(): bool` | Start transaction |
| `commit(): bool` | Commit transaction |
| `rollback(): bool` | Rollback transaction |
| `inTransaction(): bool` | Check if in transaction |
| `lastInsertId(?string $name): string\|false` | Get last insert ID |
| `executeWithReconnect(callable $op): mixed` | Run operation with auto-reconnect (never inside a transaction) |
| `executeWithoutReconnect(callable $op): mixed` | Run operation without reconnect, with transaction-loss detection |
| `getSessionGeneration(): int` | Changes when a session opens and as soon as it is seen to end |
| `getTransactionSerial(): int` | Changes at every transaction boundary SwiftDb sees |
| `isTransactionLost(): bool` | Check whether a lost transaction awaits `rollback()` |
| `acknowledgeTransactionLoss(): void` | Accept a transaction loss without `rollback()` |
| `isConnected(): bool` | Check if connected |
| `connect(): void` | Establish connection |
| `disconnect(): void` | Close connection |
| `reconnect(): void` | Disconnect and reconnect |

### BulkInsert

High-performance multi-row INSERT.

| Method | Description |
|--------|-------------|
| `add(array\|EntityInterface $row): self` | Add row or entity to batch |
| `addMany(array $rows): self` | Add multiple rows |
| `flush(): int` | Execute and return affected rows |
| `ignore(bool $ignore = true): self` | Use INSERT IGNORE |
| `getTotalAffected(): int` | Get total rows affected |
| `getPendingCount(): int` | Get pending (unflushed) row count |

Batch size is set via the constructor (default: 1000). Auto-flushes when batch is full, or earlier when the
statement would pass MySQL's limit of 65535 placeholders per statement (a row of 70 columns flushes every 936 rows).

Rows are validated when added: every row must have the same column names as the first row (`InvalidArgumentException`
names the missing and unexpected columns), an empty row, a list without column names and a row with more than 65535
columns are refused, and a value that cannot be encoded as JSON throws instead of being stored as `false`.

### BulkUpsert

INSERT ... ON DUPLICATE KEY UPDATE (extends BulkInsert).

The statement uses a row alias (MySQL 8.0.19+) instead of the function `VALUES(col)`, which MySQL deprecated in
8.0.20: `INSERT ... VALUES ... AS swiftdb_new ON DUPLICATE KEY UPDATE col = swiftdb_new.col`. Custom expressions refer
to the new row as `BulkUpsert::ROW_ALIAS` (for example `` `swiftdb_new`.`stock` ``). Where an expression reads the current value of a column that is also inserted, qualify it with the table name (`` `product`.`stock` + `swiftdb_new`.`stock` ``): unqualified it is ambiguous and MySQL refuses the statement. See [Raw SQL sinks](#raw-sql-sinks).

| Method | Description |
|--------|-------------|
| `onDuplicateKeyUpdate(array $columns): self` | Set columns to update; `[col => expr]` values are raw SQL, never request data |
| `updateColumn(string $col, string $expr): self` | Custom update expression (raw SQL, never user input) |
| `incrementOnDuplicate(string $column): self` | Increment column on duplicate |
| `touchUpdatedOnDuplicate(string $col): self` | Update timestamp on duplicate |
| *(inherits all BulkInsert methods)* | |

### IdentityMap (Optional)

Caches loaded entities to prevent duplicate instances.

| Method | Description |
|--------|-------------|
| `get(string $class, int\|string $id): ?T` | Get cached entity |
| `set(string $class, int\|string $id, EntityInterface $entity): void` | Cache entity |
| `has(string $class, int\|string $id): bool` | Check if cached |
| `remove(string $class, int\|string $id): void` | Remove from cache |
| `clear(?string $class): void` | Clear cache (all or by class) |
| `getStats(): array` | Get hit/miss statistics |

### JoinClause

Helper class for building complex JOIN conditions (used with closure joins).

| Method | Description |
|--------|-------------|
| `on($first, $second)` | Add ON condition (column = column) |
| `on($first, $operator, $second)` | Add ON condition with operator |
| `orOn($first, $second)` | Add OR ON condition |
| `where($column, $value)` | Add WHERE condition (column = value) |
| `where($column, $operator, $value)` | Add WHERE condition with operator |
| `orWhere(...)` | Add OR WHERE condition |
| `whereNull($column)` | Add WHERE IS NULL |
| `whereNotNull($column)` | Add WHERE IS NOT NULL |

**Example:**

```php
$this->query()
    ->leftJoin('discount', function (JoinClause $join) use ($today) {
        $join->on('product.product_id', 'discount.product_id')
             ->where('discount.active', true)
             ->where('discount.start_date', '<=', $today)
             ->whereNull('discount.deleted_at');
    })
    ->get();
```

### QueryLogger

Debug and monitor query execution.

| Method | Description |
|--------|-------------|
| `enable(): void` | Enable logging |
| `disable(): void` | Disable logging |
| `isEnabled(): bool` | Check if enabled |
| `log(string $sql, array $params, float $duration): void` | Log a query |
| `getQueries(): array` | Get all logged queries |
| `getQueryCount(): int` | Get total query count |
| `getTotalTime(): float` | Get total execution time (seconds) |
| `getSlowestQuery(): ?array` | Get the slowest query |
| `getSlowQueries(float $threshold): array` | Get queries slower than threshold |
| `getSummary(): array` | Get statistics summary |
| `clear(): void` | Clear logged queries |

The queries kept in memory are capped at the newest `$maxQueries` (default `QueryLogger::DEFAULT_MAX_QUERIES`, 1000;
`0` keeps none): a long-running worker does not grow without bound. Every query still reaches the PSR-3 logger.

**Example:**

```php
use MethorZ\SwiftDb\Query\QueryLogger;

// Create with PSR-3 logger (optional)
$logger = new QueryLogger($psrLogger);

// Bound parameters are recorded as '[REDACTED]' by default (passwords, tokens, personal data).
// Opt in explicitly, for example in a development environment:
$debugLogger = new QueryLogger($psrLogger, logParameters: true);
// With ConfigProvider: 'database' => ['log_query_parameters' => true]

// Keep only the newest 200 queries in memory (ConfigProvider: 'database' => ['max_logged_queries' => 200])
$boundedLogger = new QueryLogger($psrLogger, maxQueries: 200);

// Pass to repository/query builder
$repository = new ProductRepository($connection, $logger);

// After some operations...
$summary = $logger->getSummary();
// ['count' => 5, 'total_time_ms' => 12.5, 'avg_time_ms' => 2.5, 'slowest_ms' => 5.2]

// Find slow queries (> 100ms)
$slowQueries = $logger->getSlowQueries(0.1);

// Clear for next request
$logger->clear();
```

### MappingCache

OPcache-friendly cache for entity column mappings (production optimization).

| Method | Description |
|--------|-------------|
| `getMapping(string $entityClass): array` | Get cached mapping for entity class |
| `clear(): void` | Clear all cached mappings |
| `clearFor(string $entityClass): void` | Clear mapping for specific class |

**Example:**

```php
use MethorZ\SwiftDb\Cache\MappingCache;

// Configure with cache directory
$cache = new MappingCache('data/cache/database');

// First call: builds mapping via reflection, stores as PHP file
$mapping = $cache->getMapping(Product::class);

// Subsequent calls: loads from OPcache (fast!)
$mapping = $cache->getMapping(Product::class);

// Clear cache after entity changes (e.g., in deployment)
$cache->clear();
```

### Traits

| Trait | Properties | Description |
|-------|------------|-------------|
| `TimestampsTrait` | `createdAt`, `updatedAt` | Auto-managed timestamps |
| `UuidTrait` | `uuid` | UUID v7 generation |
| `VersionTrait` | `version` | Optimistic locking |

### Exceptions

| Exception | HTTP Code | Description |
|-----------|-----------|-------------|
| `DatabaseException` | 500 | Base exception |
| `ConnectionException` | 500 | Connection failures |
| `QueryException` | 500 | Query execution errors; `getParams()` holds the raw bound values (see below) |
| `EntityException` | 500 | Entity-related errors |
| `DeadlockException` | 500 | MySQL deadlock detected |
| `DuplicateEntryException` | 409 | Unique constraint violation (MySQL error 1062; also 1569 and 1586) |
| `OptimisticLockException` | 409 | Version mismatch |

`DuplicateEntryException` and `DeadlockException` are subclasses of `QueryException`. The repository maps MySQL errors
in `save()`, `insert()`, `execute()`, `fetchOne()` and `fetchAll()` to the most specific exception and keeps the
original `PDOException` as `getPrevious()`.

`QueryException::getParams()` returns the bound values as they were sent, in clear text. Do not write them to logs or
error responses; `QueryLogger` redacts them by default and records them only with `log_query_parameters`.

## Requirements

- PHP 8.4 (>= 8.4.28), PHP 8.5 (>= 8.5.13) or PHP 8.6
- PDO with MySQL driver
- MySQL 8.0.19+ (the upsert row alias syntax needs it). MySQL 8.0 reached end of life in April 2026: use 8.4 LTS
- Docker (for integration tests)

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for development guidelines.

## License

MIT


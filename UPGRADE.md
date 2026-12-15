# Upgrade Guide

## 2.x to 3.0.0: MySQL 8.0.19 and the BulkUpsert row alias

**MySQL 8.0.19 or newer is required** (the documented minimum was 8.0). `BulkUpsert` writes
`INSERT ... VALUES ... AS swiftdb_new ON DUPLICATE KEY UPDATE col = swiftdb_new.col` instead of the `VALUES(col)`
function, which MySQL deprecated in 8.0.20 and may remove. `incrementOnDuplicate()` and the list form of
`onDuplicateKeyUpdate()` are unchanged for callers.

**Custom expressions that read a column unqualified (`'stock + VALUES(stock)'`) now fail with MySQL error 1052
(column ambiguous), because the alias has the same column names.** Qualify the current value with the table name and
take the new one from the alias (`BulkUpsert::ROW_ALIAS`):

```php
// 2.x
['stock' => 'stock + VALUES(stock)']

// 3.0
['stock' => '`product`.`stock` + `swiftdb_new`.`stock`']
```

`VALUES(col)` itself still runs on MySQL 8.4, with a deprecation warning.

**What to do:**

- Run MySQL 8.0.19 or newer (MySQL 8.0 reached end of life in April 2026: use 8.4 LTS).
- Qualify the columns in every string-keyed `onDuplicateKeyUpdate()` entry and every `updateColumn()` expression that reads the current value of a column that is also inserted.

### Other behaviour changes

- `save()`, `insert()`, the repository's `execute()`, `fetchOne()` and `fetchAll()` throw `DuplicateEntryException` (MySQL errors 1062, 1569, 1586) and `DeadlockException` instead of a plain `QueryException`; both are subclasses of `QueryException`. The original `PDOException` is `getPrevious()`.
- A nested `transaction()` call (inside an open transaction) throws `DatabaseException` before anything is sent.
- `QueryBuilder::count()` with `groupBy()` or `union()` counts the rows of the grouped or combined query; `count('col')` with them throws `InvalidArgumentException`; `paginate()` with `union()` throws `InvalidArgumentException`.
- `BulkInsert` throws `InvalidArgumentException` for rows whose column names differ from the first row's, empty rows, lists without column names and rows with more than 65535 columns. `whereRaw('')`, `orWhereRaw('')` and `update([])` throw `InvalidArgumentException`.
- `QueryLogger` keeps only the newest 1000 queries in memory (constructor argument `maxQueries`, config `database.max_logged_queries`, `0` keeps none); every query still reaches the PSR-3 logger.

The full list is in the [CHANGELOG](CHANGELOG.md).

## 2.0.0 to 2.0.1: session character set check

Nothing changes for connections whose session runs in `utf8mb4`, `utf8mb3`/`utf8`, `latin1` or any other
character set except `big5`, `cp932`, `gb18030`, `gbk` and `sjis`, apart from these extra queries:

- Every MySQL connect (also reconnects and read replicas) runs one
  `SELECT @@character_set_client, @@character_set_results, @@collation_connection`.
- The same query follows every statement that may change the client character set: any `SET` (also
  `SET @x = 1` or `SET autocommit = 0`), `EXECUTE`, a statement that does not start with a known keyword
  (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, `REPLACE`, `WITH`, `VALUES`, `TABLE`, `DO`, `SHOW`, `DESCRIBE`,
  `EXPLAIN`, `CALL`, transaction statements, DDL and a few maintenance statements), a statement with an
  executable comment (`/*! ... */`) anywhere, and a string with several statements (a `;` outside quotes and
  comments followed by more SQL, in any SQL mode). It runs before the next statement instead if the statement
  left a result set open, may have further results, or was prepared with your own statement class or on a
  persistent connection. It also waits for an ordinary statement that is one statement in one SQL mode and several
  in another: a quoted string with a backslash before a quote and a `;` after it, as `PDO::quote("it's; x")`
  writes.
- Ordinary `SELECT`, `INSERT`, `UPDATE`, `DELETE` and the other listed statements trigger no extra query, also when
  a table, column or literal is called `names` or `charset`, or a literal holds a `;`. After a statement checked at
  once, `lastInsertId()`, `ROW_COUNT()`, `FOUND_ROWS()` and `SHOW WARNINGS` describe the check query. When the
  check waits, `lastInsertId()` and `rowCount()` still describe the statement, but `ROW_COUNT()`, `FOUND_ROWS()`
  and `SHOW WARNINGS` in the next statement describe the check query. Read them after a plain
  `INSERT`/`UPDATE`/`SELECT`, not after a `SET` or a multi-statement string.

Behaviour changes:

- A connection whose session runs in one of the five character sets throws `ConnectionException` when it opens,
  even if the DSN names no `charset` and the character set comes from the server default or server
  configuration. Add `charset=utf8mb4` to the DSN; if the server overrides it (for example with
  `init_connect`), change the server configuration.
- A statement that switches to one of the five character sets (`SET NAMES`, `SET CHAR SET`,
  `SET character_set_client` in any spelling, `EXECUTE` of a prepared `SET NAMES`), run through SwiftDb (including
  `getPdo()`), is undone and throws `ConnectionException`. The statement itself has run: only the character set
  switch is undone, so in a multi-statement string the other statements have taken effect. An open transaction
  goes on. If the previous character set cannot be restored, SwiftDb opens a new session for the next statement,
  an open transaction counts as lost, and the old PDO and its statements refuse every further statement.
- If the check after a statement cannot read the character set, the statement is not reported as failed (it has
  run); the check runs again before the next statement and fails that one instead.

`BulkUpsert::onDuplicateKeyUpdate()` is unchanged, but note: values under string keys are raw SQL (see
[SECURITY.md](SECURITY.md)). Never pass request data there.

## 1.x to 2.0.0: identifier validation and safe writes

Arguments that name tables, columns or aliases, and every operator, sort direction and join type, are now
validated and quoted. Before, they were copied into the SQL statement, so a value taken from a request (for
example a sort column or direction) could rewrite the statement. Invalid values now throw
`InvalidArgumentException` before any SQL is built.

### What still works unchanged

```php
$query->table('product')                       // also 'product AS p', 'product p', 'shop.product'
    ->select(['product.*', 'product_name AS name', 'c.category_name'])
    ->leftJoin('category AS c', 'c.category_id', '=', 'product.product_category_id')
    ->where('product_price', '>=', 10)
    ->where('product_name', 'like', 'Pro%')    // operators are case-insensitive
    ->orderBy('product_name', 'desc')          // directions are case-insensitive
    ->groupBy(['product.product_category_id'])
    ->count('product.product_id');
```

Accepted forms:

- Identifiers: `name`, `table.column`, `schema.table.column`, already backtick-quoted names (`` `order` ``),
  `*` and `table.*` in column lists, aliases as `name AS alias` or `name alias` in `select()`, `table()` and joins.
- Operators: `=`, `<`, `>`, `<=`, `>=`, `<>`, `!=`, `<=>`, `LIKE`, `NOT LIKE`, `REGEXP`, `NOT REGEXP`, `RLIKE`,
  `NOT RLIKE`.
- Directions: `ASC`, `DESC`. Join types: `INNER`, `LEFT`, `RIGHT`.

### What now throws, and the replacement

| Before | After |
|--------|-------|
| `select('COUNT(*) AS total')` | `selectRaw('COUNT(*) AS total')` |
| `select(['id', 'SUM(qty) AS qty'])` | `select('id')->selectRaw('SUM(qty) AS qty')` |
| `orderBy('FIELD(status, 2, 1)')` | `orderByRaw('FIELD(status, 2, 1)')` |
| `orderBy('name', 'DESC NULLS LAST')` | `orderByRaw('name IS NULL, name DESC')` |
| `groupBy('DATE(created_at)')` | `groupByRaw('DATE(created_at)')` |
| `where('LOWER(name)', 'x')` | `whereRaw('LOWER(name) = ?', ['x'])` |
| `where('price', 'IN', ...)` | `whereIn('price', [...])` |
| `where('a', 'IS', null)` | `whereNull('a')` |

The raw methods insert their SQL verbatim. Never build their SQL from user input; pass values as `?` bindings.
Sort or filter columns chosen by a user should still be mapped through an allowlist in your application, so
users cannot sort or filter by columns they should not see.

### Conditions are never dropped

Before, `where()`/`orWhere()` silently skipped input they could not use. A skipped condition widens a query,
and an `update()` or `delete()` then affects more rows (up to the whole table). These now throw
`InvalidArgumentException`:

| Input | Why it was dropped | Replacement |
|-------|--------------------|-------------|
| `where(['5' => 'x'])` | PHP turns the key `'5'` into the integer `5`, read as a list entry | `where('5', 'x')` |
| `where([['col']])`, `where([['col', '=', 1, 2]])`, `where(['col'])` | not `[column, value]` or `[column, operator, value]` | fix the entry |
| `where([])` | adds no condition | skip the call |
| `where(function ($q) {})` with no condition inside | adds no condition | only call it when it adds one |

`update()` and `delete()` refuse a statement with an empty `whereNotIn()`/`orWhereNotIn()` list, because
`NOT IN ()` matches every row. Leave the condition out explicitly when that is intended. SELECT queries keep
the old meaning, and an empty `whereIn()` still matches nothing.

The same check follows subqueries. Inside a `whereIn()`/`whereExists()` subquery an empty `whereNotIn()` is refused
(it widens the subquery and therefore the write). Inside a `whereNotIn()`/`whereNotExists()` subquery an empty
`whereIn()` or `limit(0)` is refused: the subquery returns no row, the exclusion excludes nothing and the write
hits every row. The opposite cases only narrow the write and stay allowed.

### UPDATE and DELETE reflect the whole builder

`update()` and `delete()` write `UPDATE table SET ... WHERE ...` and `DELETE FROM table WHERE ...`. Clauses that
these statements do not carry used to be dropped, so `join(...)->delete()` or `limit(1000)->delete()` affected
every row matching the WHERE alone. They now throw `InvalidArgumentException` when any of `join()`/`leftJoin()`/
`rightJoin()`, `limit()`, `offset()`, `orderBy()`/`orderByRaw()`, `groupBy()`/`groupByRaw()`, `union()`/`unionAll()`,
`distinct()` or `select()`/`selectRaw()`/`addSelect()` is set.

Select the affected keys first and write by key:

```php
$ids = array_column($repo->query()->select('product_id')->join(...)->where(...)->limit(1000)->get(), 'product_id');
$repo->query()->whereIn('product_id', $ids)->delete();
```

or express the filter as a subquery condition: `whereIn('product_id', fn ($q) => $q->table(...)->select(...))`.

Under the same rule, a `whereExists()` or `whereIn()` subquery without any condition is refused in a write:
`EXISTS (SELECT * FROM grant)` is true for every row, and an unfiltered `IN` list is usually a `when()` branch that
did not apply. When the full list is intended, say so with a condition such as `whereNotNull('product_id')`.
`whereNotExists()`/`whereNotIn()` over an unfiltered table only narrow the write and stay allowed.

### where() groups hold conditions only

`where(function ($q) { ... })` and `orWhere(function ($q) { ... })` compile the conditions added inside the
closure. `join()`, `limit()`, `offset()`, `orderBy()`, `groupBy()`, `union()`, `distinct()`, `select()` or a
different `table()` inside the closure were dropped silently and now throw. Move such clauses to the outer query,
or use a subquery with `whereIn()`/`whereExists()`.

### NULL comparisons

| Call | 1.x | 2.0.0 |
|------|-----|-------|
| `where('x', null)`, `where(['x' => null])` | `` `x` = NULL ``: never matches | `` `x` IS NULL `` |
| `where('x', '=', null)` | `` `x` = '=' `` | `` `x` IS NULL `` |
| `where('x', '!=', null)`, `where('x', '<>', null)` | `` `x` = '!=' `` / `` `x` = '<>' `` | `` `x` IS NOT NULL `` |
| `where('x', '<=>', null)` | `` `x` = '<=>' `` | `` `x` <=> NULL `` |
| `where('x', '>', null)` and other operators | `` `x` = '>' `` | throws |
| `where('x')` | `` `x` = NULL `` | throws |

Three arguments always mean column, operator, value: a wrapper that forwards `where($col, $valueOrOperator, null)`
must pass two arguments when it means a value.

**Check every write whose value can be `null`.** In 1.x these conditions matched no row or next to none (a row
whose column held the literal string `=`, `!=` or `<>`), so the write did almost nothing. In 2.0.0 they match by
NULL semantics:

- `where('x', $maybeNull)->delete()` (and `'='`, `['x' => $maybeNull]`) now deletes every row where `x` is NULL.
- `where('id', '!=', $maybeNull)->delete()` (and `'<>'`) now deletes every row with a non-NULL `id`, which is
  usually the whole table.

Where `null` means "no value supplied", stop before the write (throw or return early) instead of passing it on.

### Raw conditions are parenthesized

`whereRaw()`/`orWhereRaw()` SQL is now emitted in parentheses: `where('tenant_id', 1)->whereRaw('a = 1 OR b = 2')`
produces `` WHERE `tenant_id` = ? AND (a = 1 OR b = 2) `` instead of letting the `OR` escape the tenant condition.
Results change only for raw conditions with a top-level `OR` that relied on the old precedence; tests comparing SQL
strings need new expectations.

### getBindings() matches toSql()

`getBindings()` now returns every binding of `toSql()` in placeholder order: `selectSub()` columns, join
conditions, WHERE conditions (including unions and joins inside `whereIn()`/`whereExists()` subqueries) and
`union()` branches. In 1.x it returned the WHERE bindings only, so a query with such bindings could not be run with
`toSql()` plus `getBindings()` (parameter-count error); code that appended the missing bindings itself must stop
doing so. Because it compiles the whole SELECT, `getBindings()` now throws `InvalidArgumentException` when no
table is set: call `table()` first.

### Connection character set

`ConnectionConfig` throws when the DSN `charset` or `Pdo\Mysql::ATTR_INIT_COMMAND` selects `big5`, `cp932`,
`gb18030`, `gbk` or `sjis`. In these character sets a backtick can be the second byte of a multi-byte character,
so a quoted identifier could be closed early. Use `charset=utf8mb4` in the DSN. Since 2.0.1 SwiftDb also checks
the character set the session really runs with (see above).

### Generated SQL

Identifiers are now always quoted (`` `product`.`product_id` ``, `` `product` AS `p` ``), subquery aliases are
written as `` ) AS `alias` ``, and operators and directions are upper-cased. Results are unchanged; only tests that
compare SQL strings need new expectations.

`BulkInsert`, `BulkUpsert` and `AbstractRepository` double embedded backticks in table and column names. Names
that relied on unescaped backticks (for example a primary-key name containing SQL) no longer work.
`BulkUpsert::updateColumn()` expressions and the values of `onDuplicateKeyUpdate()` entries with string keys
(`['stock' => 'product.stock + swiftdb_new.stock']`) remain raw SQL by design: use constant expressions only, never request
data. Since 3.0.0 `BulkUpsert` writes a row alias instead of `VALUES(col)`: see "2.x to 3.0.0" above.

### Query logging

`QueryLogger` records `[REDACTED]` for every bound parameter (keys are kept). To log values, for example in
development:

```php
$logger = new QueryLogger($psrLogger, logParameters: true);
```

or, with `ConfigProvider`, set `'database' => ['log_query_parameters' => true]` (only boolean `true` enables it).

### Development database

`docker-compose.yml` publishes MySQL on `127.0.0.1:33066` only. Clients on other hosts must use an SSH tunnel or
their own override file.

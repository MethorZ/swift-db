# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 3.x     | :white_check_mark: |
| 2.x     | :x:                |
| 1.x     | :x:                |

## Reporting a Vulnerability

We take security vulnerabilities seriously. If you discover a security issue, please report it responsibly.

### How to Report

**Do NOT report security vulnerabilities through public GitHub issues.**

Instead, please send an email to: **security@methorz.dev**

Include the following information:

1. **Description**: A clear description of the vulnerability
2. **Steps to Reproduce**: Detailed steps to reproduce the issue
3. **Impact**: What an attacker could achieve by exploiting this vulnerability
4. **Affected Versions**: Which versions are affected
5. **Suggested Fix**: If you have one (optional)

### What to Expect

- **Acknowledgment**: We will acknowledge receipt within 48 hours
- **Initial Assessment**: We will provide an initial assessment within 7 days
- **Resolution Timeline**: We aim to resolve critical issues within 30 days
- **Disclosure**: We will coordinate disclosure timing with you

### Security Best Practices

When using SwiftDb, follow these security practices:

#### 1. Database Credentials

```php
// ❌ BAD: Hardcoded credentials
$config = [
    'username' => 'root',
    'password' => 'mypassword',
];

// ✅ GOOD: Environment variables
$config = [
    'username' => getenv('DB_USERNAME'),
    'password' => getenv('DB_PASSWORD'),
];
```

#### 2. Query Parameters

SwiftDb uses parameterized queries by default, protecting against SQL injection:

```php
// ✅ GOOD: Parameterized (automatic)
$repository->query()
    ->where('product_name', $userInput)
    ->get();

// ❌ BAD: Don't use raw user input in raw queries
$repository->query()
    ->whereRaw("product_name = '{$userInput}'")  // SQL injection risk!
    ->get();

// ✅ GOOD: Use bindings with raw queries
$repository->query()
    ->whereRaw('product_name = ?', [$userInput])
    ->get();
```

#### 3. Identifiers, Operators and Sort Directions

Table, column and alias names, operators, sort directions and join types cannot be bound as parameters. SwiftDb
validates them against a strict grammar and allowlists and quotes identifiers with backticks, so a value such as
`"name; DROP TABLE product"` or `"ASC, (SELECT ...)"` throws `InvalidArgumentException` instead of reaching
the database:

```php
// Safe: invalid values throw, valid ones are quoted
$repository->query()
    ->orderBy($request->sortColumn, $request->sortDirection)
    ->get();

// Still recommended: map user choices to the columns they may see
$column = ['name' => 'product_name', 'price' => 'product_price'][$request->sort] ?? 'product_name';
$repository->query()->orderBy($column, $request->sortDirection)->get();
```

SQL expressions belong in the raw methods (`selectRaw()`, `whereRaw()`, `orderByRaw()`, `groupByRaw()`,
`BulkUpsert::updateColumn()`). They insert SQL verbatim: never build that SQL from user input. See
[UPGRADE.md](UPGRADE.md) for the accepted forms.

One exception has no `Raw` in its name: `BulkUpsert::onDuplicateKeyUpdate()` with string keys
(`['stock' => 'product.stock + swiftdb_new.stock']`) inserts each value as a raw SQL expression. Never pass request data
there. Only the list form (`['price', 'stock']`) quotes its entries as column names.

Conditions are never dropped silently: input that `where()`/`orWhere()` cannot use throws, and `update()`/
`delete()` refuse an empty `whereNotIn()` list (also inside `whereIn()`/`whereExists()` subqueries) and a
`whereNotIn()`/`whereNotExists()` subquery that returns no row by construction. These checks catch the common ways a
bad filter turns into a whole-table write; they do not make that impossible. A `null` value is a real NULL
comparison (`where('id', '!=', null)->delete()` deletes every row with a non-NULL `id`), and a builder left
without conditions, for example because a top-level `when()` did not apply, still writes every row: validate
filter values before the write. `update()`/`delete()` also refuse joins, limit, offset, ordering, grouping, unions,
distinct and column selections, which the statements would otherwise ignore. `whereRaw()`/`orWhereRaw()`
conditions are parenthesized, so an `OR` inside them cannot escape the surrounding conditions. Subqueries
without conditions are refused in writes where they would widen them, clauses inside a `where()` closure that it
cannot carry throw, and a `null` value compiles to `IS NULL`/`IS NOT NULL` instead of comparing with an operator
string.

Identifier quoting relies on an ASCII-safe client character set. Connect with `charset=utf8mb4`; SwiftDb rejects
`big5`, `cp932`, `gb18030`, `gbk` and `sjis` in every DSN `charset` key and in `Pdo\Mysql::ATTR_INIT_COMMAND`.
Since 2.0.1 it also checks the character set the session really runs with:

- On every connect, including reconnects and read replicas, it reads `@@character_set_client` and throws
  `ConnectionException` when it is one of these, whatever set it (DSN, server default, `init_connect` even with
  `charset=utf8mb4` in the DSN).
- A statement run through SwiftDb (`execute()`, `query()`, `getPdo()`) that may change the character set is
  followed by a check. SwiftDb decides by statement type, not by searching for words: every `SET` and `EXECUTE`,
  every statement that does not start with a keyword known to be harmless, every statement with an executable
  comment (`/*! ... */`) anywhere and every string with several statements is checked, so a spelling nobody
  listed (`SET CHAR SET`, `SET /*!50000NAMES gbk */`, a user variable, comments between tokens) is checked too.
  Statements are split as the server does in every SQL mode (with and without `NO_BACKSLASH_ESCAPES` and
  `ANSI_QUOTES`; `--` followed by whitespace or any control character starts a comment). Text whose split depends
  on the session (the SQL mode, `--` followed by a byte of 0x80 or above, a NUL byte) counts as several statements.
  `CALL` is not checked: the server restores the client character set when a stored procedure returns, also
  after `SET NAMES` or a prepared statement inside it (covered by the integration tests).
- A switch to one of these character sets is undone (the client and results character set and the connection
  collation seen last are restored), and `ConnectionException` is thrown at once, or before the next statement
  when the statement left a result set open, may have further results, or is an ordinary statement whose split
  depends on the SQL mode (so its `lastInsertId()` stays intact). The statement itself has run; only the
  switch is undone. If the previous character set cannot be restored, the session is retired: the `Connection`
  opens a new session for its next statement, an open transaction counts as lost, and the old `PDO` and its
  statements throw `ConnectionException` for every further statement.

What stays your responsibility:

- SwiftDb has no API to inject a ready-made PDO or connection: it opens every connection itself. SQL you take from
  `toSql()` and run on a PDO you created yourself is not checked; use `charset=utf8mb4` there.
- With your own `PDO::ATTR_STATEMENT_CLASS` or `PDO::ATTR_PERSISTENT`, SwiftDb does not see a prepared statement
  execute. A statement that may change the character set is then checked before the next statement SwiftDb
  prepares or runs, not when it executes: execute it at once, never keep it to run later.
- A `PDO` or `PDOStatement` you keep after SwiftDb closed or replaced its session for another reason (lost
  connection, `reconnect()`) is no longer checked.
- Within one multi-statement string, the statements after a switch run in the new character set before the check
  can see it. Only send multi-statement strings whose whole text you control.
- Server configuration: SwiftDb refuses an unsafe session, it does not fix it. Set the server or account to
  `utf8mb4` if connections are refused.

#### Advisory: client character set from the server default (fixed in 2.0.1)

Affected: 2.0.0. When the DSN named no `charset` and the MySQL server's default character set was `gbk` (likewise
`big5`, `cp932`, `gb18030`, `sjis`), the session ran in that character set and `ConnectionConfig` accepted it. A
crafted identifier such as an `orderBy()` column could then close its backtick quoting early and append SQL (for
example a different sort direction). The same applied after `SET NAMES gbk` through raw SQL. Connections with
`charset=utf8mb4` in the DSN on a server that honours it were not affected. Upgrade to 2.0.1, or set
`charset=utf8mb4` in every DSN.

#### 4. Query Logging

`QueryLogger` replaces bound parameters with `[REDACTED]` by default, because they often hold passwords, tokens
or personal data. Enable `logParameters: true` (or `database.log_query_parameters`) only in development.

#### 5. Development Database

The bundled `docker-compose.yml` uses throwaway credentials and publishes MySQL on `127.0.0.1` only. Do not reuse
those credentials or expose that port elsewhere.

#### 6. Connection Security

```php
// ✅ GOOD: Use SSL for remote connections
$config = [
    'dsn' => 'mysql:host=remote;dbname=app;charset=utf8mb4',
    'options' => [
        Pdo\Mysql::ATTR_SSL_CA => '/path/to/ca-cert.pem',
        Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
    ],
];
```

#### 7. Principle of Least Privilege

```sql
-- Create a limited user for your application
CREATE USER 'app_user'@'%' IDENTIFIED BY 'strong_password';
GRANT SELECT, INSERT, UPDATE, DELETE ON myapp.* TO 'app_user'@'%';

-- Don't use root in production!
```

## Security Features

SwiftDb includes several built-in security features:

- **Parameterized Queries**: All queries use prepared statements
- **Identifier Validation**: Identifiers are validated and quoted; operators, directions and join types are allowlisted
- **Log Redaction**: Bound parameters are redacted in query logs unless explicitly enabled
- **Type Casting**: Entity hydration includes type conversion
- **Connection Isolation**: Master/slave separation for read/write operations
- **Deadlock Protection**: Automatic retry prevents information leakage

## Acknowledgments

We appreciate the security research community's efforts in responsibly disclosing vulnerabilities.

Contributors who report valid security issues will be acknowledged (with permission) in our release notes.


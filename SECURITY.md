# Security Policy

## Supported Versions

| Version | Supported          |
| ------- | ------------------ |
| 2.x     | :white_check_mark: |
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
`big5`, `cp932`, `gb18030`, `gbk` and `sjis` in every DSN `charset` key and in `Pdo\Mysql::ATTR_INIT_COMMAND`. Do not change the
session character set later with raw SQL.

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


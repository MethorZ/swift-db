<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Query;

use Closure;
use InvalidArgumentException;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Exception\DatabaseException;
use MethorZ\SwiftDb\Pagination\PaginatedResult;
use PDO;
use PDOStatement;

/**
 * Fluent query builder for MySQL (Laravel-style API)
 *
 * Identifiers (tables, columns, aliases), operators, sort directions and join types are validated and quoted, so no
 * value passed in those positions can change the statement structure; invalid values throw
 * InvalidArgumentException. SQL expressions are accepted only by the *Raw() methods (selectRaw(), whereRaw(),
 * orderByRaw(), groupByRaw()), which must never receive untrusted input.
 */
final class QueryBuilder
{
    private string $table = '';

    /**
     * Compiled select list (quoted identifiers or raw expressions)
     *
     * @var array<string>
     */
    private array $columns = ['*'];

    /**
     * @var array<array<string, mixed>>
     */
    private array $wheres = [];

    /**
     * @var array<mixed>
     */
    private array $bindings = [];

    /**
     * @var array<JoinClause|array{type: string, table: string, first: string, operator: string, second: string}>
     */
    private array $joins = [];

    /**
     * Bindings of selectSub() columns, keyed by the compiled column, one entry per occurrence
     *
     * @var array<string, list<array<mixed>>>
     */
    private array $selectBindings = [];

    /**
     * Compiled ORDER BY items (quoted column with direction, or raw expressions)
     *
     * @var array<string>
     */
    private array $orderBy = [];

    /**
     * Compiled GROUP BY items (quoted columns or raw expressions)
     *
     * @var array<string>
     */
    private array $groupBy = [];

    /**
     * @var array<self>
     */
    private array $unions = [];

    /**
     * @var array<bool>
     */
    private array $unionAll = [];

    private ?int $limitValue = null;

    private ?int $offsetValue = null;

    private bool $distinct = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?QueryLogger $logger = null,
    ) {
    }

    /**
     * Set the table name: table, schema.table, optionally with an alias (table AS t)
     */
    public function table(string $table): self
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Alias for table()
     */
    public function from(string $table): self
    {
        return $this->table($table);
    }

    /**
     * Set the columns to select
     *
     * Accepts *, table.*, column references with an optional alias (column AS alias) and integer literals.
     * Use selectRaw() for expressions.
     *
     * @param array<string>|string $columns
     * @throws InvalidArgumentException When a column is not a valid select item
     */
    public function select(array|string $columns = ['*']): self
    {
        if (is_array($columns)) {
            $items = $columns;
        } else {
            /** @var array<string> $items */
            $items = func_get_args();
        }

        $this->columns = array_values(array_map(Grammar::selectItem(...), $items));
        $this->selectBindings = [];

        return $this;
    }

    /**
     * Add a column to select
     *
     * @throws InvalidArgumentException When a column is not a valid select item
     */
    public function addSelect(string ...$columns): self
    {
        $compiled = array_map(Grammar::selectItem(...), $columns);

        if ($this->columns === ['*']) {
            $this->columns = [];
        }

        foreach ($compiled as $column) {
            $this->columns[] = $column;
        }

        return $this;
    }

    /**
     * Add a subquery as a select column
     */
    public function selectSub(Closure $callback, string $as): self
    {
        $alias = Grammar::identifier($as);
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $sql = '(' . $subQuery->toSql() . ') AS ' . $alias;

        if ($this->columns === ['*']) {
            $this->columns = [];
        }
        $this->columns[] = $sql;
        $this->selectBindings[$sql][] = $subQuery->bindings;

        return $this;
    }

    /**
     * Add a raw select expression
     *
     * The expression is inserted into the SQL unchanged: never pass untrusted input.
     */
    public function selectRaw(string $expression): self
    {
        if ($this->columns === ['*']) {
            $this->columns = [];
        }
        $this->columns[] = $expression;

        return $this;
    }

    /**
     * Set distinct flag
     */
    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;

        return $this;
    }

    /**
     * Add a WHERE clause (Laravel-style)
     *
     * Supports:
     * - where('column', $value) - implicit '='
     * - where('column', '>', $value) - with operator
     * - where(['column' => $value, ...]) - array of conditions
     * - where(function ($q) { ... }) - nested conditions
     *
     * @param string|array<string, mixed>|array<array<mixed>>|Closure $column
     * @throws InvalidArgumentException When the column, operator, a condition-array entry or a nested closure
     *                                  cannot be used (nothing is dropped silently)
     */
    public function where(
        string|array|Closure $column,
        mixed $operatorOrValue = null,
        mixed $value = null,
    ): self {
        // Closure for nested conditions
        if ($column instanceof Closure) {
            return $this->whereNested($column, 'AND');
        }

        // Array of conditions
        if (is_array($column)) {
            return $this->whereArray($column);
        }

        return $this->addBasicWhere('AND', $column, func_num_args(), $operatorOrValue, $value);
    }

    /**
     * Add an OR WHERE clause
     *
     * @param string|array<string, mixed>|array<array<mixed>>|Closure $column
     * @throws InvalidArgumentException When the column, operator, a condition-array entry or a nested closure
     *                                  cannot be used (nothing is dropped silently)
     */
    public function orWhere(
        string|array|Closure $column,
        mixed $operatorOrValue = null,
        mixed $value = null,
    ): self {
        // Closure for nested conditions
        if ($column instanceof Closure) {
            return $this->whereNested($column, 'OR');
        }

        // Array of conditions
        if (is_array($column)) {
            return $this->orWhereArray($column);
        }

        return $this->addBasicWhere('OR', $column, func_num_args(), $operatorOrValue, $value);
    }

    /**
     * Add a WHERE column comparison (column = column)
     */
    public function whereColumn(string $first, string $operatorOrSecond, ?string $second = null): self
    {
        if ($second === null) {
            $second = $operatorOrSecond;
            $operator = '=';
        } else {
            $operator = Grammar::operator($operatorOrSecond);
        }

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'column',
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE column comparison
     */
    public function orWhereColumn(string $first, string $operatorOrSecond, ?string $second = null): self
    {
        if ($second === null) {
            $second = $operatorOrSecond;
            $operator = '=';
        } else {
            $operator = Grammar::operator($operatorOrSecond);
        }

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'column',
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
        ];

        return $this;
    }

    /**
     * Add a WHERE IN clause
     *
     * @param array<mixed>|Closure $values
     */
    public function whereIn(string $column, array|Closure $values): self
    {
        if ($values instanceof Closure) {
            return $this->whereInSub($column, $values, 'AND', false);
        }

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'in',
            'column' => $column,
            'values' => $values,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add a WHERE NOT IN clause
     *
     * @param array<mixed>|Closure $values
     */
    public function whereNotIn(string $column, array|Closure $values): self
    {
        if ($values instanceof Closure) {
            return $this->whereInSub($column, $values, 'AND', true);
        }

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'in',
            'column' => $column,
            'values' => $values,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add a WHERE NULL clause
     */
    public function whereNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'null',
            'column' => $column,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add a WHERE NOT NULL clause
     */
    public function whereNotNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'null',
            'column' => $column,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE NULL clause
     */
    public function orWhereNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'null',
            'column' => $column,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE NOT NULL clause
     */
    public function orWhereNotNull(string $column): self
    {
        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'null',
            'column' => $column,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add a WHERE BETWEEN clause
     */
    public function whereBetween(string $column, mixed $min, mixed $max): self
    {
        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'between',
            'column' => $column,
            'values' => [$min, $max],
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add a WHERE NOT BETWEEN clause
     */
    public function whereNotBetween(string $column, mixed $min, mixed $max): self
    {
        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'between',
            'column' => $column,
            'values' => [$min, $max],
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add a WHERE LIKE clause
     */
    public function whereLike(string $column, string $pattern): self
    {
        return $this->where($column, 'LIKE', $pattern);
    }

    /**
     * Add an OR WHERE LIKE clause
     */
    public function orWhereLike(string $column, string $pattern): self
    {
        return $this->orWhere($column, 'LIKE', $pattern);
    }

    /**
     * Add an OR WHERE BETWEEN clause
     */
    public function orWhereBetween(string $column, mixed $min, mixed $max): self
    {
        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'between',
            'column' => $column,
            'values' => [$min, $max],
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE NOT BETWEEN clause
     */
    public function orWhereNotBetween(string $column, mixed $min, mixed $max): self
    {
        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'between',
            'column' => $column,
            'values' => [$min, $max],
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE IN clause
     *
     * @param array<mixed>|Closure $values
     */
    public function orWhereIn(string $column, array|Closure $values): self
    {
        if ($values instanceof Closure) {
            return $this->whereInSub($column, $values, 'OR', false);
        }

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'in',
            'column' => $column,
            'values' => $values,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE NOT IN clause
     *
     * @param array<mixed>|Closure $values
     */
    public function orWhereNotIn(string $column, array|Closure $values): self
    {
        if ($values instanceof Closure) {
            return $this->whereInSub($column, $values, 'OR', true);
        }

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'in',
            'column' => $column,
            'values' => $values,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add a WHERE EXISTS clause
     */
    public function whereExists(Closure $callback): self
    {
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'exists',
            'query' => $subQuery,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add a WHERE NOT EXISTS clause
     */
    public function whereNotExists(Closure $callback): self
    {
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'exists',
            'query' => $subQuery,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE EXISTS clause
     */
    public function orWhereExists(Closure $callback): self
    {
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'exists',
            'query' => $subQuery,
            'not' => false,
        ];

        return $this;
    }

    /**
     * Add an OR WHERE NOT EXISTS clause
     */
    public function orWhereNotExists(Closure $callback): self
    {
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'exists',
            'query' => $subQuery,
            'not' => true,
        ];

        return $this;
    }

    /**
     * Add a raw WHERE clause
     *
     * The SQL is inserted unchanged: pass values as bindings and never put untrusted input into $sql.
     *
     * @param array<mixed> $bindings
     * @throws InvalidArgumentException When $sql is empty: it would leave a WHERE without a condition
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        self::assertRawCondition($sql);

        $this->wheres[] = [
            'type' => 'AND',
            'kind' => 'raw',
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * Add an OR raw WHERE clause
     *
     * @param array<mixed> $bindings
     * @throws InvalidArgumentException When $sql is empty
     */
    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        self::assertRawCondition($sql);

        $this->wheres[] = [
            'type' => 'OR',
            'kind' => 'raw',
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * Add an INNER JOIN
     */
    public function join(
        string $table,
        string|Closure|null $firstOrClosure = null,
        ?string $operatorOrSecond = null,
        ?string $second = null,
    ): self {
        return $this->addJoin('INNER', $table, $firstOrClosure, $operatorOrSecond, $second);
    }

    /**
     * Add a LEFT JOIN
     */
    public function leftJoin(
        string $table,
        string|Closure|null $firstOrClosure = null,
        ?string $operatorOrSecond = null,
        ?string $second = null,
    ): self {
        return $this->addJoin('LEFT', $table, $firstOrClosure, $operatorOrSecond, $second);
    }

    /**
     * Add a RIGHT JOIN
     */
    public function rightJoin(
        string $table,
        string|Closure|null $firstOrClosure = null,
        ?string $operatorOrSecond = null,
        ?string $second = null,
    ): self {
        return $this->addJoin('RIGHT', $table, $firstOrClosure, $operatorOrSecond, $second);
    }

    /**
     * Add an ORDER BY clause
     *
     * The direction must be ASC or DESC (case-insensitive). Use orderByRaw() for expressions.
     *
     * @param string|array<array{0: string, 1?: string}>|array<string, string> $column
     * @throws InvalidArgumentException When a column or direction is invalid
     */
    public function orderBy(string|array $column, string $direction = 'ASC'): self
    {
        // Array syntax: [['col', 'desc'], ['col2', 'asc']] or ['col' => 'desc']
        if (is_array($column)) {
            foreach ($column as $key => $value) {
                if (is_int($key)) {
                    // Indexed array: ['col', 'direction']
                    $col = is_array($value) ? $value[0] : $value;
                    $dir = is_array($value) && isset($value[1]) ? $value[1] : 'ASC';
                } else {
                    // Associative: 'col' => 'direction'
                    $col = $key;
                    $dir = is_string($value) ? $value : 'ASC';
                }
                $this->orderBy[] = Grammar::column($col) . ' ' . Grammar::direction($dir);
            }

            return $this;
        }

        $this->orderBy[] = Grammar::column($column) . ' ' . Grammar::direction($direction);

        return $this;
    }

    /**
     * Add a raw ORDER BY expression
     *
     * The expression is inserted into the SQL unchanged: never pass untrusted input.
     */
    public function orderByRaw(string $expression): self
    {
        $this->orderBy[] = $expression;

        return $this;
    }

    /**
     * Add an ORDER BY ASC clause
     */
    public function orderByAsc(string $column): self
    {
        return $this->orderBy($column, 'ASC');
    }

    /**
     * Add an ORDER BY DESC clause
     */
    public function orderByDesc(string $column): self
    {
        return $this->orderBy($column, 'DESC');
    }

    /**
     * Add a GROUP BY clause
     *
     * Use groupByRaw() for expressions.
     *
     * @param array<string>|string $columns
     * @throws InvalidArgumentException When a column is invalid
     */
    public function groupBy(array|string $columns): self
    {
        foreach (is_array($columns) ? $columns : [$columns] as $column) {
            $this->groupBy[] = Grammar::column($column);
        }

        return $this;
    }

    /**
     * Add a raw GROUP BY expression
     *
     * The expression is inserted into the SQL unchanged: never pass untrusted input.
     */
    public function groupByRaw(string $expression): self
    {
        $this->groupBy[] = $expression;

        return $this;
    }

    /**
     * Set the LIMIT
     */
    public function limit(int $limit): self
    {
        $this->limitValue = $limit;

        return $this;
    }

    /**
     * Set the OFFSET
     */
    public function offset(int $offset): self
    {
        $this->offsetValue = $offset;

        return $this;
    }

    /**
     * Alias for limit()
     */
    public function take(int $count): self
    {
        return $this->limit($count);
    }

    /**
     * Alias for offset()
     */
    public function skip(int $count): self
    {
        return $this->offset($count);
    }

    /**
     * Add a UNION
     */
    public function union(self $query): self
    {
        $this->unions[] = $query;
        $this->unionAll[] = false;

        return $this;
    }

    /**
     * Add a UNION ALL
     */
    public function unionAll(self $query): self
    {
        $this->unions[] = $query;
        $this->unionAll[] = true;

        return $this;
    }

    /**
     * Apply callback if condition is truthy
     *
     * @template TReturn
     *
     * @param mixed $condition
     * @param Closure(self, mixed): (self|TReturn) $callback
     * @param (Closure(self): (self|TReturn))|null $default
     */
    public function when(mixed $condition, Closure $callback, ?Closure $default = null): self
    {
        if ($condition) {
            $callback($this, $condition);
        } elseif ($default !== null) {
            $default($this);
        }

        return $this;
    }

    /**
     * Apply callback if condition is falsy
     *
     * @param Closure(self): self $callback
     */
    public function unless(mixed $condition, Closure $callback): self
    {
        if (!$condition) {
            $callback($this);
        }

        return $this;
    }

    /**
     * Apply callback and return self (for side effects)
     *
     * @param Closure(self): void $callback
     */
    public function tap(Closure $callback): self
    {
        $callback($this);

        return $this;
    }

    /**
     * Execute the SELECT query and get all results
     *
     * @return array<int, array<string, mixed>>
     */
    public function get(): array
    {
        return $this->executeSelect()->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Paginate the results
     *
     * Executes two queries: one for the total count and one for the items. With groupBy() the total is the number of
     * groups.
     *
     * @throws InvalidArgumentException When the query has union() branches: their LIMIT and OFFSET would apply to the
     *                                  first SELECT only, so a page of the combined result cannot be built
     */
    public function paginate(int $perPage = 15, int $page = 1): PaginatedResult
    {
        if ($this->unions !== []) {
            throw new InvalidArgumentException(
                'paginate() does not support union(): LIMIT and OFFSET would apply to the first SELECT only. '
                . 'Paginate each query, or fetch the combined result with get().',
            );
        }

        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $total = $this->clone()->count();

        $items = $this->clone()
            ->limit($perPage)
            ->offset(($page - 1) * $perPage)
            ->get();

        return new PaginatedResult($items, $total, $perPage, $page);
    }

    /**
     * Execute the SELECT query and get the first result
     *
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        $originalLimit = $this->limitValue;
        $this->limitValue = 1;

        try {
            $result = $this->executeSelect()->fetch(PDO::FETCH_ASSOC);
        } finally {
            $this->limitValue = $originalLimit;
        }

        return is_array($result) ? $result : null;
    }

    /**
     * Get the count of rows
     *
     * With groupBy() or union() the rows of the query are counted, not the first group: the query runs as a
     * subquery, ORDER BY, LIMIT and OFFSET left out. With distinct() the distinct rows are counted.
     *
     * @param string $column *, table.* or a column reference
     * @throws InvalidArgumentException When the column is not a valid reference, or a column other than * is
     *                                  counted over groupBy() or union()
     * @throws DatabaseException When the query cannot be executed
     */
    public function count(string $column = '*'): int
    {
        $reference = Grammar::column($column, true);

        if ($this->groupBy !== [] || $this->unions !== []) {
            if ($column !== '*') {
                throw new InvalidArgumentException(
                    'count() of a column cannot be combined with groupBy() or union(): use count() to count the '
                    . 'groups or rows, or wrap the query yourself.',
                );
            }

            return $this->countSubquery();
        }

        if ($this->distinct) {
            if ($column === '*') {
                return $this->countSubquery();
            }

            return $this->countAggregate('COUNT(DISTINCT ' . $reference . ')');
        }

        return $this->countAggregate('COUNT(' . $reference . ')');
    }

    /**
     * Count with an aggregate expression in place of the select list
     */
    private function countAggregate(string $aggregate): int
    {
        $originalColumns = $this->columns;
        $originalDistinct = $this->distinct;
        $this->columns = [$aggregate . ' AS aggregate'];
        $this->distinct = false;

        try {
            $result = $this->first();
        } finally {
            $this->columns = $originalColumns;
            $this->distinct = $originalDistinct;
        }

        return self::aggregateValue($result);
    }

    /**
     * Count the rows of this query as a subquery, so GROUP BY, DISTINCT and UNION are counted as they select
     *
     * The select list is replaced by a constant where it cannot change the row count (GROUP BY alone), so duplicate
     * column names of a join cannot break the derived table.
     */
    private function countSubquery(): int
    {
        $inner = $this->clone();
        $inner->orderBy = [];
        $inner->limitValue = null;
        $inner->offsetValue = null;

        if (!$inner->distinct && $inner->unions === []) {
            $inner->columns = ['1'];
            $inner->selectBindings = [];
        }

        $sql = 'SELECT COUNT(*) AS aggregate FROM (' . $inner->buildSelectSql() . ') AS count_source';
        $result = $this->executeQuery($sql, $inner->bindings)->fetch(PDO::FETCH_ASSOC);

        return self::aggregateValue(is_array($result) ? $result : null);
    }

    /**
     * @param array<string, mixed>|null $result
     */
    private static function aggregateValue(?array $result): int
    {
        $aggregate = $result['aggregate'] ?? 0;

        return is_numeric($aggregate) ? (int) $aggregate : 0;
    }

    /**
     * Check if any rows exist
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * Check if no rows exist
     */
    public function doesntExist(): bool
    {
        return !$this->exists();
    }

    /**
     * Execute an UPDATE query
     *
     * @param array<string, mixed> $values
     * @throws InvalidArgumentException When $values is empty, a clause UPDATE cannot carry is set (join, limit, offset,
     *                                  order, group, union, distinct, select) or a condition matches every row by
     *                                  construction
     */
    public function update(array $values): int
    {
        if ($values === []) {
            throw new InvalidArgumentException('update() needs at least one column to set.');
        }

        $this->assertWriteReflectsQuery('UPDATE');
        $sql = $this->buildUpdateSql($values);

        return $this->executeStatement($sql);
    }

    /**
     * Execute a DELETE query
     *
     * @throws InvalidArgumentException When a clause DELETE cannot carry is set (join, limit, offset, order, group,
     *                                  union, distinct, select) or a condition matches every row by construction
     */
    public function delete(): int
    {
        $this->assertWriteReflectsQuery('DELETE');
        $sql = $this->buildDeleteSql();

        return $this->executeStatement($sql);
    }

    /**
     * Insert a row
     *
     * @param array<string, mixed> $values
     */
    public function insert(array $values): bool
    {
        $sql = $this->buildInsertSql($values);

        return $this->executeStatement($sql) > 0;
    }

    /**
     * Get the SQL string
     */
    public function toSql(): string
    {
        return $this->buildSelectSql();
    }

    /**
     * Get the bindings of toSql(), in placeholder order
     *
     * @return array<mixed>
     */
    public function getBindings(): array
    {
        $this->buildSelectSql();

        return $this->bindings;
    }

    /**
     * Reset the query builder
     */
    public function reset(): self
    {
        $this->columns = ['*'];
        $this->selectBindings = [];
        $this->wheres = [];
        $this->bindings = [];
        $this->joins = [];
        $this->orderBy = [];
        $this->groupBy = [];
        $this->unions = [];
        $this->unionAll = [];
        $this->limitValue = null;
        $this->offsetValue = null;
        $this->distinct = false;

        return $this;
    }

    /**
     * Clone the query builder
     */
    public function clone(): self
    {
        return clone $this;
    }

    /**
     * Create a new query builder instance
     */
    public function newQuery(): self
    {
        return new self($this->connection, $this->logger);
    }

    // =========================================================================
    // PRIVATE METHODS
    // =========================================================================

    /**
     * Refuse a raw condition without SQL, which would leave a WHERE clause without a condition
     */
    private static function assertRawCondition(string $sql): void
    {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('A raw WHERE condition needs SQL, got an empty string.');
        }
    }

    /**
     * Add nested WHERE conditions
     *
     * @throws InvalidArgumentException When the closure adds no condition (dropping it would widen the statement)
     */
    private function whereNested(Closure $callback, string $boolean): self
    {
        $query = $this->newQuery();
        $query->table($this->table);
        $callback($query);

        if ($query->wheres === []) {
            throw new InvalidArgumentException(
                'The where() closure added no condition (often a when() inside it that did not apply).'
                . ' Check the input that should have produced it first; leave out the group only when the'
                . ' query is meant to run without that restriction.',
            );
        }

        $ignored = $query->clausesBeyondConditions();

        if ($query->table !== $this->table) {
            $ignored[] = 'table()';
        }

        if ($ignored !== []) {
            throw new InvalidArgumentException(sprintf(
                'A where() closure groups conditions only: %s inside it would be ignored.'
                . ' Use whereIn()/whereExists() with a subquery for that.',
                implode(', ', $ignored),
            ));
        }

        $this->wheres[] = [
            'type' => $boolean,
            'kind' => 'nested',
            'query' => $query,
        ];

        return $this;
    }

    /**
     * Refuse an UPDATE or DELETE that would not faithfully reflect what the caller set on the builder
     *
     * The UPDATE and DELETE statements consist of the table, the SET list and the WHERE conditions only. A join,
     * limit, offset, order, grouping, union, distinct flag or column selection would be dropped, and dropping it
     * changes which rows are written (join()->delete() or limit(1000)->delete() would hit the whole table).
     *
     * @throws InvalidArgumentException When such a clause is set or a condition widens the statement
     */
    private function assertWriteReflectsQuery(string $statement): void
    {
        $ignored = $this->clausesBeyondConditions();

        if ($ignored !== []) {
            throw new InvalidArgumentException(sprintf(
                '%s refused: %s cannot be applied to %s and would be ignored, changing which rows are affected.'
                . ' Select the target keys first and write with whereIn(), or use a raw statement.',
                $statement,
                implode(', ', $ignored),
                $statement,
            ));
        }

        $this->assertNoConditionMatchesEverything($statement, true);
    }

    /**
     * Names of the clauses set on this builder besides table and WHERE conditions
     *
     * @return list<string>
     */
    private function clausesBeyondConditions(): array
    {
        return array_keys(array_filter([
            'join()' => $this->joins !== [],
            'limit()' => $this->limitValue !== null,
            'offset()' => $this->offsetValue !== null,
            'orderBy()' => $this->orderBy !== [],
            'groupBy()' => $this->groupBy !== [],
            'union()' => $this->unions !== [],
            'distinct()' => $this->distinct,
            'select()' => $this->columns !== ['*'],
        ]));
    }

    /**
     * Refuse conditions that match every row by construction
     *
     * NOT IN () is true for every row, so an empty exclusion list (often an empty result upstream) turns the
     * statement into one that affects the whole table. The same holds one level down: a subquery used with
     * NOT IN / NOT EXISTS that can return no row (empty IN list, LIMIT 0) excludes nothing, and a subquery used with
     * IN / EXISTS widens with every empty NOT IN inside it. $positive tracks whether widening the current query
     * widens the statement (true) or narrows it (false); NOT IN and NOT EXISTS flip it. Union branches of a
     * subquery are checked with the subquery's polarity. Under positive polarity an IN / EXISTS subquery without
     * any condition is refused as well: EXISTS over an unfiltered table is true for every row, and IN over one
     * selects whatever the table holds (often because a when() branch did not apply).
     *
     * @throws InvalidArgumentException When such a condition is present
     */
    private function assertNoConditionMatchesEverything(string $statement, bool $positive): void
    {
        if (!$positive && $this->limitValue === 0) {
            throw new InvalidArgumentException(sprintf(
                '%s refused: a whereNotIn()/whereNotExists() subquery with limit(0) excludes nothing,'
                . ' so the condition matches every row.',
                $statement,
            ));
        }

        foreach ($this->wheres as $where) {
            $kind = $where['kind'] ?? null;
            $not = (bool) ($where['not'] ?? false);
            $query = $where['query'] ?? null;

            if ($kind === 'in' && ($where['values'] ?? []) === [] && $not === $positive) {
                throw new InvalidArgumentException(sprintf(
                    '%s refused: %s with an empty list makes the condition match every row.'
                    . ' Check why the list is empty first (often an empty result upstream); leave out the'
                    . ' condition only when the statement is meant to affect those rows.',
                    $statement,
                    $positive ? 'whereNotIn()/orWhereNotIn()' : 'whereIn() inside a NOT IN / NOT EXISTS subquery',
                ));
            }

            if (!$query instanceof self) {
                continue;
            }

            if ($kind === 'nested') {
                $query->assertNoConditionMatchesEverything($statement, $positive);
            } elseif ($kind === 'in_sub' || $kind === 'exists') {
                $subPositive = $not ? !$positive : $positive;

                if ($subPositive && $query->hasUnfilteredSelect()) {
                    throw new InvalidArgumentException(sprintf(
                        '%s refused: a %s subquery (or one of its union branches) without conditions does not'
                        . ' filter the rows to write. Check why the subquery has no condition first (often a'
                        . ' when() that did not apply); only for an intended full list add an explicit one'
                        . ' such as whereNotNull().',
                        $statement,
                        $kind === 'exists' ? 'whereExists()' : 'whereIn()',
                    ));
                }

                $query->assertNoConditionMatchesEverything($statement, $subPositive);
            }
        }

        foreach ($this->unions as $union) {
            $union->assertNoConditionMatchesEverything($statement, $positive);
        }
    }

    /**
     * Whether this SELECT or any of its union branches has no WHERE condition
     */
    private function hasUnfilteredSelect(): bool
    {
        if ($this->wheres === []) {
            return true;
        }

        foreach ($this->unions as $union) {
            if ($union->hasUnfilteredSelect()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add a basic comparison; a NULL value becomes IS NULL / IS NOT NULL
     *
     * @throws InvalidArgumentException When no value is given or the operator has no meaning against NULL
     */
    private function addBasicWhere(
        string $boolean,
        string $column,
        int $argumentCount,
        mixed $operatorOrValue,
        mixed $value,
    ): self {
        if ($argumentCount < 2) {
            throw new InvalidArgumentException(sprintf('where(\'%s\') needs a value to compare with.', $column));
        }

        if ($argumentCount === 2) {
            // Two arguments: where('column', $value)
            $operator = '=';
            $value = $operatorOrValue;
        } else {
            // Three arguments: where('column', '>', $value)
            if (!is_string($operatorOrValue)) {
                throw new InvalidArgumentException('The where() operator must be a string such as \'=\' or \'>\'.');
            }

            $operator = Grammar::operator($operatorOrValue);
        }

        if ($value === null && $operator !== '<=>') {
            if (!in_array($operator, ['=', '!=', '<>'], true)) {
                throw new InvalidArgumentException(sprintf(
                    'where(\'%s\', \'%s\', null) compares with NULL, which never matches. Check where the value'
                    . ' comes from first: a missing filter value should stop the query, not widen it. Use'
                    . ' whereNull()/whereNotNull() only to test the column for NULL on purpose.',
                    $column,
                    $operator,
                ));
            }

            $this->wheres[] = [
                'type' => $boolean,
                'kind' => 'null',
                'column' => $column,
                'not' => $operator !== '=',
            ];

            return $this;
        }

        $this->wheres[] = [
            'type' => $boolean,
            'kind' => 'basic',
            'column' => $column,
            'operator' => $operator,
            'value' => $value,
        ];

        return $this;
    }

    /**
     * Add WHERE conditions from array
     *
     * @param array<string, mixed>|array<array<mixed>> $conditions
     */
    private function whereArray(array $conditions): self
    {
        foreach (self::normaliseConditionArray($conditions) as $condition) {
            $this->where(...$condition);
        }

        return $this;
    }

    /**
     * Add OR WHERE conditions from array
     *
     * @param array<string, mixed>|array<array<mixed>> $conditions
     */
    private function orWhereArray(array $conditions): self
    {
        foreach (self::normaliseConditionArray($conditions) as $condition) {
            $this->orWhere(...$condition);
        }

        return $this;
    }

    /**
     * Turn a condition array into where() argument lists, rejecting every entry that cannot be used
     *
     * A dropped entry would widen the statement (an UPDATE or DELETE would hit more rows), so nothing is skipped.
     * All entries are checked before any condition is added.
     *
     * @param array<mixed> $conditions
     * @return list<array{0: string, 1: mixed, 2?: mixed}>
     * @throws InvalidArgumentException When the array is empty or an entry is not a usable condition
     */
    private static function normaliseConditionArray(array $conditions): array
    {
        if ($conditions === []) {
            throw new InvalidArgumentException('where() with an empty condition array adds no condition.');
        }

        $normalised = [];

        foreach ($conditions as $key => $value) {
            if (is_string($key)) {
                // Associative: 'column' => value
                $normalised[] = [$key, $value];

                continue;
            }

            // List entry: ['column', 'operator', value] or ['column', value]
            if (
                !is_array($value)
                || !array_is_list($value)
                || (count($value) !== 2 && count($value) !== 3)
                || !is_string($value[0])
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid where() condition at key %d: expected [column, value] or [column, operator, value].'
                    . ' A numeric column name used as an array key becomes an integer key in PHP;'
                    . ' use where(\'%d\', $value) for such a column.',
                    $key,
                    $key,
                ));
            }

            /** @var array{0: string, 1: mixed, 2?: mixed} $value */
            $normalised[] = $value;
        }

        return $normalised;
    }

    /**
     * Add WHERE IN with subquery
     */
    private function whereInSub(string $column, Closure $callback, string $boolean, bool $not): self
    {
        $subQuery = $this->newQuery();
        $callback($subQuery);

        $this->wheres[] = [
            'type' => $boolean,
            'kind' => 'in_sub',
            'column' => $column,
            'query' => $subQuery,
            'not' => $not,
        ];

        return $this;
    }

    /**
     * Add a JOIN clause
     */
    private function addJoin(
        string $type,
        string $table,
        string|Closure|null $firstOrClosure,
        ?string $operatorOrSecond,
        ?string $second,
    ): self {
        // Closure-based join with complex conditions
        if ($firstOrClosure instanceof Closure) {
            $join = new JoinClause($type, $table);
            $firstOrClosure($join);
            $this->joins[] = $join;

            return $this;
        }

        // Simple join
        if ($firstOrClosure !== null) {
            if ($second === null && $operatorOrSecond !== null) {
                $second = $operatorOrSecond;
                $operator = '=';
            } else {
                $operator = Grammar::operator($operatorOrSecond ?? '=');
            }

            $this->joins[] = [
                'type' => $type,
                'table' => $table,
                'first' => $firstOrClosure,
                'operator' => $operator,
                'second' => $second ?? '',
            ];
        }

        return $this;
    }

    /**
     * Execute the SELECT query
     */
    private function executeSelect(): PDOStatement
    {
        $sql = $this->buildSelectSql();

        return $this->executeQuery($sql, $this->bindings);
    }

    /**
     * Run a SELECT with its bindings and log it
     *
     * @param array<mixed> $bindings
     */
    private function executeQuery(string $sql, array $bindings): PDOStatement
    {
        $startTime = microtime(true);

        $stmt = $this->connection->executeWithoutReconnect(function () use ($sql, $bindings): PDOStatement {
            $stmt = $this->connection->getPdo()->prepare($sql);
            $stmt->execute($bindings);

            return $stmt;
        });

        $this->logQuery($sql, $bindings, microtime(true) - $startTime);

        return $stmt;
    }

    /**
     * Execute a statement and return affected rows
     */
    private function executeStatement(string $sql): int
    {
        $startTime = microtime(true);

        $affected = $this->connection->executeWithoutReconnect(function () use ($sql): int {
            $stmt = $this->connection->getPdo()->prepare($sql);
            $stmt->execute($this->bindings);

            return $stmt->rowCount();
        });

        $this->logQuery($sql, $this->bindings, microtime(true) - $startTime);

        return $affected;
    }

    /**
     * Build the SELECT SQL
     */
    private function buildSelectSql(): string
    {
        $this->bindings = [];
        $occurrences = [];

        foreach ($this->columns as $column) {
            $occurrence = $occurrences[$column] = ($occurrences[$column] ?? -1) + 1;
            $this->bindings = array_merge($this->bindings, $this->selectBindings[$column][$occurrence] ?? []);
        }

        $sql = 'SELECT ';

        if ($this->distinct) {
            $sql .= 'DISTINCT ';
        }

        $sql .= implode(', ', $this->columns);
        $sql .= ' FROM ' . Grammar::table($this->table);
        $sql .= $this->buildJoinsClause();
        $sql .= $this->buildWhereClause();
        $sql .= $this->buildGroupByClause();
        $sql .= $this->buildOrderByClause();
        $sql .= $this->buildLimitClause();
        $sql .= $this->buildUnionsClause();

        return $sql;
    }

    /**
     * Build the UPDATE SQL
     *
     * @param array<string, mixed> $values
     */
    private function buildUpdateSql(array $values): string
    {
        $this->bindings = [];

        $sets = [];
        foreach ($values as $column => $value) {
            $sets[] = Grammar::column((string) $column) . ' = ?';
            $this->bindings[] = $value;
        }

        $sql = 'UPDATE ' . Grammar::table($this->table);
        $sql .= ' SET ' . implode(', ', $sets);
        $sql .= $this->buildWhereClause();

        return $sql;
    }

    /**
     * Build the DELETE SQL
     */
    private function buildDeleteSql(): string
    {
        $this->bindings = [];

        $sql = 'DELETE FROM ' . Grammar::table($this->table, false);
        $sql .= $this->buildWhereClause();

        return $sql;
    }

    /**
     * Build the INSERT SQL
     *
     * @param array<string, mixed> $values
     */
    private function buildInsertSql(array $values): string
    {
        $this->bindings = [];

        $columns = array_keys($values);
        $placeholders = array_fill(0, count($values), '?');
        $this->bindings = array_values($values);

        $quotedColumns = array_map(
            static fn (int|string $column): string => Grammar::column((string) $column),
            $columns,
        );

        $sql = 'INSERT INTO ' . Grammar::table($this->table, false);
        $sql .= ' (' . implode(', ', $quotedColumns) . ')';
        $sql .= ' VALUES (' . implode(', ', $placeholders) . ')';

        return $sql;
    }

    /**
     * Build the JOINs clause
     */
    private function buildJoinsClause(): string
    {
        if (empty($this->joins)) {
            return '';
        }

        $sql = '';
        foreach ($this->joins as $join) {
            if ($join instanceof JoinClause) {
                $sql .= $this->buildComplexJoin($join);
            } else {
                $sql .= sprintf(
                    ' %s JOIN %s ON %s %s %s',
                    Grammar::joinType($join['type']),
                    Grammar::table($join['table']),
                    Grammar::column($join['first']),
                    Grammar::operator($join['operator']),
                    Grammar::column($join['second']),
                );
            }
        }

        return $sql;
    }

    /**
     * Build a complex join with multiple conditions
     */
    private function buildComplexJoin(JoinClause $join): string
    {
        $sql = sprintf(
            ' %s JOIN %s ON ',
            Grammar::joinType($join->getType()),
            Grammar::table($join->getTable()),
        );

        $conditions = $join->getConditions();
        $first = true;

        foreach ($conditions as $condition) {
            if (!$first) {
                $sql .= ' ' . $condition['type'] . ' ';
            }
            $first = false;

            if ($condition['isColumn']) {
                $sql .= sprintf(
                    '%s %s %s',
                    Grammar::column($condition['first']),
                    Grammar::operator($condition['operator']),
                    Grammar::column($condition['second'] ?? ''),
                );
            } elseif ($condition['operator'] === 'IS NULL' || $condition['operator'] === 'IS NOT NULL') {
                $sql .= sprintf('%s %s', Grammar::column($condition['first']), $condition['operator']);
            } else {
                $sql .= sprintf(
                    '%s %s ?',
                    Grammar::column($condition['first']),
                    Grammar::operator($condition['operator']),
                );
            }
        }

        // Add join bindings
        $this->bindings = array_merge($this->bindings, $join->getBindings());

        return $sql;
    }

    /**
     * Build the WHERE clause
     */
    private function buildWhereClause(): string
    {
        if (empty($this->wheres)) {
            return '';
        }

        $sql = ' WHERE ';
        $first = true;

        foreach ($this->wheres as $where) {
            if (!$first) {
                $type = is_string($where['type'] ?? null) ? $where['type'] : 'AND';
                $sql .= ' ' . $type . ' ';
            }
            $first = false;

            $sql .= $this->buildWhereCondition($where);
        }

        return $sql;
    }

    /**
     * Build a single WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildWhereCondition(array $where): string
    {
        $kind = isset($where['kind']) && is_string($where['kind']) ? $where['kind'] : 'basic';

        return match ($kind) {
            'basic' => $this->buildBasicWhere($where),
            'column' => $this->buildColumnWhere($where),
            'in' => $this->buildInWhere($where),
            'in_sub' => $this->buildInSubWhere($where),
            'null' => $this->buildNullWhere($where),
            'between' => $this->buildBetweenWhere($where),
            'exists' => $this->buildExistsWhere($where),
            'nested' => $this->buildNestedWhere($where),
            'raw' => $this->buildRawWhere($where),
            default => '',
        };
    }

    /**
     * Build basic WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildBasicWhere(array $where): string
    {
        $columnValue = $where['column'] ?? '';
        $column = Grammar::column(is_string($columnValue) ? $columnValue : '');
        $operator = Grammar::operator(is_string($where['operator'] ?? null) ? $where['operator'] : '=');
        $this->bindings[] = $where['value'] ?? null;

        return "{$column} {$operator} ?";
    }

    /**
     * Build column comparison WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildColumnWhere(array $where): string
    {
        $firstValue = $where['first'] ?? '';
        $secondValue = $where['second'] ?? '';
        $first = Grammar::column(is_string($firstValue) ? $firstValue : '');
        $second = Grammar::column(is_string($secondValue) ? $secondValue : '');
        $operator = Grammar::operator(is_string($where['operator'] ?? null) ? $where['operator'] : '=');

        return "{$first} {$operator} {$second}";
    }

    /**
     * Build IN WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildInWhere(array $where): string
    {
        $columnValue = $where['column'] ?? '';
        $column = Grammar::column(is_string($columnValue) ? $columnValue : '');
        $values = is_array($where['values'] ?? null) ? $where['values'] : [];
        $not = (bool) ($where['not'] ?? false);
        $operator = $not ? 'NOT IN' : 'IN';

        if (empty($values)) {
            return $not ? '1 = 1' : '1 = 0';
        }

        // Positional placeholders need a list: string keys would make PDO expect named parameters
        $values = array_values($values);
        $placeholders = array_fill(0, count($values), '?');
        $this->bindings = array_merge($this->bindings, $values);

        return "{$column} {$operator} (" . implode(', ', $placeholders) . ')';
    }

    /**
     * Build IN subquery WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildInSubWhere(array $where): string
    {
        $columnValue = $where['column'] ?? '';
        $column = Grammar::column(is_string($columnValue) ? $columnValue : '');
        /** @var self $subQuery */
        $subQuery = $where['query'];
        $not = (bool) ($where['not'] ?? false);
        $operator = $not ? 'NOT IN' : 'IN';

        $subSql = $subQuery->toSql();
        $this->bindings = array_merge($this->bindings, $subQuery->bindings);

        return "{$column} {$operator} ({$subSql})";
    }

    /**
     * Build NULL WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildNullWhere(array $where): string
    {
        $columnValue = $where['column'] ?? '';
        $column = Grammar::column(is_string($columnValue) ? $columnValue : '');
        $not = (bool) ($where['not'] ?? false);
        $operator = $not ? 'IS NOT NULL' : 'IS NULL';

        return "{$column} {$operator}";
    }

    /**
     * Build BETWEEN WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildBetweenWhere(array $where): string
    {
        $columnValue = $where['column'] ?? '';
        $column = Grammar::column(is_string($columnValue) ? $columnValue : '');
        $values = is_array($where['values'] ?? null) ? $where['values'] : [null, null];
        $not = (bool) ($where['not'] ?? false);
        $operator = $not ? 'NOT BETWEEN' : 'BETWEEN';

        $this->bindings[] = $values[0] ?? null;
        $this->bindings[] = $values[1] ?? null;

        return "{$column} {$operator} ? AND ?";
    }

    /**
     * Build EXISTS WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildExistsWhere(array $where): string
    {
        /** @var self $subQuery */
        $subQuery = $where['query'];
        $not = (bool) ($where['not'] ?? false);
        $operator = $not ? 'NOT EXISTS' : 'EXISTS';

        $subSql = $subQuery->toSql();
        $this->bindings = array_merge($this->bindings, $subQuery->bindings);

        return "{$operator} ({$subSql})";
    }

    /**
     * Build nested WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildNestedWhere(array $where): string
    {
        /** @var self $query */
        $query = $where['query'];

        // Temporarily build the nested wheres
        $nestedBindings = [];
        $nestedSql = '';
        $first = true;

        foreach ($query->wheres as $nestedWhere) {
            if (!$first) {
                $type = is_string($nestedWhere['type'] ?? null) ? $nestedWhere['type'] : 'AND';
                $nestedSql .= ' ' . $type . ' ';
            }
            $first = false;

            // Build each nested condition
            $query->bindings = [];
            $conditionSql = $query->buildWhereCondition($nestedWhere);
            $nestedSql .= $conditionSql;
            $nestedBindings = array_merge($nestedBindings, $query->bindings);
        }

        $this->bindings = array_merge($this->bindings, $nestedBindings);

        return '(' . $nestedSql . ')';
    }

    /**
     * Build raw WHERE condition
     *
     * @param array<string, mixed> $where
     */
    private function buildRawWhere(array $where): string
    {
        $bindings = is_array($where['bindings'] ?? null) ? $where['bindings'] : [];
        $this->bindings = array_merge($this->bindings, $bindings);

        $sql = $where['sql'] ?? '';

        // Parenthesized so a top-level OR in the expression cannot escape the conditions around it
        return is_string($sql) && $sql !== '' ? '(' . $sql . ')' : '';
    }

    /**
     * Build the GROUP BY clause
     */
    private function buildGroupByClause(): string
    {
        if (empty($this->groupBy)) {
            return '';
        }

        return ' GROUP BY ' . implode(', ', $this->groupBy);
    }

    /**
     * Build the ORDER BY clause
     */
    private function buildOrderByClause(): string
    {
        if (empty($this->orderBy)) {
            return '';
        }

        return ' ORDER BY ' . implode(', ', $this->orderBy);
    }

    /**
     * Build the LIMIT clause
     */
    private function buildLimitClause(): string
    {
        $sql = '';

        if ($this->limitValue !== null) {
            $sql .= ' LIMIT ' . $this->limitValue;
        }

        if ($this->offsetValue !== null) {
            $sql .= ' OFFSET ' . $this->offsetValue;
        }

        return $sql;
    }

    /**
     * Build the UNION clause
     */
    private function buildUnionsClause(): string
    {
        if (empty($this->unions)) {
            return '';
        }

        $sql = '';
        foreach ($this->unions as $index => $union) {
            $unionType = ($this->unionAll[$index] ?? false) ? 'UNION ALL' : 'UNION';
            $sql .= ' ' . $unionType . ' ' . $union->toSql();
            $this->bindings = array_merge($this->bindings, $union->bindings);
        }

        return $sql;
    }

    /**
     * Log a query
     *
     * @param array<mixed> $bindings
     */
    private function logQuery(string $sql, array $bindings, float $duration): void
    {
        $this->logger?->log($sql, $bindings, $duration);
    }
}

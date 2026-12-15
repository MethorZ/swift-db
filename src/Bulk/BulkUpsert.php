<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Bulk;

use MethorZ\SwiftDb\Query\Grammar;

/**
 * High-performance bulk upsert (INSERT ... ON DUPLICATE KEY UPDATE)
 *
 * Builds multi-row INSERT with ON DUPLICATE KEY UPDATE, naming the new rows with a row alias (MySQL 8.0.19+) instead
 * of the VALUES() function, which MySQL deprecated in 8.0.20:
 * INSERT INTO table (a, b, c) VALUES (1, 2, 3), (4, 5, 6) AS swiftdb_new
 * ON DUPLICATE KEY UPDATE b = swiftdb_new.b, c = swiftdb_new.c
 *
 * Column names are always quoted. Update expressions passed to updateColumn() or as [column => expression] to
 * onDuplicateKeyUpdate() are raw SQL: never build them from untrusted input. They read the new row through
 * ROW_ALIAS (`swiftdb_new`.`column`); VALUES() still works on MySQL 8.4 but is deprecated. Because of the alias, a
 * column of the inserted rows must be qualified with the table name where an expression reads its current value
 * (`table`.`stock` + `swiftdb_new`.`stock`): unqualified it is ambiguous and MySQL refuses the statement.
 */
final class BulkUpsert extends BulkInsert
{
    /**
     * Alias of the rows being inserted, usable in update expressions as `swiftdb_new`.`column`
     */
    public const string ROW_ALIAS = 'swiftdb_new';

    /**
     * Columns to update on duplicate key
     *
     * @var array<string, string> [columnName => expression]
     */
    protected array $updateColumns = [];

    /**
     * Set columns to update on duplicate key
     *
     * List entries are column names and are quoted. Values under string keys are raw SQL expressions inserted
     * unchanged: never pass request data there.
     *
     * @param array<int|string, string> $columns Column names or [column => expression]; expressions are raw SQL
     */
    public function onDuplicateKeyUpdate(array $columns): self
    {
        foreach ($columns as $key => $value) {
            if (is_int($key)) {
                // Simple column: take the value of the new row
                $this->updateColumns[$value] = self::newValue($value);
            } else {
                // Custom expression: column => expression
                $this->updateColumns[$key] = $value;
            }
        }

        return $this;
    }

    /**
     * Add a column to update with a custom expression
     *
     * The expression is inserted into the SQL unchanged: never pass untrusted input.
     */
    public function updateColumn(string $column, string $expression): self
    {
        $this->updateColumns[$column] = $expression;

        return $this;
    }

    /**
     * Update column by adding the value of the new row to it
     */
    public function incrementOnDuplicate(string $column): self
    {
        // With a row alias an unqualified column name is ambiguous (the alias has the same column): qualify the old one
        $current = Grammar::quoteName($this->table) . '.' . Grammar::quoteName($column);
        $this->updateColumns[$column] = $current . ' + ' . self::newValue($column);

        return $this;
    }

    /**
     * Set updated_at to NOW() on duplicate
     */
    public function touchUpdatedOnDuplicate(string $column = 'updated_at'): self
    {
        $this->updateColumns[$column] = 'NOW()';

        return $this;
    }

    /**
     * Build the INSERT ... ON DUPLICATE KEY UPDATE SQL
     */
    protected function buildSql(): string
    {
        $sql = parent::buildSql();

        if (!empty($this->updateColumns)) {
            $updates = [];
            foreach ($this->updateColumns as $column => $expression) {
                $updates[] = Grammar::quoteName((string) $column) . " = {$expression}";
            }
            $sql .= ' AS ' . Grammar::quoteName(self::ROW_ALIAS);
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        }

        return $sql;
    }

    /**
     * The value of $column in the row being inserted
     */
    private static function newValue(string $column): string
    {
        return Grammar::quoteName(self::ROW_ALIAS) . '.' . Grammar::quoteName($column);
    }
}

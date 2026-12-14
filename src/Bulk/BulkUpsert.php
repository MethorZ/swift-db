<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Bulk;

use MethorZ\SwiftDb\Query\Grammar;

/**
 * High-performance bulk upsert (INSERT ... ON DUPLICATE KEY UPDATE)
 *
 * Builds multi-row INSERT with ON DUPLICATE KEY UPDATE:
 * INSERT INTO table (a, b, c) VALUES (1, 2, 3), (4, 5, 6)
 * ON DUPLICATE KEY UPDATE b = VALUES(b), c = VALUES(c)
 *
 * Column names are always quoted. Update expressions passed to updateColumn() or as [column => expression] to
 * onDuplicateKeyUpdate() are raw SQL: never build them from untrusted input.
 */
final class BulkUpsert extends BulkInsert
{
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
                // Simple column: use VALUES(column)
                $this->updateColumns[$value] = 'VALUES(' . Grammar::quoteName($value) . ')';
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
     * Update column by incrementing its value
     */
    public function incrementOnDuplicate(string $column): self
    {
        $quoted = Grammar::quoteName($column);
        $this->updateColumns[$column] = "{$quoted} + VALUES({$quoted})";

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
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        }

        return $sql;
    }
}

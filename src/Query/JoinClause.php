<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Query;

use InvalidArgumentException;

/**
 * Join clause builder for complex join conditions
 *
 * The join type and operators are validated against allowlists; table and column names are validated and quoted
 * when the query builder compiles the join.
 */
final class JoinClause
{
    private string $type;

    private string $table;

    /**
     * @var array<array{type: string, first: string, operator: string, second: string|null, isColumn: bool}>
     */
    private array $conditions = [];

    /**
     * @var array<mixed>
     */
    private array $bindings = [];

    /**
     * @throws InvalidArgumentException When the join type is not INNER, LEFT or RIGHT
     */
    public function __construct(string $type, string $table)
    {
        $this->type = Grammar::joinType($type);
        $this->table = $table;
    }

    /**
     * Add an ON condition (column = column)
     */
    public function on(string $first, string $operatorOrSecond, ?string $second = null): self
    {
        if ($second === null) {
            $second = $operatorOrSecond;
            $operator = '=';
        } else {
            $operator = Grammar::operator($operatorOrSecond);
        }

        $this->conditions[] = [
            'type' => 'AND',
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
            'isColumn' => true,
        ];

        return $this;
    }

    /**
     * Add an OR ON condition
     */
    public function orOn(string $first, string $operatorOrSecond, ?string $second = null): self
    {
        if ($second === null) {
            $second = $operatorOrSecond;
            $operator = '=';
        } else {
            $operator = Grammar::operator($operatorOrSecond);
        }

        $this->conditions[] = [
            'type' => 'OR',
            'first' => $first,
            'operator' => $operator,
            'second' => $second,
            'isColumn' => true,
        ];

        return $this;
    }

    /**
     * Add a WHERE condition to the join (column = value; a null value gives IS NULL / IS NOT NULL)
     *
     * @throws InvalidArgumentException When no value is given or the operator has no meaning against NULL
     */
    public function where(string $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, func_num_args(), $operatorOrValue, $value);
    }

    /**
     * Add an OR WHERE condition to the join
     *
     * @throws InvalidArgumentException When no value is given or the operator has no meaning against NULL
     */
    public function orWhere(string $column, mixed $operatorOrValue = null, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, func_num_args(), $operatorOrValue, $value);
    }

    /**
     * Add a WHERE NULL condition
     */
    public function whereNull(string $column): self
    {
        $this->conditions[] = [
            'type' => 'AND',
            'first' => $column,
            'operator' => 'IS NULL',
            'second' => null,
            'isColumn' => false,
        ];

        return $this;
    }

    /**
     * Add a WHERE NOT NULL condition
     */
    public function whereNotNull(string $column): self
    {
        $this->conditions[] = [
            'type' => 'AND',
            'first' => $column,
            'operator' => 'IS NOT NULL',
            'second' => null,
            'isColumn' => false,
        ];

        return $this;
    }

    /**
     * Get the join type
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Get the table name
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Get the conditions
     *
     * @return array<array{type: string, first: string, operator: string, second: string|null, isColumn: bool}>
     */
    public function getConditions(): array
    {
        return $this->conditions;
    }

    /**
     * Get the bindings
     *
     * @return array<mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * Add a value condition; a NULL value becomes IS NULL / IS NOT NULL
     *
     * @throws InvalidArgumentException When no value is given or the operator has no meaning against NULL
     */
    private function addWhere(
        string $type,
        string $column,
        int $argumentCount,
        mixed $operatorOrValue,
        mixed $value,
    ): self {
        if ($argumentCount < 2) {
            throw new InvalidArgumentException(sprintf('Join where(\'%s\') needs a value to compare with.', $column));
        }

        if ($argumentCount === 2) {
            $operator = '=';
            $value = $operatorOrValue;
        } elseif (is_string($operatorOrValue)) {
            $operator = Grammar::operator($operatorOrValue);
        } else {
            throw new InvalidArgumentException('The join where() operator must be a string such as \'=\' or \'>\'.');
        }

        if ($value === null && $operator !== '<=>') {
            if (!in_array($operator, ['=', '!=', '<>'], true)) {
                throw new InvalidArgumentException(sprintf(
                    'Join where(\'%s\', \'%s\', null) compares with NULL, which never matches. Check where the'
                    . ' value comes from first: a missing filter value should stop the query, not widen it. Use'
                    . ' whereNull()/whereNotNull() only to test the column for NULL on purpose.',
                    $column,
                    $operator,
                ));
            }

            $this->conditions[] = [
                'type' => $type,
                'first' => $column,
                'operator' => $operator === '=' ? 'IS NULL' : 'IS NOT NULL',
                'second' => null,
                'isColumn' => false,
            ];

            return $this;
        }

        $this->conditions[] = [
            'type' => $type,
            'first' => $column,
            'operator' => $operator,
            'second' => null,
            'isColumn' => false,
        ];
        $this->bindings[] = $value;

        return $this;
    }
}

<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Query;

use InvalidArgumentException;

/**
 * Validates and quotes identifiers and SQL keywords for MySQL
 *
 * Every identifier, operator, sort direction and join type that reaches a SQL string goes through this class, so no
 * value passed in those positions can change the structure of a statement. SQL expressions are only accepted through
 * the explicit *Raw() methods of the query builder and BulkUpsert::updateColumn(), with one exception that has no
 * Raw in its name: BulkUpsert::onDuplicateKeyUpdate() inserts the values of string keys as raw SQL. Never pass
 * request data there.
 *
 * Quoting is safe only in a client character set in which a backtick cannot be part of a multi-byte character;
 * GuardedPdo refuses sessions in the others (ClientCharset).
 *
 * @internal
 */
final class Grammar
{
    /**
     * One identifier segment: a backtick-quoted name (doubled backticks inside) or an unquoted name made of letters,
     * marks, digits, `_`, `$` and `-`
     */
    private const SEGMENT = '(?:`(?:[^`\x00]|``)+`|[\p{L}\p{M}\p{N}_$\-]+)';

    /**
     * Only spaces and tabs are trimmed from identifiers: control characters such as NUL or newlines are rejected
     */
    private const BLANKS = " \t";

    private const RAW_HINT = 'Use selectRaw(), whereRaw(), orderByRaw() or groupByRaw() for SQL expressions '
        . 'and never pass untrusted input to them.';

    /**
     * Comparison operators accepted in where(), whereColumn() and join conditions
     */
    private const OPERATORS = [
        '=', '<', '>', '<=', '>=', '<>', '!=', '<=>',
        'LIKE', 'NOT LIKE', 'REGEXP', 'NOT REGEXP', 'RLIKE', 'NOT RLIKE',
    ];

    private const DIRECTIONS = ['ASC', 'DESC'];

    private const JOIN_TYPES = ['INNER', 'LEFT', 'RIGHT'];

    private function __construct()
    {
    }

    /**
     * Quote a column reference: column, table.column or schema.table.column
     *
     * With $allowStar, `*` and `table.*` are accepted as well.
     *
     * @throws InvalidArgumentException When the value is not a column reference
     */
    public static function column(string $column, bool $allowStar = false): string
    {
        $value = trim($column, self::BLANKS);

        if ($allowStar && $value === '*') {
            return '*';
        }

        if ($allowStar && str_ends_with($value, '.*')) {
            $quoted = self::reference(substr($value, 0, -2), 2);

            if ($quoted !== null) {
                return $quoted . '.*';
            }
        }

        return self::reference($value, 3) ?? throw new InvalidArgumentException(sprintf(
            'Invalid column reference %s: only column, table.column or schema.table.column is accepted. %s',
            self::describe($column),
            self::RAW_HINT,
        ));
    }

    /**
     * Quote one item of a select list: `*`, `table.*`, a column reference with an optional alias
     * (`column AS alias` or `column alias`) or an integer literal
     *
     * @throws InvalidArgumentException When the value is not a select item
     */
    public static function selectItem(string $item): string
    {
        $value = trim($item, self::BLANKS);

        if (preg_match('/^\d+$/D', $value) === 1) {
            return $value;
        }

        if ($value === '*' || str_ends_with($value, '.*') || self::reference($value, 3) !== null) {
            return self::column($value, true);
        }

        return self::aliased($value, 3) ?? throw new InvalidArgumentException(sprintf(
            'Invalid select column %s: only *, table.*, a column reference with an optional alias '
            . '(column AS alias) or an integer literal is accepted. %s',
            self::describe($item),
            self::RAW_HINT,
        ));
    }

    /**
     * Quote a table reference: table or schema.table, with an optional alias when $allowAlias is true
     *
     * @throws InvalidArgumentException When the value is not a table reference
     */
    public static function table(string $table, bool $allowAlias = true): string
    {
        $value = trim($table, self::BLANKS);
        $quoted = self::reference($value, 2);

        if ($quoted !== null) {
            return $quoted;
        }

        if ($allowAlias) {
            $aliased = self::aliased($value, 2);

            if ($aliased !== null) {
                return $aliased;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Invalid table reference %s: only table or schema.table%s is accepted.',
            self::describe($table),
            $allowAlias ? ' with an optional alias' : '',
        ));
    }

    /**
     * Quote a single, unqualified identifier such as an alias
     *
     * @throws InvalidArgumentException When the value is not a single identifier
     */
    public static function identifier(string $identifier): string
    {
        return self::reference(trim($identifier, self::BLANKS), 1) ?? throw new InvalidArgumentException(sprintf(
            'Invalid identifier %s: only a single unqualified name is accepted.',
            self::describe($identifier),
        ));
    }

    /**
     * Quote any name as exactly one identifier, escaping backticks
     *
     * Unlike column(), dots and spaces are kept as part of the name. Used where the value is always one name
     * (bulk and repository column names), so existing names keep working unchanged.
     *
     * @throws InvalidArgumentException When the name is empty or contains a NUL byte
     */
    public static function quoteName(string $name): string
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException(sprintf('Invalid identifier %s.', self::describe($name)));
        }

        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Normalise a comparison operator against the allowlist
     *
     * @throws InvalidArgumentException When the operator is not allowed
     */
    public static function operator(string $operator): string
    {
        $normalised = strtoupper((string) preg_replace('/\s+/', ' ', trim($operator)));

        if (!in_array($normalised, self::OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid operator %s: allowed are %s. Use whereIn(), whereNull(), whereBetween() or whereRaw() '
                . 'for other conditions.',
                self::describe($operator),
                implode(', ', self::OPERATORS),
            ));
        }

        return $normalised;
    }

    /**
     * Normalise a sort direction to ASC or DESC
     *
     * @throws InvalidArgumentException When the direction is neither ASC nor DESC
     */
    public static function direction(string $direction): string
    {
        $normalised = strtoupper(trim($direction));

        if (!in_array($normalised, self::DIRECTIONS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid sort direction %s: only ASC or DESC is accepted. Use orderByRaw() for sort expressions.',
                self::describe($direction),
            ));
        }

        return $normalised;
    }

    /**
     * Normalise a join type to INNER, LEFT or RIGHT
     *
     * @throws InvalidArgumentException When the join type is not allowed
     */
    public static function joinType(string $type): string
    {
        $normalised = strtoupper(trim($type));

        if (!in_array($normalised, self::JOIN_TYPES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid join type %s: only INNER, LEFT or RIGHT is accepted.',
                self::describe($type),
            ));
        }

        return $normalised;
    }

    /**
     * Quote a dotted reference of at most $maxSegments segments, or return null when the value is not one
     */
    private static function reference(string $value, int $maxSegments): ?string
    {
        $pattern = sprintf('/^%1$s(?:\.%1$s){0,%2$d}$/Du', self::SEGMENT, $maxSegments - 1);

        if (preg_match($pattern, $value) !== 1) {
            return null;
        }

        if (preg_match_all('/' . self::SEGMENT . '/u', $value, $matches) === false) {
            return null;
        }

        $quoted = [];
        foreach ($matches[0] as $segment) {
            $quoted[] = self::quoteSegment($segment);
        }

        return count($quoted) > 0 ? implode('.', $quoted) : null;
    }

    /**
     * Quote `reference [AS] alias`, or return null when the value does not have that shape
     */
    private static function aliased(string $value, int $maxSegments): ?string
    {
        $pattern = '/^(?<ref>.+?)\s+(?:AS\s+)?(?<alias>' . self::SEGMENT . ')$/Diu';

        if (preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        $reference = self::reference($matches['ref'], $maxSegments);

        if ($reference === null) {
            return null;
        }

        return $reference . ' AS ' . self::quoteSegment($matches['alias']);
    }

    private static function quoteSegment(string $segment): string
    {
        if (strlen($segment) >= 2 && $segment[0] === '`') {
            $segment = str_replace('``', '`', substr($segment, 1, -1));
        }

        return self::quoteName($segment);
    }

    private static function describe(string $value): string
    {
        $shown = strlen($value) > 100 ? substr($value, 0, 100) . '...' : $value;

        return (string) json_encode(
            $shown,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}

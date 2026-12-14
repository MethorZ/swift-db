<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

/**
 * Client character sets in which SwiftDb's identifier quoting is not safe, and the statements that can switch to one
 *
 * In big5, cp932, gb18030, gbk and sjis the bytes 0x5C (backslash) and 0x60 (backtick) can be the second byte of a
 * multi-byte character. The server reads statements in the session's client character set, so there a character
 * can swallow the backtick that closes a quoted identifier and the rest of the identifier is read as SQL.
 *
 * @internal
 */
final class ClientCharset
{
    public const UNSAFE = ['big5', 'cp932', 'gb18030', 'gbk', 'sjis'];

    /**
     * Statement types that cannot change the client character set
     *
     * Whatever is not listed (SET, EXECUTE, statements not known here) is checked, so a spelling nobody thought of
     * fails toward checking. CALL is listed because the server restores the client character set when a stored
     * procedure returns. PREPARE only parses the statement; its EXECUTE is checked.
     */
    private const SAFE_VERBS = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WITH', 'VALUES', 'TABLE', 'DO',
        'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'ANALYZE', 'CHECK', 'CHECKSUM', 'OPTIMIZE', 'REPAIR',
        'START', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'XA', 'LOCK', 'UNLOCK',
        'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'LOAD', 'CALL', 'PREPARE', 'DEALLOCATE',
    ];

    /**
     * How the server reads quotes in SQL modes other than the default, which reads a backslash as an escape in both
     * '...' and "...": [backslash escapes in '...', backslash escapes in "..."]
     *
     * NO_BACKSLASH_ESCAPES (also with ANSI_QUOTES); ANSI_QUOTES alone ("..." is an identifier, in which a backslash
     * is an ordinary character).
     */
    private const OTHER_QUOTE_MODES = [[false, false], [true, false]];

    private const ONE_STATEMENT = 1;

    private const SEVERAL_STATEMENTS = 2;

    /**
     * May be one statement or several, depending on the session (SQL mode, client character set)
     */
    private const UNCLEAR = 3;

    private function __construct()
    {
    }

    public static function isUnsafe(string $charset): bool
    {
        return in_array(strtolower(trim($charset)), self::UNSAFE, true);
    }

    /**
     * False only when the statement clearly cannot change the client character set
     *
     * That is a single statement of a listed type without an executable comment anywhere. True for SET, EXECUTE,
     * unknown or unreadable statements, executable comments and text that is, or may be, several statements.
     */
    public static function mayChange(?string $sql): bool
    {
        if ($sql === null) {
            return false;
        }

        if (str_contains($sql, '/*!')) {
            // An executable comment runs as SQL wherever it stands
            return true;
        }

        return !self::isListedType($sql) || self::hasMultipleStatements($sql);
    }

    /**
     * True when the text holds, or may hold, more than one statement: a semicolon outside quotes and comments that
     * is followed by more than whitespace and comments
     *
     * The text is read with each way the server may read quotes (default and OTHER_QUOTE_MODES), since the SQL mode
     * of the session is not known here. Where it is one statement in one reading and several in another, where the
     * end of a comment depends on the client character set (-- followed by a byte of 0x80 or above), or where a NUL
     * byte comes before a semicolon, it counts as several.
     */
    public static function hasMultipleStatements(string $sql): bool
    {
        return self::statementCount($sql) !== self::ONE_STATEMENT;
    }

    /**
     * True when the check of a statement for which mayChange() is true may wait until before the next statement
     *
     * That is a statement of a listed type without an executable comment whose text is one statement or several
     * depending on how the session reads it (for example a quoted string with a backslash before a quote and a
     * semicolon after it). Checking it at once would make lastInsertId() report the check query. Whatever that text
     * may have switched is still refused before the next statement runs.
     */
    public static function checkCanWait(string $sql): bool
    {
        return !str_contains($sql, '/*!') && self::isListedType($sql) && self::statementCount($sql) === self::UNCLEAR;
    }

    private static function isListedType(string $sql): bool
    {
        $verb = SqlInspector::verb($sql);

        return $verb !== null && in_array($verb, self::SAFE_VERBS, true);
    }

    /**
     * ONE_STATEMENT, SEVERAL_STATEMENTS or UNCLEAR
     */
    private static function statementCount(string $sql): int
    {
        $nul = strpos($sql, "\0");

        if ($nul !== false && str_contains(substr($sql, $nul), ';')) {
            // How the server reads a NUL byte inside a comment or string is not relied on
            return self::UNCLEAR;
        }

        $count = self::scan($sql, true, true);

        foreach (self::OTHER_QUOTE_MODES as [$backslashInSingle, $backslashInDouble]) {
            if (self::scan($sql, $backslashInSingle, $backslashInDouble) !== $count) {
                return self::UNCLEAR;
            }
        }

        return $count;
    }

    /**
     * Reads the text with one way of reading quotes: ONE_STATEMENT, SEVERAL_STATEMENTS or UNCLEAR
     */
    private static function scan(string $sql, bool $backslashInSingle, bool $backslashInDouble): int
    {
        $length = strlen($sql);
        $unclearFrom = null;
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $backslash = $char === "'" ? $backslashInSingle : ($char === '"' && $backslashInDouble);
                $i = self::quoteEnd($sql, $i, $backslash);

                continue;
            }

            if (substr($sql, $i, 3) === '/*!') {
                // The content of an executable comment is read as SQL
                $i += 3;

                continue;
            }

            if (SqlInspector::lineCommentAt($sql, $i) === null) {
                // A comment in some client character sets, SQL in others: read on as SQL, any later ; counts
                $unclearFrom ??= $i;
                $i += 2;

                continue;
            }

            $comment = self::commentEnd($sql, $i);

            if ($comment !== null) {
                $i = $comment;

                continue;
            }

            if ($char === ';') {
                if ($unclearFrom !== null) {
                    return self::UNCLEAR;
                }

                return self::hasStatementAfter($sql, $i + 1) ? self::SEVERAL_STATEMENTS : self::ONE_STATEMENT;
            }

            $i++;
        }

        return $unclearFrom !== null && str_contains(substr($sql, $unclearFrom), ';')
            ? self::UNCLEAR
            : self::ONE_STATEMENT;
    }

    /**
     * Offset after the quote that closes the one at $start (doubled quotes, and with $backslash backslash escapes,
     * stay inside)
     */
    private static function quoteEnd(string $sql, int $start, bool $backslash): int
    {
        $quote = $sql[$start];
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($backslash && $sql[$i] === '\\') {
                $i += 2;

                continue;
            }

            if ($sql[$i] === $quote) {
                if ($i + 1 >= $length || $sql[$i + 1] !== $quote) {
                    return $i + 1;
                }

                $i += 2;

                continue;
            }

            $i++;
        }

        return $length;
    }

    /**
     * Offset after the comment that starts at $offset, null when none starts there (an executable comment is SQL,
     * and so is -- followed by a byte of 0x80 or above)
     */
    private static function commentEnd(string $sql, int $offset): ?int
    {
        if (substr($sql, $offset, 2) === '/*' && substr($sql, $offset, 3) !== '/*!') {
            $end = strpos($sql, '*/', $offset + 2);

            return $end === false ? strlen($sql) : $end + 2;
        }

        if (SqlInspector::lineCommentAt($sql, $offset) === true) {
            $end = strpos($sql, "\n", $offset);

            return $end === false ? strlen($sql) : $end + 1;
        }

        return null;
    }

    private static function hasStatementAfter(string $sql, int $offset): bool
    {
        $length = strlen($sql);
        $i = $offset;

        while ($i < $length) {
            if (ctype_space($sql[$i])) {
                $i++;

                continue;
            }

            $comment = self::commentEnd($sql, $i);

            if ($comment === null) {
                return true;
            }

            $i = $comment;
        }

        return false;
    }
}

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
     * unknown or unreadable statements, executable comments and several statements in one string.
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

        $verb = SqlInspector::verb($sql);

        return $verb === null || !in_array($verb, self::SAFE_VERBS, true) || self::hasMultipleStatements($sql);
    }

    /**
     * True when the text holds more than one statement: a semicolon outside quotes and comments followed by more
     * than whitespace and comments
     *
     * Whether a backslash escapes a quote depends on the session's sql_mode (NO_BACKSLASH_ESCAPES), so after a
     * quoted string with a backslash any later semicolon counts.
     */
    public static function hasMultipleStatements(string $sql): bool
    {
        $length = strlen($sql);
        $ambiguousFrom = null;
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $end = self::quoteEnd($sql, $i, $char);

                if ($char !== '`' && $ambiguousFrom === null && str_contains(substr($sql, $i, $end - $i), '\\')) {
                    $ambiguousFrom = $i;
                }

                $i = $end;

                continue;
            }

            $comment = self::commentEnd($sql, $i);

            if ($comment !== null) {
                $i = $comment;

                continue;
            }

            if ($char === ';') {
                return $ambiguousFrom !== null || self::hasStatementAfter($sql, $i + 1);
            }

            $i++;
        }

        return $ambiguousFrom !== null && str_contains(substr($sql, $ambiguousFrom), ';');
    }

    /**
     * Offset after the quote that closes the one at $start (doubled quotes and backslash escapes stay inside)
     */
    private static function quoteEnd(string $sql, int $start, string $quote): int
    {
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($sql[$i] === '\\' && $quote !== '`') {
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
     * Offset after the comment that starts at $offset, null when none starts there
     */
    private static function commentEnd(string $sql, int $offset): ?int
    {
        if (substr($sql, $offset, 2) === '/*') {
            $end = strpos($sql, '*/', $offset + 2);

            return $end === false ? strlen($sql) : $end + 2;
        }

        if ($sql[$offset] === '#' || preg_match('/\G--(\s|$)/', $sql, $match, 0, $offset) === 1) {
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

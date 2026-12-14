<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

/**
 * Reads what a statement can do to the transaction from its leading keyword
 *
 * Deliberately conservative: anything it does not recognise counts as "may commit".
 *
 * @internal
 */
final class SqlInspector
{
    /**
     * Statements that can never commit a transaction (stored functions and triggers cannot commit either)
     */
    private const NON_COMMITTING_VERBS = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WITH', 'VALUES', 'TABLE', 'DO',
        'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'ROLLBACK', 'SAVEPOINT', 'RELEASE',
    ];

    /**
     * Statements that only read
     */
    private const READ_VERBS = ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'TABLE', 'VALUES'];

    /**
     * Inside a read, these write (INTO OUTFILE/DUMPFILE/@variable, EXPLAIN ANALYZE runs the statement) or change
     * session state (named locks)
     */
    private const SIDE_EFFECT_PATTERN = '/\bINTO\b|\bANALYZE\b|\b(GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS)\s*\(/i';

    private function __construct()
    {
    }

    /**
     * True only for a statement that clearly only reads, so repeating it after a lost reply changes nothing;
     * fail-closed: anything else (writes, CALL, SET, DO, WITH, unreadable statements) is false
     */
    public static function isRetryableRead(?string $sql): bool
    {
        $verb = self::verb($sql);

        return $sql !== null
            && $verb !== null
            && in_array($verb, self::READ_VERBS, true)
            && preg_match(self::SIDE_EFFECT_PATTERN, $sql) !== 1;
    }

    /**
     * True only when the statement cannot commit; unknown statements (null, COMMIT, DDL, CALL, SET ...) may
     */
    public static function cannotCommit(?string $sql): bool
    {
        $verb = self::verb($sql);

        return $verb !== null && in_array($verb, self::NON_COMMITTING_VERBS, true);
    }

    /**
     * A plain ROLLBACK of the whole transaction (not ROLLBACK TO SAVEPOINT)
     */
    public static function isRollback(?string $sql): bool
    {
        $body = self::body($sql);

        return $body !== null
            && preg_match('/^ROLLBACK(\s+WORK)?(\s+AND\s+(NO\s+)?CHAIN)?(\s+(NO\s+)?RELEASE)?\s*;?\s*$/i', $body) === 1;
    }

    /**
     * Starts or ends a transaction: START TRANSACTION, BEGIN, COMMIT, ROLLBACK
     */
    public static function isTransactionBoundary(?string $sql): bool
    {
        $verb = self::verb($sql);

        if ($verb === 'ROLLBACK') {
            return self::isRollback($sql);
        }

        return in_array($verb, ['START', 'BEGIN', 'COMMIT'], true);
    }

    /**
     * The autocommit mode a SET statement leaves behind: true = on, false = off (also for values it cannot read),
     * null when the statement does not touch autocommit
     */
    public static function autocommitAfter(?string $sql): ?bool
    {
        if (self::verb($sql) !== 'SET' || $sql === null || stripos($sql, 'autocommit') === false) {
            return null;
        }

        if (preg_match('/autocommit\s*:?=\s*\'?([A-Za-z0-9_]+)/i', $sql, $match) !== 1) {
            return false;
        }

        return in_array(strtoupper($match[1]), ['1', 'ON', 'TRUE'], true);
    }

    /**
     * The statement's first keyword in upper case, after leading whitespace, comments and parentheses; null when it
     * cannot be read (no keyword, an executable or unterminated comment first)
     */
    public static function verb(?string $sql): ?string
    {
        $body = self::body($sql);

        if ($body === null || preg_match('/^[A-Za-z]+/', $body, $match) !== 1) {
            return null;
        }

        return strtoupper($match[0]);
    }

    /**
     * Whether a comment to the end of the line starts at $offset, as the server reads it
     *
     * True for # and for -- followed by whitespace, a control character (0x00 to 0x1F, 0x7F) or the end of the text;
     * null for -- followed by a byte of 0x80 or above, which is a comment in some client character sets and SQL in
     * others; false otherwise.
     */
    public static function lineCommentAt(string $sql, int $offset): ?bool
    {
        if (substr($sql, $offset, 1) === '#') {
            return true;
        }

        if (substr($sql, $offset, 2) !== '--') {
            return false;
        }

        if (!isset($sql[$offset + 2])) {
            return true;
        }

        $next = ord($sql[$offset + 2]);

        if ($next <= 0x20 || $next === 0x7F) {
            return true;
        }

        return $next >= 0x80 ? null : false;
    }

    /**
     * The statement without leading whitespace, comments and parentheses; null when it cannot be read safely
     */
    private static function body(?string $sql): ?string
    {
        if ($sql === null) {
            return null;
        }

        $rest = $sql;

        while (true) {
            $rest = ltrim($rest, " \t\n\r\0\x0B(");

            if (str_starts_with($rest, '/*!')) {
                // Executable comment: its content runs, so the statement cannot be classified
                return null;
            }

            if (str_starts_with($rest, '/*')) {
                $end = strpos($rest, '*/');

                if ($end === false) {
                    return null;
                }

                $rest = substr($rest, $end + 2);

                continue;
            }

            $lineComment = self::lineCommentAt($rest, 0);

            if ($lineComment === null) {
                // A comment or SQL, depending on the client character set
                return null;
            }

            if ($lineComment) {
                $end = strpos($rest, "\n");

                if ($end === false || str_contains(substr($rest, 0, $end), "\0")) {
                    // No statement after it, or a NUL byte whose reading by the server is not relied on
                    return null;
                }

                $rest = substr($rest, $end + 1);

                continue;
            }

            return $rest;
        }
    }
}

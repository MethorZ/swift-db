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
     * Words of every statement that can change the session's client character set: SET NAMES, SET CHARACTER SET,
     * SET CHARSET, SET character_set_client, and EXECUTE of a server-side prepared statement, whose text is not
     * visible here (a stored procedure cannot: the server restores the client character set when it returns)
     */
    private const CHANGE_PATTERN = '/\b(?:NAMES|CHARSET|CHARACTER|EXECUTE)\b|character_set_client/i';

    private function __construct()
    {
    }

    public static function isUnsafe(string $charset): bool
    {
        return in_array(strtolower(trim($charset)), self::UNSAFE, true);
    }

    /**
     * True when the statement may change the client character set; false only when it clearly cannot
     */
    public static function mayChange(?string $sql): bool
    {
        return $sql !== null && preg_match(self::CHANGE_PATTERN, $sql) === 1;
    }
}

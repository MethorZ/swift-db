<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use MethorZ\SwiftDb\Connection\ClientCharset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which client character sets are unsafe for identifier quoting, and which statements may switch to one
 */
final class ClientCharsetTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function charsets(): iterable
    {
        yield 'gbk' => ['gbk', true];
        yield 'upper case GBK' => ['GBK', true];
        yield 'big5' => ['big5', true];
        yield 'cp932' => ['cp932', true];
        yield 'sjis' => ['sjis', true];
        yield 'gb18030' => ['gb18030', true];
        yield 'utf8mb4' => ['utf8mb4', false];
        yield 'utf8mb3' => ['utf8mb3', false];
        yield 'latin1' => ['latin1', false];
        yield 'ujis (trail bytes >= 0xA1)' => ['ujis', false];
        yield 'euckr (trail bytes >= 0xA1)' => ['euckr', false];
    }

    #[DataProvider('charsets')]
    public function testIsUnsafe(string $charset, bool $unsafe): void
    {
        $this->assertSame($unsafe, ClientCharset::isUnsafe($charset));
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function statements(): iterable
    {
        // Every SET and EXECUTE is checked, whatever follows the keyword
        yield 'set names' => ['SET NAMES gbk', true];
        yield 'lower case set names over lines' => ["set\nnames\nbig5", true];
        yield 'set character set' => ['SET CHARACTER SET sjis', true];
        yield 'set char set' => ['SET CHAR SET gbk', true];
        yield 'set charset' => ['SET CHARSET cp932', true];
        yield 'set character_set_client' => ["SET SESSION character_set_client = 'gbk'", true];
        yield 'set @@character_set_client' => ['SET @@session.character_set_client = gb18030', true];
        yield 'set from a user variable' => ['SET character_set_client = @cs', true];
        yield 'executable comment inside set' => ['SET /*!50000NAMES gbk */', true];
        yield 'comments between tokens' => ['SET/**/NAMES/**/gbk', true];
        yield 'set variable' => ['SET @x = 1', true];
        yield 'set autocommit' => ['SET autocommit = 0', true];
        yield 'set after a leading comment' => ["/* note */ -- line\n# hash\nSET NAMES gbk", true];
        yield 'set in parentheses' => ['(SET NAMES gbk)', true];
        yield 'execute prepared' => ['EXECUTE stmt', true];
        yield 'lower case execute' => ['execute stmt', true];
        // Statements it cannot read are checked
        yield 'executable comment at the start' => ['/*!40101 SET NAMES gbk */', true];
        yield 'executable comment later' => ['SELECT 1 /*!50000 , 2 */', true];
        yield 'unknown statement type' => ['HANDLER t OPEN', true];
        yield 'unterminated leading comment' => ['/* SELECT 1', true];
        yield 'line comment only' => ['-- SET NAMES gbk', true];
        yield 'no keyword' => ['@x', true];
        // Multi-statements are checked
        yield 'multi statement' => ['SELECT 1; SET NAMES gbk', true];
        yield 'multi statement without space' => ['DO 1;SET NAMES gbk', true];
        yield 'multi statement after a quoted semicolon' => ["SELECT 'a;b'; SET NAMES gbk", true];
        yield 'multi statement after a backslash literal' => ["SELECT 'a\\'; SET NAMES gbk; -- '", true];
        yield 'multi statement after an ANSI_QUOTES identifier with a backslash' => [
            'SELECT "a\\"; SET NAMES gbk; -- "',
            true,
        ];
        yield 'multi statement after -- and a control character' => [
            "UPDATE a SET v = v --\x01'\n WHERE 0; SET NAMES gbk",
            true,
        ];
        yield 'multi statement after -- and a delete character' => ["DO 1 --\x7F'\n; SET NAMES gbk", true];
        yield 'multi statement after -- and a byte 0x80 or above' => ["DO 1 --\xA0'\n; SET NAMES gbk", true];
        yield 'multi statement after a NUL byte in a comment' => ["SELECT 1 -- \0; SET NAMES gbk", true];
        yield 'multi statement inside an executable comment' => ['SELECT 1; /*!50000 SET NAMES gbk */', true];
        // Ordinary statements are not, also when they mention character sets
        yield 'null' => [null, false];
        yield 'select' => ['SELECT `product_name` FROM `product` WHERE `product_id` = ?', false];
        yield 'insert into a column named names' => ['INSERT INTO t (`names`, `charset`) VALUES (?, ?)', false];
        yield 'insert with literal mentioning set names' => ["INSERT INTO t (c) VALUES ('SET NAMES gbk')", false];
        yield 'update with a semicolon in a literal' => ["UPDATE t SET c = 'a; SET NAMES gbk'", false];
        yield 'semicolon in a quoted identifier' => ['SELECT `a;b` FROM t', false];
        yield 'semicolon in a double quoted string' => ['SELECT "a;b"', false];
        yield 'semicolon in a comment' => ['SELECT 1 /* a; b */', false];
        yield 'semicolon in a line comment' => ["SELECT 1 -- a; b\n", false];
        yield 'semicolon in a comment after -- and a control character' => ["SELECT 1 --\x01; SET NAMES gbk", false];
        yield 'escaped backslash and semicolon in a literal' => ["INSERT INTO t (c) VALUES ('C:\\\\x; y')", false];
        yield 'trailing semicolon' => ['DELETE FROM t WHERE id = 1;', false];
        yield 'trailing semicolon and comment' => ['DELETE FROM t; -- done', false];
        yield 'backslash literal without semicolon' => ["SELECT 'a\\'b'", false];
        yield 'optimizer hint' => ['SELECT /*+ MAX_EXECUTION_TIME(1000) */ 1', false];
        yield 'with' => ['WITH x AS (SELECT 1) SELECT * FROM x', false];
        yield 'select in parentheses' => ['(SELECT 1) UNION (SELECT 2)', false];
        yield 'leading comment then select' => ['/* SET NAMES gbk */ SELECT 1', false];
        yield 'call (the server restores the character set)' => ['CALL refresh()', false];
        yield 'start transaction' => ['START TRANSACTION', false];
        yield 'create table' => ['CREATE TEMPORARY TABLE t (`names` INT)', false];
        yield 'prepare without execute' => ["PREPARE s FROM 'SET NAMES gbk'", false];
        yield 'column named like a word' => ['SELECT first_names FROM user', false];
    }

    #[DataProvider('statements')]
    public function testMayChange(?string $sql, bool $mayChange): void
    {
        $this->assertSame($mayChange, ClientCharset::mayChange($sql));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function statementLists(): iterable
    {
        yield 'one statement' => ['SELECT 1', false];
        yield 'one statement with trailing semicolon' => ['SELECT 1 ; ', false];
        yield 'two statements' => ['SET NAMES utf8mb4; SELECT 1', true];
        yield 'semicolon in a literal' => ["SELECT ';x'", false];
        yield 'semicolon after a literal with a backslash' => ["SELECT 'a\\'; SELECT 2", true];
        yield 'escaped backslash in a literal' => ["SELECT 'C:\\\\x; y'", false];
        yield 'escaped quote and semicolon in a literal' => ["SELECT 'it\\'s; fine'", true];
        yield 'doubled quote and semicolon in a literal' => ["SELECT 'it''s; fine'", false];
        yield 'trailing semicolon after a backslash literal' => ["SELECT 'a\\\\b';", false];
    }

    #[DataProvider('statementLists')]
    public function testHasMultipleStatements(string $sql, bool $multiple): void
    {
        $this->assertSame($multiple, ClientCharset::hasMultipleStatements($sql));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function waitingChecks(): iterable
    {
        // Ordinary statements that are one statement or several depending on the session's SQL mode
        yield 'insert with PDO::quote() of a quote and a semicolon' => [
            "INSERT INTO t (c) VALUES ('it\\'s; fine')",
            true,
        ];
        yield 'select hiding a switch from one SQL mode' => ["SELECT 'a\\'; SET NAMES gbk; -- '", true];
        yield 'do with -- and a byte 0x80 or above' => ["DO 1 --\xA0'\n; SET NAMES gbk", true];
        // Checked right after the statement
        yield 'clear multi statement' => ['DO 1; SET NAMES gbk', false];
        yield 'set with an unclear literal' => ["SET @x = 'it\\'s; fine'", false];
        yield 'executable comment with an unclear literal' => ["SELECT /*!50000 'a\\'; */ 1", false];
        yield 'unknown statement with an unclear literal' => ["HANDLER t READ 'a\\'; x'", false];
        // Not checked at all
        yield 'one statement' => ["INSERT INTO t (c) VALUES ('C:\\\\x; y')", false];
    }

    #[DataProvider('waitingChecks')]
    public function testCheckCanWait(string $sql, bool $canWait): void
    {
        $this->assertSame($canWait, ClientCharset::checkCanWait($sql));
    }
}

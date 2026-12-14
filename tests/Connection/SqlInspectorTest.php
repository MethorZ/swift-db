<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use MethorZ\SwiftDb\Connection\SqlInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which statements may be repeated after a lost reply: only clear reads, everything else is sent once
 */
final class SqlInspectorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function statements(): iterable
    {
        yield 'select' => ['SELECT * FROM product WHERE product_id = ?', true];
        yield 'lower case with comments' => ["/* report */ -- x\n  select 1", true];
        yield 'parenthesised union' => ['(SELECT 1) UNION (SELECT 2)', true];
        yield 'show' => ['SHOW TABLES', true];
        yield 'describe' => ['DESCRIBE product', true];
        yield 'explain' => ['EXPLAIN SELECT 1', true];
        yield 'table' => ['TABLE product', true];
        yield 'values' => ['VALUES ROW(1, 2)', true];
        yield 'select into variable' => ['SELECT COUNT(*) INTO @n FROM product', false];
        yield 'select into outfile' => ["SELECT * FROM product INTO OUTFILE '/tmp/x'", false];
        yield 'get lock' => ["SELECT GET_LOCK('import', 10) AS acquired", false];
        yield 'release lock' => ["SELECT RELEASE_LOCK('import') AS released", false];
        yield 'explain analyze executes' => ['EXPLAIN ANALYZE UPDATE product SET product_stock = 0', false];
        yield 'with may update' => ['WITH t AS (SELECT 1) UPDATE product SET product_stock = 0', false];
        yield 'insert' => ['INSERT INTO product (product_name) VALUES (?)', false];
        yield 'update' => ['UPDATE product SET product_stock = 0', false];
        yield 'delete' => ['DELETE FROM product', false];
        yield 'call' => ['CALL refresh()', false];
        yield 'do' => ["DO RELEASE_LOCK('import')", false];
        yield 'set' => ['SET @x = 1', false];
        yield 'executable comment' => ['/*!50000 DELETE FROM product */', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('statements')]
    public function testOnlyClearReadsAreRetryable(string $sql, bool $retryable): void
    {
        self::assertSame($retryable, SqlInspector::isRetryableRead($sql));
    }

    /**
     * The server ends a -- comment's start at whitespace or any control character
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function leadingComments(): iterable
    {
        yield 'space after --' => ["-- x\nSET NAMES gbk", 'SET'];
        yield 'control character after --' => ["--\x01'\nSET NAMES gbk", 'SET'];
        yield 'delete character after --' => ["--\x7f\nselect 1", 'SELECT'];
        yield 'hash comment' => ["#x\nDO 1", 'DO'];
        yield 'letter after -- is no comment' => ["--x\nSELECT 1", null];
        yield 'byte 0x80 or above after -- depends on the character set' => ["--\xA0\nSELECT 1", null];
        yield 'NUL byte inside the comment' => ["-- x\0SET NAMES gbk\nSELECT 1", null];
        yield 'comment without a statement after it' => ['--', null];
    }

    #[DataProvider('leadingComments')]
    public function testVerbAfterLeadingComments(string $sql, ?string $verb): void
    {
        self::assertSame($verb, SqlInspector::verb($sql));
    }

    /**
     * @return iterable<string, array{string, int, bool|null}>
     */
    public static function lineComments(): iterable
    {
        yield 'hash' => ['SELECT 1 # x', 9, true];
        yield 'double dash and space' => ['SELECT 1 -- x', 9, true];
        yield 'double dash and tab' => ["SELECT 1 --\tx", 9, true];
        yield 'double dash and control character' => ["SELECT 1 --\x01x", 9, true];
        yield 'double dash and delete character' => ["SELECT 1 --\x7Fx", 9, true];
        yield 'double dash at the end' => ['SELECT 1 --', 9, true];
        yield 'double dash and letter' => ['SELECT 1 --x', 9, false];
        yield 'minus minus one' => ['SELECT 1--1', 8, false];
        yield 'double dash and byte 0x80' => ["SELECT 1 --\x80", 9, null];
        yield 'double dash and byte 0xA0' => ["SELECT 1 --\xA0x", 9, null];
        yield 'no comment' => ['SELECT 1', 7, false];
    }

    #[DataProvider('lineComments')]
    public function testLineCommentAt(string $sql, int $offset, ?bool $comment): void
    {
        self::assertSame($comment, SqlInspector::lineCommentAt($sql, $offset));
    }
}

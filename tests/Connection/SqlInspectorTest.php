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
}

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
     * @return iterable<string, array{string, bool}>
     */
    public static function statements(): iterable
    {
        yield 'set names' => ['SET NAMES gbk', true];
        yield 'lower case set names' => ['set names big5', true];
        yield 'set character set' => ['SET CHARACTER SET sjis', true];
        yield 'set charset' => ['SET CHARSET cp932', true];
        yield 'set character_set_client' => ["SET SESSION character_set_client = 'gbk'", true];
        yield 'set @@character_set_client' => ['SET @@session.character_set_client = gb18030', true];
        yield 'executable comment' => ['/*!40101 SET NAMES gbk */', true];
        yield 'execute prepared' => ['EXECUTE stmt', true];
        yield 'multi statement' => ['SELECT 1; SET NAMES gbk', true];
        yield 'select' => ['SELECT `product_name` FROM `product` WHERE `product_id` = ?', false];
        yield 'set variable' => ['SET @x = 1', false];
        yield 'set autocommit' => ['SET autocommit = 0', false];
        yield 'call (the server restores the character set)' => ['CALL refresh()', false];
        yield 'column named like a word' => ['SELECT first_names FROM user', false];
    }

    #[DataProvider('statements')]
    public function testMayChange(string $sql, bool $mayChange): void
    {
        $this->assertSame($mayChange, ClientCharset::mayChange($sql));
    }
}

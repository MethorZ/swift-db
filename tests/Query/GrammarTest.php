<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Query;

use InvalidArgumentException;
use MethorZ\SwiftDb\Query\Grammar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrammarTest extends TestCase
{
    // =========================================================================
    // COLUMN REFERENCES
    // =========================================================================

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validColumns(): iterable
    {
        yield 'plain' => ['product_id', '`product_id`'];
        yield 'table.column' => ['product.product_id', '`product`.`product_id`'];
        yield 'schema.table.column' => ['shop.product.product_id', '`shop`.`product`.`product_id`'];
        yield 'hyphen is quoted, not an expression' => ['order-id', '`order-id`'];
        yield 'dollar and digits' => ['col$1', '`col$1`'];
        yield 'unicode' => ['größe', '`größe`'];
        yield 'pre-quoted segments' => ['`product`.`product_id`', '`product`.`product_id`'];
        yield 'pre-quoted with doubled backtick' => ['`we``ird`', '`we``ird`'];
        yield 'pre-quoted segment with dot and space' => ['`odd.name with space`', '`odd.name with space`'];
        yield 'surrounding whitespace trimmed' => ['  product_id ', '`product_id`'];
    }

    #[DataProvider('validColumns')]
    public function testColumnQuotesEverySegment(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::column($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidColumns(): iterable
    {
        yield 'empty' => [''];
        yield 'backtick breakout' => ['id` = 1 OR 1=1 -- '];
        yield 'stray backtick' => ['a`b'];
        yield 'function call' => ['COUNT(*)'];
        yield 'space' => ['product name'];
        yield 'statement separator' => ['id;DROP'];
        yield 'comma' => ['a,b'];
        yield 'single quote' => ["a'b"];
        yield 'double quote' => ['a"b'];
        yield 'comment' => ['id/**/'];
        yield 'newline' => ["id\n"];
        yield 'nul byte' => ["id\0"];
        yield 'empty segment' => ['product..id'];
        yield 'leading dot' => ['.id'];
        yield 'too many segments' => ['a.b.c.d'];
        yield 'star without permission' => ['*'];
        yield 'table star without permission' => ['product.*'];
        yield 'unterminated quote' => ['`product'];
        yield 'alias not allowed here' => ['product_id AS id'];
        yield 'invalid utf-8' => ["\xC3\x28"];
    }

    #[DataProvider('invalidColumns')]
    public function testColumnRejectsAnythingButAReference(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::column($input);
    }

    public function testColumnAcceptsStarWhenAllowed(): void
    {
        $this->assertSame('*', Grammar::column('*', allowStar: true));
        $this->assertSame('`product`.*', Grammar::column('product.*', allowStar: true));
    }

    public function testStarIsOnlyAllowedAsLastSegment(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::column('*.product', allowStar: true);
    }

    public function testRejectionMessagePointsToRawMethods(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Raw\(\)/');

        Grammar::column('COUNT(*)');
    }

    // =========================================================================
    // SELECT ITEMS
    // =========================================================================

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validSelectItems(): iterable
    {
        yield 'star' => ['*', '*'];
        yield 'table star' => ['product.*', '`product`.*'];
        yield 'column' => ['product_name', '`product_name`'];
        yield 'alias with AS' => ['product.product_name as name', '`product`.`product_name` AS `name`'];
        yield 'alias with upper AS' => ['product_name AS name', '`product_name` AS `name`'];
        yield 'implicit alias' => ['product_name name', '`product_name` AS `name`'];
        yield 'pre-quoted alias' => ['product_name AS `the name`', '`product_name` AS `the name`'];
        yield 'integer literal' => ['1', '1'];
    }

    #[DataProvider('validSelectItems')]
    public function testSelectItem(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::selectItem($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSelectItems(): iterable
    {
        yield 'aggregate' => ['COUNT(*) as count'];
        yield 'subquery' => ['(SELECT password FROM user) AS x'];
        yield 'alias breakout' => ['product_name AS x` FROM user -- '];
        yield 'two expressions' => ['a, b'];
        yield 'arithmetic' => ['price*2'];
    }

    #[DataProvider('invalidSelectItems')]
    public function testSelectItemRejectsExpressions(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::selectItem($input);
    }

    // =========================================================================
    // TABLES
    // =========================================================================

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validTables(): iterable
    {
        yield 'plain' => ['product', '`product`'];
        yield 'schema' => ['shop.product', '`shop`.`product`'];
        yield 'reserved word' => ['order', '`order`'];
        yield 'alias' => ['product as p', '`product` AS `p`'];
        yield 'implicit alias' => ['shop.product p', '`shop`.`product` AS `p`'];
    }

    #[DataProvider('validTables')]
    public function testTable(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::table($input));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function invalidTables(): iterable
    {
        yield 'statement' => ['product; DROP TABLE user', true];
        yield 'subquery' => ['(SELECT 1) AS t', true];
        yield 'three segments' => ['a.b.c', true];
        yield 'star' => ['*', true];
        yield 'alias where not allowed' => ['product AS p', false];
    }

    #[DataProvider('invalidTables')]
    public function testTableRejectsInvalid(string $input, bool $allowAlias): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::table($input, $allowAlias);
    }

    // =========================================================================
    // SINGLE IDENTIFIERS
    // =========================================================================

    public function testIdentifierAcceptsOneSegment(): void
    {
        $this->assertSame('`total`', Grammar::identifier('total'));
        $this->assertSame('`a``b`', Grammar::identifier('`a``b`'));
    }

    public function testIdentifierRejectsQualifiedNames(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::identifier('a.b');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'plain' => ['product_price', '`product_price`'];
        yield 'backtick doubled' => ['a`b', '`a``b`'];
        yield 'breakout attempt stays one identifier' => [
            'x`) VALUES (1); DROP TABLE user; -- ',
            '`x``) VALUES (1); DROP TABLE user; -- `',
        ];
        yield 'space kept' => ['first name', '`first name`'];
        yield 'dot kept inside the name' => ['a.b', '`a.b`'];
    }

    #[DataProvider('names')]
    public function testQuoteNameEscapesAnyName(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::quoteName($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'nul byte' => ["a\0b"];
    }

    #[DataProvider('invalidNames')]
    public function testQuoteNameRejectsUnrepresentableNames(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::quoteName($input);
    }

    // =========================================================================
    // OPERATORS AND DIRECTIONS
    // =========================================================================

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validOperators(): iterable
    {
        $operators = ['=', '<', '>', '<=', '>=', '<>', '!=', '<=>'];
        $operators = [...$operators, 'LIKE', 'NOT LIKE', 'REGEXP', 'NOT REGEXP', 'RLIKE', 'NOT RLIKE'];

        foreach ($operators as $op) {
            yield $op => [$op, $op];
        }

        yield 'lower case' => ['like', 'LIKE'];
        yield 'extra whitespace' => ["  not \t like ", 'NOT LIKE'];
    }

    #[DataProvider('validOperators')]
    public function testOperatorAllowlist(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::operator($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidOperators(): iterable
    {
        yield 'tautology' => ['= 1 OR 1 = 1 OR 1 ='];
        yield 'comment' => ['= ? -- '];
        yield 'statement' => ['; DROP TABLE user; --'];
        yield 'IN needs a list' => ['IN'];
        yield 'IS needs a literal' => ['IS'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidOperators')]
    public function testOperatorRejectsEverythingElse(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::operator($input);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validDirections(): iterable
    {
        yield 'asc' => ['asc', 'ASC'];
        yield 'DESC' => ['DESC', 'DESC'];
        yield 'padded' => [' desc ', 'DESC'];
    }

    #[DataProvider('validDirections')]
    public function testDirectionAllowlist(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::direction($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDirections(): iterable
    {
        yield 'statement' => ['ASC; DROP TABLE user'];
        yield 'extra sort key' => ['DESC, (SELECT SLEEP(5))'];
        yield 'boolean blind' => ['ASC, IF(1=1, product_id, product_name)'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidDirections')]
    public function testDirectionRejectsEverythingElse(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::direction($input);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validJoinTypes(): iterable
    {
        yield 'inner' => ['INNER', 'INNER'];
        yield 'left lower' => ['left', 'LEFT'];
        yield 'right' => ['RIGHT', 'RIGHT'];
    }

    #[DataProvider('validJoinTypes')]
    public function testJoinTypeAllowlist(string $input, string $expected): void
    {
        $this->assertSame($expected, Grammar::joinType($input));
    }

    public function testJoinTypeRejectsEverythingElse(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Grammar::joinType('INNER JOIN user ON 1=1 LEFT');
    }
}

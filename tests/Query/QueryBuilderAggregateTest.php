<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Query;

use InvalidArgumentException;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Query\QueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * count(), paginate() and input checks of QueryBuilder against a real (SQLite) database
 *
 * The same cases run against MySQL in QueryBuilderIntegrationTest.
 */
final class QueryBuilderAggregateTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = new Connection(new ConnectionConfig('sqlite::memory:', '', ''), 'sqlite-memory');
        $pdo = $this->connection->getPdo();
        $pdo->exec('CREATE TABLE product (id INTEGER PRIMARY KEY, category INTEGER, name TEXT)');
        $pdo->exec(
            "INSERT INTO product (category, name) VALUES (1, 'a'), (1, 'b'), (1, 'c'), (2, 'd'), (2, 'e'), (3, 'f')",
        );
    }

    protected function tearDown(): void
    {
        $this->connection->disconnect();
    }

    public function testCountWithGroupByCountsTheGroups(): void
    {
        self::assertSame(3, $this->products()->groupBy('category')->count());
    }

    public function testCountWithGroupByIgnoresOrderLimitAndOffset(): void
    {
        $builder = $this->products()->select('category')->groupBy('category')->orderBy('category')->limit(1)->offset(1);

        self::assertSame(3, $builder->count());
        self::assertStringContainsString('LIMIT 1 OFFSET 1', $builder->toSql(), 'The builder itself is unchanged');
    }

    public function testCountWithGroupByRespectsConditions(): void
    {
        self::assertSame(2, $this->products()->where('id', '>', 3)->groupBy('category')->count());
    }

    public function testCountWithUnionCountsTheRowsOfAllBranches(): void
    {
        $union = $this->products()->select('category')->where('category', 2);

        self::assertSame(5, $this->products()->select('category')->where('category', 1)->unionAll($union)->count());
        self::assertSame(2, $this->products()->select('category')->where('category', 1)->union($union)->count());
    }

    public function testCountWithDistinctCountsDistinctRows(): void
    {
        self::assertSame(3, $this->products()->select('category')->distinct()->count());
        self::assertSame(3, $this->products()->distinct()->count('category'));
    }

    public function testCountWithoutGroupingIsUnchanged(): void
    {
        self::assertSame(6, $this->products()->count());
        self::assertSame(6, $this->products()->count('category'));
    }

    public function testCountOfAColumnWithGroupByIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->products()->groupBy('category')->count('name');
    }

    public function testPaginateWithGroupByReportsTheNumberOfGroups(): void
    {
        $page = $this->products()->select('category')->groupBy('category')->orderBy('category')->paginate(2, 2);

        self::assertSame(3, $page->total);
        self::assertSame([['category' => 3]], $page->items);
    }

    public function testPaginateWithUnionIsRefusedWithAClearMessage(): void
    {
        $builder = $this->products()->select('category')->union($this->products()->select('category'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('paginate() does not support union()');

        $builder->paginate();
    }

    public function testWhereInAcceptsStringKeyedArrays(): void
    {
        $rows = $this->products()->whereIn('name', ['first' => 'a', 'second' => 'b'])->orderBy('id')->get();

        self::assertSame(['a', 'b'], array_column($rows, 'name'));
    }

    public function testWhereNotInAcceptsStringKeyedArrays(): void
    {
        self::assertSame(4, $this->products()->whereNotIn('name', ['first' => 'a', 'second' => 'b'])->count());
    }

    public function testBlankRawConditionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->products()->whereRaw('');
    }

    public function testBlankOrRawConditionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->products()->orWhereRaw("  \n");
    }

    public function testUpdateWithoutValuesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->products()->where('id', 1)->update([]);
    }

    private function products(): QueryBuilder
    {
        return new QueryBuilder($this->connection)->table('product');
    }
}

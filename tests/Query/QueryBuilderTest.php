<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Query;

use Closure;
use InvalidArgumentException;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\DatabaseException;
use MethorZ\SwiftDb\Query\JoinClause;
use MethorZ\SwiftDb\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryBuilderTest extends TestCase
{
    private QueryBuilder $builder;

    protected function setUp(): void
    {
        // Create a mock connection
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'test',
            password: 'test',
        );
        $connection = new Connection($config);

        $this->builder = new QueryBuilder($connection);
    }

    // =========================================================================
    // BASIC SELECT TESTS
    // =========================================================================

    public function testSimpleSelect(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select(['product_id', 'product_name'])
            ->toSql();

        $this->assertStringContainsString('SELECT `product_id`, `product_name`', $sql);
        $this->assertStringContainsString('FROM `product`', $sql);
    }

    public function testSelectWithStringColumns(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('product_id')
            ->toSql();

        $this->assertStringContainsString('SELECT `product_id`', $sql);
    }

    public function testSelectDistinct(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('product_category_id')
            ->distinct()
            ->toSql();

        $this->assertStringContainsString('SELECT DISTINCT', $sql);
    }

    public function testAddSelect(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('product_id')
            ->addSelect('product_name', 'product_price')
            ->toSql();

        $this->assertStringContainsString('product_id', $sql);
        $this->assertStringContainsString('product_name', $sql);
        $this->assertStringContainsString('product_price', $sql);
    }

    public function testSelectRaw(): void
    {
        $sql = $this->builder
            ->table('product')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('AVG(product_price) as avg_price')
            ->toSql();

        $this->assertStringContainsString('COUNT(*) as total', $sql);
        $this->assertStringContainsString('AVG(product_price) as avg_price', $sql);
    }

    public function testFromAlias(): void
    {
        $sql = $this->builder
            ->from('product')
            ->select('*')
            ->toSql();

        $this->assertStringContainsString('FROM `product`', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - Basic Operators
    // =========================================================================

    public function testSelectWithWhere(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_price', '>', 10)
            ->toSql();

        $this->assertStringContainsString('WHERE `product_price` > ?', $sql);
    }

    public function testSelectWithMultipleWhere(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_price', '>', 10)
            ->where('product_stock', '>=', 5)
            ->toSql();

        $this->assertStringContainsString('WHERE `product_price` > ?', $sql);
        $this->assertStringContainsString('AND `product_stock` >= ?', $sql);
    }

    public function testSelectWithOrWhere(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_price', '>', 10)
            ->orWhere('product_featured', 1)
            ->toSql();

        $this->assertStringContainsString('WHERE `product_price` > ?', $sql);
        $this->assertStringContainsString('OR `product_featured` = ?', $sql);
    }

    public function testImplicitEqualsOperator(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_id', 123);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_id` = ?', $sql);
        $this->assertEquals([123], $bindings);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - Array Syntax
    // =========================================================================

    public function testArrayWhereConditions(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where([
                'product_active' => true,
                'product_status' => 'published',
            ]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('AND `product_status` = ?', $sql);
        $this->assertEquals([true, 'published'], $bindings);
    }

    public function testArrayWhereWithOperators(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where([
                ['product_price', '>', 10],
                ['product_stock', '>=', 5],
            ]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_price` > ?', $sql);
        $this->assertStringContainsString('AND `product_stock` >= ?', $sql);
        $this->assertEquals([10, 5], $bindings);
    }

    public function testOrWhereWithArray(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhere([
                'product_featured' => true,
            ]);

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR `product_featured` = ?', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - Nested/Closure
    // =========================================================================

    public function testNestedWhereConditions(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->where(function ($q) {
                $q->where('product_price', '<', 10)
                  ->orWhere('product_featured', true);
            });

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('AND (`product_price` < ?', $sql);
        $this->assertStringContainsString('OR `product_featured` = ?', $sql);
        $this->assertEquals([true, 10, true], $bindings);
    }

    public function testDeeplyNestedConditions(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('product_category_id', 5)
                       ->where('product_price', '>', 100);
                })
                ->orWhere(function ($q2) {
                    $q2->where('product_featured', true)
                       ->where('product_stock', '>', 0);
                });
            });

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('((`product_category_id` = ?', $sql);
        $this->assertCount(5, $bindings);
    }

    public function testOrWhereWithClosure(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhere(function ($q) {
                $q->where('product_featured', true)
                  ->where('product_price', '<', 50);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR (`product_featured` = ?', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - IN / NOT IN
    // =========================================================================

    public function testSelectWithWhereIn(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereIn('product_id', [1, 2, 3]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_id` IN (?, ?, ?)', $sql);
        $this->assertEquals([1, 2, 3], $bindings);
    }

    public function testSelectWithWhereNotIn(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotIn('product_status', ['deleted', 'archived']);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_status` NOT IN (?, ?)', $sql);
        $this->assertEquals(['deleted', 'archived'], $bindings);
    }

    public function testEmptyWhereInProducesFalseCondition(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereIn('product_id', []);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('1 = 0', $sql);
        $this->assertEmpty($bindings);
    }

    public function testEmptyWhereNotInProducesTrueCondition(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotIn('product_id', []);

        $sql = $builder->toSql();

        $this->assertStringContainsString('1 = 1', $sql);
    }

    public function testWhereInWithSubquery(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereIn('product_category_id', function ($sub) {
                $sub->table('category')
                    ->select('category_id')
                    ->where('category_active', true);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_category_id` IN (SELECT', $sql);
        $this->assertStringContainsString('FROM `category`', $sql);
    }

    public function testWhereNotInWithSubquery(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotIn('product_category_id', function ($sub) {
                $sub->table('category')
                    ->select('category_id')
                    ->where('category_deleted', true);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_category_id` NOT IN (SELECT', $sql);
    }

    public function testOrWhereIn(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereIn('product_id', [1, 2, 3]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR `product_id` IN (?, ?, ?)', $sql);
        $this->assertEquals([true, 1, 2, 3], $bindings);
    }

    public function testOrWhereNotIn(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereNotIn('product_status', ['deleted', 'archived']);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('OR `product_status` NOT IN (?, ?)', $sql);
        $this->assertEquals([true, 'deleted', 'archived'], $bindings);
    }

    public function testOrWhereInWithSubquery(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereIn('product_category_id', function ($sub) {
                $sub->table('category')
                    ->select('category_id')
                    ->where('category_featured', true);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR `product_category_id` IN (SELECT', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - NULL
    // =========================================================================

    public function testSelectWithWhereNull(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->whereNull('product_deleted_at')
            ->toSql();

        $this->assertStringContainsString('WHERE `product_deleted_at` IS NULL', $sql);
    }

    public function testSelectWithWhereNotNull(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotNull('product_price')
            ->toSql();

        $this->assertStringContainsString('WHERE `product_price` IS NOT NULL', $sql);
    }

    public function testOrWhereNull(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereNull('product_price')
            ->toSql();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR `product_price` IS NULL', $sql);
    }

    public function testOrWhereNotNull(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', false)
            ->orWhereNotNull('product_featured')
            ->toSql();

        $this->assertStringContainsString('OR `product_featured` IS NOT NULL', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - BETWEEN
    // =========================================================================

    public function testSelectWithWhereBetween(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereBetween('product_price', 10.0, 100.0);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_price` BETWEEN ? AND ?', $sql);
        $this->assertEquals([10.0, 100.0], $bindings);
    }

    public function testWhereNotBetween(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotBetween('product_price', 10.0, 50.0);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_price` NOT BETWEEN ? AND ?', $sql);
        $this->assertEquals([10.0, 50.0], $bindings);
    }

    public function testOrWhereBetween(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_featured', true)
            ->orWhereBetween('product_price', 10.0, 50.0);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_featured` = ?', $sql);
        $this->assertStringContainsString('OR `product_price` BETWEEN ? AND ?', $sql);
        $this->assertEquals([true, 10.0, 50.0], $bindings);
    }

    public function testOrWhereNotBetween(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereNotBetween('product_stock', 10, 50);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('OR `product_stock` NOT BETWEEN ? AND ?', $sql);
        $this->assertEquals([true, 10, 50], $bindings);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - LIKE
    // =========================================================================

    public function testSelectWithWhereLike(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereLike('product_name', '%widget%');

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_name` LIKE ?', $sql);
        $this->assertEquals(['%widget%'], $bindings);
    }

    public function testOrWhereLike(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereLike('product_name', '%test%');

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR `product_name` LIKE ?', $sql);
        $this->assertEquals([true, '%test%'], $bindings);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - COLUMN COMPARISON
    // =========================================================================

    public function testWhereColumn(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->whereColumn('product_created', 'product_updated')
            ->toSql();

        $this->assertStringContainsString('WHERE `product_created` = `product_updated`', $sql);
    }

    public function testWhereColumnWithOperator(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->whereColumn('product_price', '>', 'product_cost')
            ->toSql();

        $this->assertStringContainsString('WHERE `product_price` > `product_cost`', $sql);
    }

    public function testOrWhereColumn(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereColumn('product_created', 'product_updated')
            ->toSql();

        $this->assertStringContainsString('OR `product_created` = `product_updated`', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - EXISTS
    // =========================================================================

    public function testWhereExists(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereExists(function ($sub) {
                $sub->table('inventory')
                    ->select('1')
                    ->whereColumn('inventory.product_id', 'product.product_id')
                    ->where('inventory.quantity', '>', 0);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE EXISTS (SELECT', $sql);
        $this->assertStringContainsString('FROM `inventory`', $sql);
    }

    public function testWhereNotExists(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereNotExists(function ($sub) {
                $sub->table('order_item')
                    ->select('1')
                    ->whereColumn('order_item.product_id', 'product.product_id');
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE NOT EXISTS (SELECT', $sql);
    }

    public function testOrWhereExists(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_featured', true)
            ->orWhereExists(function ($sub) {
                $sub->table('inventory')
                    ->select('1')
                    ->whereColumn('inventory.product_id', 'product.product_id')
                    ->where('inventory.quantity', '>', 100);
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_featured` = ?', $sql);
        $this->assertStringContainsString('OR EXISTS (SELECT', $sql);
    }

    public function testOrWhereNotExists(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereNotExists(function ($sub) {
                $sub->table('order_item')
                    ->select('1')
                    ->whereColumn('order_item.product_id', 'product.product_id');
            });

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR NOT EXISTS (SELECT', $sql);
    }

    // =========================================================================
    // WHERE CLAUSE TESTS - RAW
    // =========================================================================

    public function testWhereRaw(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->whereRaw('product_price * product_quantity > ?', [1000]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE (product_price * product_quantity > ?)', $sql);
        $this->assertEquals([1000], $bindings);
    }

    public function testOrWhereRaw(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->orWhereRaw('product_price * ? < product_cost', [0.8]);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('OR (product_price * ? < product_cost)', $sql);
        $this->assertEquals([true, 0.8], $bindings);
    }

    // =========================================================================
    // JOIN TESTS
    // =========================================================================

    public function testSelectWithJoin(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select(['product.product_id', 'category.category_name'])
            ->join('category', 'product.product_category_id', '=', 'category.category_id')
            ->toSql();

        $this->assertStringContainsString(
            'INNER JOIN `category` ON `product`.`product_category_id` = `category`.`category_id`',
            $sql,
        );
    }

    public function testJoinWithImplicitEquals(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->join('category', 'product.product_category_id', 'category.category_id')
            ->toSql();

        $this->assertStringContainsString('INNER JOIN `category`', $sql);
    }

    public function testSelectWithLeftJoin(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->leftJoin('category', 'product.product_category_id', '=', 'category.category_id')
            ->toSql();

        $this->assertStringContainsString('LEFT JOIN `category`', $sql);
    }

    public function testSelectWithRightJoin(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->rightJoin('category', 'product.product_category_id', '=', 'category.category_id')
            ->toSql();

        $this->assertStringContainsString('RIGHT JOIN `category`', $sql);
    }

    public function testJoinWithClosure(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->join('discount', function ($join) {
                $join->on('product.product_id', 'discount.product_id')
                     ->where('discount.active', true);
            })
            ->toSql();

        $this->assertStringContainsString('INNER JOIN `discount` ON', $sql);
        $this->assertStringContainsString('`product`.`product_id` = `discount`.`product_id`', $sql);
    }

    public function testLeftJoinWithClosure(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->leftJoin('inventory', function ($join) {
                $join->on('product.product_id', 'inventory.product_id')
                     ->where('inventory.quantity', '>', 0)
                     ->whereNull('inventory.deleted_at');
            })
            ->toSql();

        $this->assertStringContainsString('LEFT JOIN `inventory` ON', $sql);
    }

    // =========================================================================
    // ORDER BY TESTS
    // =========================================================================

    public function testSelectWithOrderBy(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->orderBy('product_created', 'DESC')
            ->orderBy('product_name', 'ASC')
            ->toSql();

        $this->assertStringContainsString('ORDER BY `product_created` DESC, `product_name` ASC', $sql);
    }

    public function testOrderByDesc(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->orderByDesc('product_created')
            ->toSql();

        $this->assertStringContainsString('ORDER BY `product_created` DESC', $sql);
    }

    public function testOrderByAsc(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->orderByAsc('product_name')
            ->toSql();

        $this->assertStringContainsString('ORDER BY `product_name` ASC', $sql);
    }

    public function testOrderByWithArrayIndexed(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->orderBy([
                ['product_featured', 'DESC'],
                ['product_name', 'ASC'],
            ])
            ->toSql();

        $this->assertStringContainsString('ORDER BY `product_featured` DESC, `product_name` ASC', $sql);
    }

    public function testOrderByWithArrayAssociative(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->orderBy([
                'product_featured' => 'DESC',
                'product_name' => 'ASC',
            ])
            ->toSql();

        $this->assertStringContainsString('ORDER BY', $sql);
        $this->assertStringContainsString('DESC', $sql);
        $this->assertStringContainsString('ASC', $sql);
    }

    // =========================================================================
    // GROUP BY TESTS
    // =========================================================================

    public function testSelectWithGroupBy(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('product_category_id')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('product_category_id')
            ->toSql();

        $this->assertStringContainsString('GROUP BY `product_category_id`', $sql);
    }

    public function testSelectWithMultipleGroupBy(): void
    {
        $sql = $this->builder
            ->table('order_item')
            ->select(['order_id', 'product_id'])
            ->selectRaw('SUM(quantity) as total')
            ->groupBy(['order_id', 'product_id'])
            ->toSql();

        $this->assertStringContainsString('GROUP BY `order_id`, `product_id`', $sql);
    }

    // =========================================================================
    // LIMIT / OFFSET TESTS
    // =========================================================================

    public function testSelectWithLimit(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->limit(10)
            ->offset(20)
            ->toSql();

        $this->assertStringContainsString('LIMIT 10', $sql);
        $this->assertStringContainsString('OFFSET 20', $sql);
    }

    public function testSelectWithOffsetOnly(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->offset(10)
            ->toSql();

        $this->assertStringContainsString('OFFSET 10', $sql);
    }

    public function testTakeAndSkip(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->take(10)
            ->skip(20)
            ->toSql();

        $this->assertStringContainsString('LIMIT 10', $sql);
        $this->assertStringContainsString('OFFSET 20', $sql);
    }

    // =========================================================================
    // UNION TESTS
    // =========================================================================

    public function testUnion(): void
    {
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'test',
            password: 'test',
        );
        $connection = new Connection($config);
        $secondQuery = new QueryBuilder($connection);
        $secondQuery->table('archived_product')->select('*');

        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->union($secondQuery)
            ->toSql();

        $this->assertStringContainsString('SELECT * FROM `product`', $sql);
        $this->assertStringContainsString('UNION', $sql);
        $this->assertStringContainsString('SELECT * FROM `archived_product`', $sql);
    }

    public function testUnionAll(): void
    {
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'test',
            password: 'test',
        );
        $connection = new Connection($config);
        $secondQuery = new QueryBuilder($connection);
        $secondQuery->table('archived_product')->select('*');

        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->unionAll($secondQuery)
            ->toSql();

        $this->assertStringContainsString('UNION ALL', $sql);
    }

    // =========================================================================
    // CONDITIONAL BUILDING TESTS
    // =========================================================================

    public function testWhenConditional(): void
    {
        $categoryId = 5;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->when($categoryId, function ($q, $id) {
                $q->where('product_category_id', $id);
            });

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_category_id` = ?', $sql);
        $this->assertEquals([5], $bindings);
    }

    public function testWhenConditionalFalse(): void
    {
        $categoryId = null;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->when($categoryId, function ($q, $id) {
                $q->where('product_category_id', $id);
            });

        $sql = $builder->toSql();

        $this->assertStringNotContainsString('WHERE', $sql);
    }

    public function testWhenConditionalWithDefault(): void
    {
        $categoryId = null;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->when(
                $categoryId,
                fn ($q, $id) => $q->where('product_category_id', $id),
                fn ($q) => $q->where('product_featured', true),
            );

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        // Default callback should be executed when condition is falsy
        $this->assertStringContainsString('WHERE `product_featured` = ?', $sql);
        $this->assertEquals([true], $bindings);
    }

    public function testUnlessConditional(): void
    {
        $showInactive = false;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->unless($showInactive, fn (QueryBuilder $q): QueryBuilder => $q->where('product_active', true));

        $sql = $builder->toSql();

        // Condition should be applied when value is falsy
        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
    }

    public function testUnlessConditionalTrue(): void
    {
        $showInactive = true;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->unless($showInactive, fn (QueryBuilder $q): QueryBuilder => $q->where('product_active', true));

        $sql = $builder->toSql();

        // Condition should NOT be applied when value is truthy
        $this->assertStringNotContainsString('WHERE', $sql);
    }

    public function testTap(): void
    {
        $logged = false;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->tap(function ($q) use (&$logged) {
                $logged = true;
            })
            ->where('product_active', true);

        $this->assertTrue($logged);
        $this->assertStringContainsString('WHERE', $builder->toSql());
    }

    // =========================================================================
    // CHAINED / COMPLEX QUERY TESTS
    // =========================================================================

    public function testChainedWhereConditions(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_price', '>', 10)
            ->where('product_stock', '>', 0)
            ->orWhere('product_featured', 1)
            ->whereNull('product_deleted_at')
            ->whereNotNull('product_sku');

        $sql = $builder->toSql();

        $this->assertStringContainsString('WHERE `product_price` > ?', $sql);
        $this->assertStringContainsString('AND `product_stock` > ?', $sql);
        $this->assertStringContainsString('OR `product_featured` = ?', $sql);
        $this->assertStringContainsString('AND `product_deleted_at` IS NULL', $sql);
        $this->assertStringContainsString('AND `product_sku` IS NOT NULL', $sql);
    }

    public function testComplexQueryWithJoinsAndConditions(): void
    {
        $sql = $this->builder
            ->table('product')
            ->select(['product.*', 'category.category_name'])
            ->join('category', 'product.product_category_id', '=', 'category.category_id')
            ->where('product_price', '>=', 10)
            ->whereBetween('product_created', '2024-01-01', '2024-12-31')
            ->orderBy('product_price', 'DESC')
            ->limit(20)
            ->toSql();

        $this->assertStringContainsString('SELECT `product`.*, `category`.`category_name`', $sql);
        $this->assertStringContainsString('INNER JOIN `category`', $sql);
        $this->assertStringContainsString('WHERE', $sql);
        $this->assertStringContainsString('BETWEEN', $sql);
        $this->assertStringContainsString('ORDER BY', $sql);
        $this->assertStringContainsString('LIMIT 20', $sql);
    }

    public function testRealWorldSearchQuery(): void
    {
        $search = 'widget';
        $categoryId = 5;
        $minPrice = 10;
        $maxPrice = 100;
        $inStock = true;

        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true)
            ->when($search, function ($q) use ($search) {
                $q->where(function ($q2) use ($search) {
                    $q2->whereLike('product_name', "%{$search}%")
                       ->orWhere('product_sku', 'LIKE', "%{$search}%");
                });
            })
            ->when($categoryId, fn ($q, $id) => $q->where('product_category_id', $id))
            ->when($minPrice, fn ($q, $min) => $q->where('product_price', '>=', $min))
            ->when($maxPrice, fn ($q, $max) => $q->where('product_price', '<=', $max))
            ->when($inStock, fn ($q) => $q->where('product_stock', '>', 0))
            ->orderByAsc('product_name')
            ->limit(50);

        $sql = $builder->toSql();
        $bindings = $builder->getBindings();

        $this->assertStringContainsString('WHERE `product_active` = ?', $sql);
        $this->assertStringContainsString('LIKE', $sql);
        $this->assertStringContainsString('product_category_id', $sql);
        $this->assertStringContainsString('product_price', $sql);
        $this->assertStringContainsString('product_stock', $sql);
        $this->assertStringContainsString('ORDER BY', $sql);
        $this->assertStringContainsString('LIMIT 50', $sql);

        // Verify we have all bindings
        $this->assertGreaterThanOrEqual(6, count($bindings));
    }

    // =========================================================================
    // UTILITY METHOD TESTS
    // =========================================================================

    public function testReset(): void
    {
        $this->builder
            ->table('product')
            ->select('*')
            ->where('product_id', 1)
            ->reset();

        $sql = $this->builder
            ->table('product')
            ->select('*')
            ->toSql();

        $this->assertStringNotContainsString('WHERE', $sql);
    }

    public function testClone(): void
    {
        $original = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_active', true);

        $cloned = $original->clone();
        $cloned->where('product_featured', true);

        $originalSql = $original->toSql();
        $clonedSql = $cloned->toSql();

        $this->assertStringNotContainsString('product_featured', $originalSql);
        $this->assertStringContainsString('product_featured', $clonedSql);
    }

    public function testNewQuery(): void
    {
        $newQuery = $this->builder->newQuery();

        $this->assertInstanceOf(QueryBuilder::class, $newQuery);
        $this->assertNotSame($this->builder, $newQuery);
    }

    public function testGetBindingsReturnsAllBindings(): void
    {
        $builder = $this->builder
            ->table('product')
            ->select('*')
            ->where('product_price', '>', 10)
            ->whereIn('product_category_id', [1, 2, 3])
            ->whereBetween('product_stock', 5, 100);

        $bindings = $builder->getBindings();

        $this->assertContains(10, $bindings);
        $this->assertContains(1, $bindings);
        $this->assertContains(2, $bindings);
        $this->assertContains(3, $bindings);
        $this->assertContains(5, $bindings);
        $this->assertContains(100, $bindings);
    }

    // =========================================================================
    // SQL STATEMENT STRUCTURE TESTS
    // =========================================================================

    public function testUpdateQueryStructure(): void
    {
        $builder = $this->builder
            ->table('product')
            ->where('product_id', 1);

        $sql = $builder->toSql();
        $this->assertStringContainsString('WHERE `product_id` = ?', $sql);
    }

    public function testDeleteQueryStructure(): void
    {
        $builder = $this->builder
            ->table('product')
            ->where('product_id', 1);

        $sql = $builder->toSql();
        $this->assertStringContainsString('WHERE `product_id` = ?', $sql);
    }

    // =========================================================================
    // INJECTION THROUGH IDENTIFIERS, OPERATORS AND DIRECTIONS
    // =========================================================================

    /**
     * @return iterable<string, array{string}>
     */
    public static function injectedDirections(): iterable
    {
        yield 'stacked statement' => ['ASC; DROP TABLE user'];
        yield 'extra sort key' => ['DESC, (SELECT SLEEP(5))'];
        yield 'conditional sort' => ['ASC, IF((SELECT 1), product_id, product_name)'];
    }

    #[DataProvider('injectedDirections')]
    public function testOrderByRejectsInjectedDirection(string $direction): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orderBy('product_name', $direction);
    }

    #[DataProvider('injectedDirections')]
    public function testOrderByArrayRejectsInjectedDirection(string $direction): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orderBy(['product_name' => $direction]);
    }

    #[DataProvider('injectedDirections')]
    public function testOrderByIndexedArrayRejectsInjectedDirection(string $direction): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orderBy([['product_name', $direction]]);
    }

    public function testOrderByNormalisesDirection(): void
    {
        $sql = $this->builder->table('product')->orderBy('product_name', ' desc ')->toSql();

        $this->assertStringEndsWith('ORDER BY `product_name` DESC', $sql);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function expressionIdentifiers(): iterable
    {
        yield 'subquery' => ['(SELECT password FROM user LIMIT 1)'];
        yield 'function' => ['RAND()'];
        yield 'space' => ['product_id DESC, product_name'];
        yield 'backtick breakout' => ['product_id` DESC, (SELECT 1) -- '];
        yield 'dotted backtick breakout' => ['product.id`;DROP TABLE user;--'];
    }

    #[DataProvider('expressionIdentifiers')]
    public function testOrderByRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orderBy($column);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testGroupByRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->groupBy($column);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testSelectRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->select([$column]);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testAddSelectRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->addSelect($column);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testWhereRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where($column, 1)->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testWhereInRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->whereIn($column, [1])->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testWhereNullRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->whereNull($column)->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testTableRejectsExpression(string $table): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table($table)->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testCountRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        // Validation fails before any connection is opened
        $this->builder->table('product')->count($column);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testUpdateRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('product_id', 1)->update([$column => 1]);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testInsertRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->insert([$column => 1]);
    }

    #[DataProvider('expressionIdentifiers')]
    public function testSimpleJoinRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->join('category', $column, '=', 'category.category_id')->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testClosureJoinRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder
            ->table('product')
            ->join('category', fn ($join) => $join->on('product.product_category_id', $column))
            ->toSql();
    }

    #[DataProvider('expressionIdentifiers')]
    public function testWhereColumnRejectsExpressionColumn(string $column): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->whereColumn('product_price', '>', $column)->toSql();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function injectedOperators(): iterable
    {
        yield 'tautology' => ['= 1 OR 1 = 1 OR product_id ='];
        yield 'comment' => ['= ? -- '];
        yield 'subquery' => ['= (SELECT password FROM user LIMIT 1) OR product_id ='];
    }

    #[DataProvider('injectedOperators')]
    public function testWhereRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('product_id', $operator, 1);
    }

    #[DataProvider('injectedOperators')]
    public function testOrWhereRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orWhere('product_id', $operator, 1);
    }

    #[DataProvider('injectedOperators')]
    public function testWhereArrayRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where([['product_id', $operator, 1]]);
    }

    #[DataProvider('injectedOperators')]
    public function testWhereColumnRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->whereColumn('product_price', $operator, 'product_cost');
    }

    #[DataProvider('injectedOperators')]
    public function testOrWhereColumnRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orWhereColumn('product_price', $operator, 'product_cost');
    }

    #[DataProvider('injectedOperators')]
    public function testJoinRejectsInjectedOperator(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder
            ->table('product')
            ->join('category', 'product.product_category_id', $operator, 'category.category_id');
    }

    public function testWhereNormalisesOperator(): void
    {
        $sql = $this->builder->table('product')->where('product_name', 'not like', '%a%')->toSql();

        $this->assertStringContainsString('WHERE `product_name` NOT LIKE ?', $sql);
    }

    public function testPreQuotedIdentifierIsReEscaped(): void
    {
        $sql = $this->builder->table('product')->where('`odd``name`', 1)->toSql();

        $this->assertStringContainsString('WHERE `odd``name` = ?', $sql);
    }

    public function testSelectSubAliasIsEscaped(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder
            ->table('product')
            ->selectSub(fn ($q) => $q->table('category')->select('category_name'), 'x` FROM user -- ');
    }

    // =========================================================================
    // LEGITIMATE FORMS AND RAW ESCAPE HATCHES
    // =========================================================================

    public function testSelectQuotesQualifiedColumnsStarsAndAliases(): void
    {
        $sql = $this->builder
            ->table('product as p')
            ->select(['p.*', 'category.category_name as name', 'product_id'])
            ->toSql();

        $this->assertSame(
            'SELECT `p`.*, `category`.`category_name` AS `name`, `product_id` FROM `product` AS `p`',
            $sql,
        );
    }

    public function testSelectKeepsIntegerLiteral(): void
    {
        $sql = $this->builder->table('product')->select('1')->toSql();

        $this->assertSame('SELECT 1 FROM `product`', $sql);
    }

    public function testJoinQuotesTableAliasAndColumns(): void
    {
        $sql = $this->builder
            ->table('product')
            ->leftJoin('category as c', 'product.product_category_id', '=', 'c.category_id')
            ->toSql();

        $this->assertStringContainsString(
            'LEFT JOIN `category` AS `c` ON `product`.`product_category_id` = `c`.`category_id`',
            $sql,
        );
    }

    public function testClosureJoinQuotesColumns(): void
    {
        $sql = $this->builder
            ->table('product')
            ->join('inventory', function ($join) {
                $join->on('product.product_id', '=', 'inventory.product_id')
                     ->where('inventory.quantity', '>', 0)
                     ->whereNull('inventory.deleted_at');
            })
            ->toSql();

        $this->assertStringContainsString(
            'INNER JOIN `inventory` ON `product`.`product_id` = `inventory`.`product_id`'
            . ' AND `inventory`.`quantity` > ? AND `inventory`.`deleted_at` IS NULL',
            $sql,
        );
    }

    public function testOrderByRaw(): void
    {
        $sql = $this->builder
            ->table('product')
            ->orderBy('product_featured', 'DESC')
            ->orderByRaw('FIELD(product_status, 3, 1, 2)')
            ->toSql();

        $this->assertStringEndsWith('ORDER BY `product_featured` DESC, FIELD(product_status, 3, 1, 2)', $sql);
    }

    public function testGroupByRaw(): void
    {
        $sql = $this->builder
            ->table('product')
            ->selectRaw('DATE(product_created) AS day')
            ->groupBy('product_category_id')
            ->groupByRaw('DATE(product_created)')
            ->toSql();

        $this->assertStringEndsWith('GROUP BY `product_category_id`, DATE(product_created)', $sql);
    }

    // =========================================================================
    // NO CONDITION MAY BE DROPPED SILENTLY (a dropped condition widens UPDATE/DELETE)
    // =========================================================================

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function conditionArraysThatWouldBeDropped(): iterable
    {
        // PHP turns the key '5' into the integer 5, so it cannot be told apart from a list entry
        yield 'numeric string key' => [['5' => 'x']];
        yield 'numeric key next to a valid one' => [['product_id' => 1, '42' => 'x']];
        yield 'list entry that is not an array' => [['product_id']];
        yield 'list entry with one element' => [[['product_id']]];
        yield 'list entry with four elements' => [[['product_id', '=', 1, 2]]];
        yield 'list entry with a non-string column' => [[[5, 'x']]];
        yield 'list entry with string keys' => [[['column' => 'product_id', 'value' => 1]]];
        yield 'empty list entry' => [[[]]];
        yield 'empty condition array' => [[]];
    }

    /**
     * @param array<mixed> $conditions
     */
    #[DataProvider('conditionArraysThatWouldBeDropped')]
    public function testWhereRejectsConditionArrayEntriesThatWouldBeDropped(array $conditions): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where($conditions);
    }

    /**
     * @param array<mixed> $conditions
     */
    #[DataProvider('conditionArraysThatWouldBeDropped')]
    public function testOrWhereRejectsConditionArrayEntriesThatWouldBeDropped(array $conditions): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('product_id', 1)->orWhere($conditions);
    }

    public function testWhereArrayListAndAssociativeFormsStillWork(): void
    {
        $sql = $this->builder
            ->table('product')
            ->where([
                'product_active' => 1,
                ['product_price', '>', 10],
                ['product_category_id', 3],
            ])
            ->toSql();

        $this->assertStringEndsWith(
            'WHERE `product_active` = ? AND `product_price` > ? AND `product_category_id` = ?',
            $sql,
        );
        $this->assertSame([1, 10, 3], $this->builder->getBindings());
    }

    public function testWhereRejectsNestedClosureWithoutConditions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where(static function (QueryBuilder $query): void {
        });
    }

    public function testOrWhereRejectsNestedClosureWithoutConditions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('product_id', 1)->orWhere(static function (QueryBuilder $query): void {
        });
    }

    public function testEmptyWhereInMatchesNothing(): void
    {
        $sql = $this->builder->table('product')->whereIn('product_id', [])->toSql();

        $this->assertStringEndsWith('WHERE 1 = 0', $sql);
    }

    public function testDeleteRefusesEmptyWhereNotIn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whereNotIn');

        $this->builder->table('product')->whereNotIn('product_id', [])->delete();
    }

    public function testDeleteRefusesEmptyOrWhereNotIn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('product_id', 1)->orWhereNotIn('product_id', [])->delete();
    }

    public function testDeleteRefusesEmptyWhereNotInInsideNestedGroup(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder
            ->table('product')
            ->where(static function (QueryBuilder $query): void {
                $query->where('product_id', 1)->orWhereNotIn('product_id', []);
            })
            ->delete();
    }

    public function testUpdateRefusesEmptyWhereNotIn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whereNotIn');

        $this->builder->table('product')->whereNotIn('product_id', [])->update(['product_active' => 0]);
    }

    // =========================================================================
    // UPDATE/DELETE MUST REFLECT EVERYTHING THE CALLER SET
    // =========================================================================

    /**
     * Clauses the UPDATE and DELETE statements do not carry: running without them would affect other rows
     *
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder}>
     */
    public static function clausesIgnoredByWrites(): iterable
    {
        yield 'join' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->join(
                'category',
                'category.category_id',
                'product.product_category_id',
            ),
        ];
        yield 'closure join' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->leftJoin(
                'category',
                static function (JoinClause $join): void {
                    $join->on('category.category_id', 'product.product_category_id');
                },
            ),
        ];
        yield 'limit' => [static fn (QueryBuilder $q): QueryBuilder => $q->limit(1000)];
        yield 'offset' => [static fn (QueryBuilder $q): QueryBuilder => $q->offset(10)];
        yield 'orderBy' => [static fn (QueryBuilder $q): QueryBuilder => $q->orderBy('product_id')];
        yield 'orderByRaw' => [static fn (QueryBuilder $q): QueryBuilder => $q->orderByRaw('RAND()')];
        yield 'groupBy' => [static fn (QueryBuilder $q): QueryBuilder => $q->groupBy('product_category_id')];
        yield 'groupByRaw' => [static fn (QueryBuilder $q): QueryBuilder => $q->groupByRaw('DATE(product_created)')];
        yield 'distinct' => [static fn (QueryBuilder $q): QueryBuilder => $q->distinct()];
        yield 'select' => [static fn (QueryBuilder $q): QueryBuilder => $q->select('product_id')];
        yield 'selectRaw' => [static fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('COUNT(*) AS total')];
        yield 'union' => [static fn (QueryBuilder $q): QueryBuilder => $q->union($q->newQuery()->table('archive'))];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('clausesIgnoredByWrites')]
    public function testDeleteRefusesClausesItWouldIgnore(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->delete();
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('clausesIgnoredByWrites')]
    public function testUpdateRefusesClausesItWouldIgnore(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->update(['product_stock' => 0]);
    }

    /**
     * Subquery conditions that match every row of the written table by construction
     *
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder}>
     */
    public static function subqueriesThatWidenWrites(): iterable
    {
        yield 'whereIn over a subquery that lost its empty NOT IN' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->whereNotIn('role', []);
                },
            ),
        ];
        yield 'whereExists over a subquery with an empty NOT IN' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->whereColumn('grant.product_id', 'product.product_id')->whereNotIn('role', []);
                },
            ),
        ];
        yield 'whereNotIn over a subquery that matches nothing' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereNotIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->whereIn('role', []);
                },
            ),
        ];
        yield 'whereNotExists over a subquery that matches nothing' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereNotExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->whereIn('role', []);
                },
            ),
        ];
        yield 'whereNotExists over a subquery limited to no rows' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereNotExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->whereColumn('grant.product_id', 'product.product_id')->limit(0);
                },
            ),
        ];
        yield 'orWhereNotIn over a nested subquery that matches nothing' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->orWhereNotIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->where(static function (QueryBuilder $nested): void {
                        $nested->whereIn('role', []);
                    });
                },
            ),
        ];
        yield 'three levels: IN over NOT IN over an empty IN' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->whereNotIn(
                        'role',
                        static function (QueryBuilder $inner): void {
                            $inner->table('role')->select('role_id')->whereIn('role_id', []);
                        },
                    );
                },
            ),
        ];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('subqueriesThatWidenWrites')]
    public function testDeleteRefusesSubqueriesThatWidenIt(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->delete();
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('subqueriesThatWidenWrites')]
    public function testUpdateRefusesSubqueriesThatWidenIt(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->update(['product_stock' => 0]);
    }

    /**
     * Constant conditions that can only narrow the write stay allowed
     *
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder}>
     */
    public static function narrowingWrites(): iterable
    {
        yield 'empty whereIn' => [static fn (QueryBuilder $q): QueryBuilder => $q->whereIn('product_id', [])];
        yield 'whereIn over a subquery that matches nothing' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->whereIn('role', []);
                },
            ),
        ];
        yield 'whereNotIn over a subquery with an empty NOT IN' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereNotIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->whereNotIn('role', []);
                },
            ),
        ];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('narrowingWrites')]
    public function testDeleteAllowsConditionsThatOnlyNarrowIt(Closure $apply): void
    {
        try {
            $apply($this->builder->table('product'))->delete();
            $this->fail('The unit-test connection cannot reach a database.');
        } catch (InvalidArgumentException $e) {
            $this->fail('Refused a narrowing condition: ' . $e->getMessage());
        } catch (DatabaseException) {
            // Reached the database layer: the statement was accepted
            $this->addToAssertionCount(1);
        }
    }

    // =========================================================================
    // RAW WHERE CLAUSES ARE PARENTHESIZED
    // =========================================================================

    public function testWhereRawIsParenthesizedSoItCannotEscapePrecedingConditions(): void
    {
        $sql = $this->builder
            ->table('product')
            ->where('tenant_id', 7)
            ->whereRaw('product_active = 1 OR product_featured = 1')
            ->toSql();

        $this->assertStringEndsWith('WHERE `tenant_id` = ? AND (product_active = 1 OR product_featured = 1)', $sql);
    }

    public function testOrWhereRawIsParenthesized(): void
    {
        $sql = $this->builder
            ->table('product')
            ->where('tenant_id', 7)
            ->orWhereRaw('a = 1 AND b = 2')
            ->toSql();

        $this->assertStringEndsWith('WHERE `tenant_id` = ? OR (a = 1 AND b = 2)', $sql);
    }

    public function testWhereRawInsideNestedGroupIsParenthesized(): void
    {
        $sql = $this->builder
            ->table('product')
            ->where('tenant_id', 7)
            ->where(static function (QueryBuilder $q): void {
                $q->whereRaw('a = 1 OR b = 2')->where('c', 3);
            })
            ->toSql();

        $this->assertStringEndsWith('WHERE `tenant_id` = ? AND ((a = 1 OR b = 2) AND `c` = ?)', $sql);
    }

    // =========================================================================
    // NESTED GROUPS CARRY CONDITIONS ONLY
    // =========================================================================

    /**
     * Clauses a where() closure group cannot carry: the group compiles its conditions only
     *
     * @return iterable<string, array{Closure(QueryBuilder): mixed}>
     */
    public static function clausesIgnoredInNestedGroups(): iterable
    {
        yield 'join' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->join('category', 'a.id', 'b.id')->where('a', 1),
        ];
        yield 'limit' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->limit(10)];
        yield 'offset' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->offset(10)];
        yield 'orderBy' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->orderBy('a')];
        yield 'groupBy' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->groupBy('a')];
        yield 'distinct' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->distinct()];
        yield 'select' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->select('a')];
        yield 'table' => [static fn (QueryBuilder $q): QueryBuilder => $q->table('other')->where('a', 1)];
        yield 'union' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->where('a', 1)->union($q->newQuery()->table('x')),
        ];
    }

    /**
     * @param Closure(QueryBuilder): mixed $apply
     */
    #[DataProvider('clausesIgnoredInNestedGroups')]
    public function testWhereClosureRejectsClausesItWouldDrop(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where(static function (QueryBuilder $q) use ($apply): void {
            $apply($q);
        });
    }

    /**
     * @param Closure(QueryBuilder): mixed $apply
     */
    #[DataProvider('clausesIgnoredInNestedGroups')]
    public function testOrWhereClosureRejectsClausesItWouldDrop(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->where('b', 2)->orWhere(static function (QueryBuilder $q) use ($apply): void {
            $apply($q);
        });
    }

    // =========================================================================
    // SUBQUERY UNIONS AND UNFILTERED SUBQUERIES IN WRITES
    // =========================================================================

    /**
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder}>
     */
    public static function subqueryFormsThatWidenWrites(): iterable
    {
        yield 'empty NOT IN in a union branch of an IN subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->where('role', 'admin')->union(
                        $sub->newQuery()->table('grant')->select('product_id')->whereNotIn('role', []),
                    );
                },
            ),
        ];
        yield 'empty NOT IN in a union branch of an EXISTS subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->where('role', 'admin')->unionAll(
                        $sub->newQuery()->table('grant')->whereNotIn('role', []),
                    );
                },
            ),
        ];
        yield 'whereExists over an unfiltered table' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->when(false, static fn (QueryBuilder $w): QueryBuilder => $w->where('a', 1));
                },
            ),
        ];
        yield 'whereIn over an unfiltered table' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('product')->select('product_id');
                },
            ),
        ];
        yield 'unfiltered union branch of a whereIn subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->where('role', 'admin')->union(
                        $sub->newQuery()->table('product')->select('product_id'),
                    );
                },
            ),
        ];
        yield 'unfiltered union branch of a whereExists subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->whereExists(
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->where('role', 'admin')->unionAll(
                        $sub->newQuery()->table('grant')->unionAll(
                            $sub->newQuery()->table('grant')->where('role', 'staff'),
                        ),
                    );
                },
            ),
        ];
        yield 'orWhereExists over an unfiltered table in a nested group' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->where(
                static function (QueryBuilder $group): void {
                    $group->where('a', 1)->orWhereExists(static function (QueryBuilder $sub): void {
                        $sub->table('grant');
                    });
                },
            ),
        ];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('subqueryFormsThatWidenWrites')]
    public function testDeleteRefusesSubqueryFormsThatWidenIt(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->delete();
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('subqueryFormsThatWidenWrites')]
    public function testUpdateRefusesSubqueryFormsThatWidenIt(Closure $apply): void
    {
        $this->expectException(InvalidArgumentException::class);

        $apply($this->builder->table('product')->where('product_active', 0))->update(['product_stock' => 0]);
    }

    public function testDeleteAllowsUnfilteredNotExistsSubquery(): void
    {
        try {
            $this->builder->table('product')->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->table('grant');
            })->delete();
            $this->fail('The unit-test connection cannot reach a database.');
        } catch (InvalidArgumentException $e) {
            $this->fail('Refused a narrowing condition: ' . $e->getMessage());
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }
    }

    // =========================================================================
    // NULL COMPARISONS
    // =========================================================================

    /**
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder, string}>
     */
    public static function nullComparisons(): iterable
    {
        yield '!= null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('x', '!=', null), '`x` IS NOT NULL'];
        yield '<> null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('x', '<>', null), '`x` IS NOT NULL'];
        yield '= null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('x', '=', null), '`x` IS NULL'];
        yield 'two-argument null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where('x', null), '`x` IS NULL'];
        yield 'array null' => [static fn (QueryBuilder $q): QueryBuilder => $q->where(['x' => null]), '`x` IS NULL'];
        yield 'list != null' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->where([['x', '!=', null]]),
            '`x` IS NOT NULL',
        ];
        yield 'orWhere != null' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->where('y', 1)->orWhere('x', '!=', null),
            '`y` = ? OR `x` IS NOT NULL',
        ];
        yield '<=> null keeps null-safe comparison' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->where('x', '<=>', null),
            '`x` <=> ?',
        ];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $apply
     */
    #[DataProvider('nullComparisons')]
    public function testNullComparisonsCompileToNullChecks(Closure $apply, string $expected): void
    {
        $sql = $apply($this->builder->table('t'))->toSql();

        $this->assertStringEndsWith('WHERE ' . $expected, $sql);
    }

    public function testNotEqualNullBindsNoOperatorAsValue(): void
    {
        $builder = $this->builder->table('t')->where('x', '!=', null);
        $builder->toSql();

        $this->assertNotContains('!=', $builder->getBindings());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operatorsWithoutNullMeaning(): iterable
    {
        yield '>' => ['>'];
        yield 'LIKE' => ['LIKE'];
        yield '<=' => ['<='];
    }

    #[DataProvider('operatorsWithoutNullMeaning')]
    public function testOrderingOperatorAgainstNullThrows(string $operator): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('t')->where('x', $operator, null);
    }

    public function testWhereWithColumnOnlyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('t')->where('x');
    }

    // =========================================================================
    // first() AND count() RESTORE STATE
    // =========================================================================

    public function testFirstRestoresLimitWhenTheQueryFails(): void
    {
        $builder = $this->builder->table('product')->where('a', 1);

        try {
            $builder->first();
            $this->fail('The unit-test connection cannot reach a database.');
        } catch (DatabaseException) {
            // expected
        }

        $this->assertStringNotContainsString('LIMIT', $builder->toSql());
    }

    public function testCountRestoresColumnsAndLimitWhenTheQueryFails(): void
    {
        $builder = $this->builder->table('product')->select('product_id')->where('a', 1);

        try {
            $builder->count();
            $this->fail('The unit-test connection cannot reach a database.');
        } catch (DatabaseException) {
            // expected
        }

        $this->assertStringStartsWith('SELECT `product_id` FROM', $builder->toSql());
        $this->assertStringNotContainsString('LIMIT', $builder->toSql());
    }

    public function testDeleteAllowsUnfilteredUnionBranchUnderNotIn(): void
    {
        try {
            $this->builder->table('product')->where('product_active', 0)->whereNotIn(
                'product_id',
                static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('product_id')->where('role', 'admin')->union(
                        $sub->newQuery()->table('product_lock')->select('product_id'),
                    );
                },
            )->delete();
            $this->fail('The unit-test connection cannot reach a database.');
        } catch (InvalidArgumentException $e) {
            $this->fail('Refused a narrowing condition: ' . $e->getMessage());
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }
    }

    // =========================================================================
    // BINDINGS IN SQL ORDER
    // =========================================================================

    /**
     * @return iterable<string, array{Closure(QueryBuilder): QueryBuilder, list<mixed>}>
     */
    public static function queriesWithBindingsBeyondWhere(): iterable
    {
        yield 'join binding' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->table('product')
                ->join('stock', static function (JoinClause $join): void {
                    $join->on('stock.product_id', '=', 'product.product_id')->where('stock.warehouse', 7);
                })
                ->where('product_active', 1),
            [7, 1],
        ];
        yield 'union binding' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->table('product')->select('product_id')
                ->where('product_active', 1)
                ->union($q->newQuery()->table('archive')->select('product_id')->where('archived_by', 'ops')),
            [1, 'ops'],
        ];
        yield 'selectSub binding' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->table('product')
                ->selectSub(static function (QueryBuilder $sub): void {
                    $sub->table('stock')->selectRaw('COUNT(*)')->where('stock.warehouse', 9);
                }, 'stock_count')
                ->where('product_active', 1),
            [9, 1],
        ];
        yield 'union and join bindings of a whereIn subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->table('product')
                ->where('product_active', 1)
                ->whereIn('product_id', static function (QueryBuilder $sub): void {
                    $sub->table('grant')->select('grant.product_id')
                        ->join('role', static function (JoinClause $join): void {
                            $join->on('role.role_id', '=', 'grant.role_id')->where('role.name', 'admin');
                        })
                        ->where('grant.level', 2)
                        ->union($sub->newQuery()->table('owner')->select('product_id')->where('user_id', 3));
                })
                ->where('product_stock', '>', 4),
            [1, 'admin', 2, 3, 4],
        ];
        yield 'union binding of a whereExists subquery' => [
            static fn (QueryBuilder $q): QueryBuilder => $q->table('product')
                ->whereExists(static function (QueryBuilder $sub): void {
                    $sub->table('grant')->where('role', 'admin')
                        ->unionAll($sub->newQuery()->table('owner')->where('user_id', 3));
                })
                ->where('product_active', 1),
            ['admin', 3, 1],
        ];
    }

    /**
     * @param Closure(QueryBuilder): QueryBuilder $build
     * @param list<mixed> $expected
     */
    #[DataProvider('queriesWithBindingsBeyondWhere')]
    public function testBindingsCoverEveryPlaceholderInSqlOrder(Closure $build, array $expected): void
    {
        $builder = $build($this->builder);
        $sql = $builder->toSql();

        $this->assertSame($expected, $builder->getBindings());
        $this->assertSame(substr_count($sql, '?'), count($builder->getBindings()));
    }

    public function testGetBindingsWithoutTableThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->where('product_active', 1)->getBindings();
    }

    // =========================================================================
    // REFUSAL MESSAGES POINT AT THE INPUT FIRST
    // =========================================================================

    public function testNullComparisonMessageAsksToCheckTheValueFirst(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/never matches\. Check where the value comes from first/');

        $this->builder->table('product')->where('product_stock', '>', null);
    }

    public function testEmptyClosureMessageAsksToCheckTheInputFirst(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Check the input that should have produced it first/');

        $this->builder->table('product')->where(static function (QueryBuilder $group): void {
            $group->when(false, static fn (QueryBuilder $w): QueryBuilder => $w->where('a', 1));
        });
    }

    public function testEmptyNotInMessageAsksToCheckTheListFirst(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Check why the list is empty first/');

        $this->builder->table('product')->whereNotIn('product_id', [])->delete();
    }

    public function testUnfilteredSubqueryMessageAsksToCheckTheConditionFirst(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Check why the subquery has no condition first/');

        $this->builder->table('product')->whereExists(static function (QueryBuilder $sub): void {
            $sub->table('grant');
        })->delete();
    }
}

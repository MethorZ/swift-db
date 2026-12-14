<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Security;

use InvalidArgumentException;
use MethorZ\SwiftDb\Bulk\BulkInsert;
use MethorZ\SwiftDb\Exception\QueryException;
use MethorZ\SwiftDb\Query\QueryBuilder;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use MethorZ\SwiftDb\Tests\Integration\Repository\ProductRepository;

/**
 * Identifiers, operators and directions can never change the statement structure (real MySQL)
 */
final class IdentifierInjectionIntegrationTest extends IntegrationTestCase
{
    private QueryBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new QueryBuilder($this->connection, $this->logger);
        $this->seedProducts();
    }

    public function testRepositoryPrimaryKeyNameCannotWidenADelete(): void
    {
        $repository = new class ($this->connection, $this->logger) extends ProductRepository {
            public function getPrimaryKeyColumn(): string
            {
                return 'product_id` > 0 OR `product_id';
            }
        };

        try {
            $repository->deleteById(1);
            $this->fail('A primary key name with a backtick must stay one (unknown) column');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Unknown column', $e->getMessage());
        }

        $this->assertSame(3, $this->productCount());
    }

    public function testBulkInsertColumnNameCannotInjectSql(): void
    {
        $bulk = new BulkInsert($this->connection, 'product', 1000);
        $bulk->add([
            'product_uuid' => '44444444-4444-4444-4444-444444444444',
            'product_name`, `product_price`) SELECT UUID(), user_password, 1 FROM user -- ' => 'x',
        ]);

        try {
            $bulk->flush();
            $this->fail('A column key with a backtick must stay one (unknown) column');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Unknown column', $e->getMessage());
        }

        $this->assertSame(3, $this->productCount());
    }

    public function testOrderByDirectionInjectionIsRejectedBeforeExecution(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->table('product')->orderBy('product_id', 'ASC, (SELECT SLEEP(5))')->get();
    }

    public function testLegitimateFormsStillWork(): void
    {
        $rows = $this->builder
            ->table('product as p')
            ->select(['p.product_id as id', 'c.category_name category'])
            ->leftJoin('category as c', 'p.product_category_id', '=', 'c.category_id')
            ->where('p.product_price', '>=', 0)
            ->orderBy('p.product_id', 'desc')
            ->get();

        $this->assertCount(3, $rows);
        $this->assertSame(['id', 'category'], array_keys($rows[0]));
        $this->assertEquals(3, $rows[0]['id']);
        $this->assertSame(3, $this->newBuilder()->table('product')->count('product.product_id'));
    }

    public function testRawMethodsCarryExpressions(): void
    {
        $rows = $this->builder
            ->table('product')
            ->select('product_category_id')
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw('product_category_id')
            ->orderByRaw('FIELD(product_category_id, 2, 1)')
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEquals(2, $rows[0]['product_category_id']);
    }

    private function newBuilder(): QueryBuilder
    {
        return new QueryBuilder($this->connection, $this->logger);
    }

    private function productCount(): int
    {
        $statement = $this->connection->getPdo()->query('SELECT COUNT(*) FROM product');
        $this->assertNotFalse($statement);
        $count = $statement->fetchColumn();
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}

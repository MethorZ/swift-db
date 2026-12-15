<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Bulk;

use MethorZ\SwiftDb\Bulk\BulkUpsert;
use MethorZ\SwiftDb\Tests\Integration\Entity\Product;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use MethorZ\SwiftDb\Tests\Integration\Repository\ProductRepository;

/**
 * Integration tests for bulk operations
 */
final class BulkOperationsIntegrationTest extends IntegrationTestCase
{
    private ProductRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new ProductRepository($this->connection, $this->logger);
    }

    public function testBulkInsert(): void
    {
        $bulk = $this->repository->bulkInsert();

        for ($i = 1; $i <= 10; $i++) {
            $product = $this->repository->create();
            $product->name = "Bulk Product {$i}";
            $product->price = $i * 10.0;
            $product->stock = $i * 5;
            $product->touchTimestamps();
            $product->generateUuid();
            $bulk->add($product);
        }

        $affected = $bulk->flush();

        $this->assertEquals(10, $affected);
        $this->assertEquals(10, $this->getTableCount('product'));
    }

    public function testBulkInsertWithBatching(): void
    {
        // Use reflection to set a smaller batch size on the repository for testing
        // (BulkInsert::$batchSize is readonly and set through its constructor)
        $reflection = new \ReflectionProperty($this->repository, 'bulkBatchSize');
        $reflection->setValue($this->repository, 5);

        $bulk = $this->repository->bulkInsert();

        for ($i = 1; $i <= 12; $i++) {
            $product = $this->repository->create();
            $product->name = "Batch Product {$i}";
            $product->price = $i * 5.0;
            $product->stock = $i;
            $product->touchTimestamps();
            $product->generateUuid();
            $bulk->add($product);
        }

        // After adding 12 items with batch size 5, 2 batches should have been flushed automatically
        // (5 + 5 = 10), leaving 2 pending
        $this->assertEquals(2, $bulk->getPendingCount());

        // Flush remaining
        $bulk->flush();

        $this->assertEquals(12, $this->getTableCount('product'));
    }

    public function testBulkInsertIgnore(): void
    {
        // Insert a product first
        $existing = $this->repository->create();
        $existing->name = 'Existing Product';
        $existing->price = 10.0;
        $existing->stock = 5;
        $existing->uuid = '00000000-0000-0000-0000-000000000001';
        $this->repository->save($existing);

        // Now try to bulk insert with same UUID (should be ignored due to unique constraint)
        $bulk = $this->repository->bulkInsert()->ignore();

        $product1 = $this->repository->create();
        $product1->name = 'Should Be Ignored';
        $product1->price = 20.0;
        $product1->stock = 10;
        $product1->uuid = '00000000-0000-0000-0000-000000000001'; // Same UUID
        $product1->touchTimestamps();
        $bulk->add($product1);

        $product2 = $this->repository->create();
        $product2->name = 'Should Be Inserted';
        $product2->price = 30.0;
        $product2->stock = 15;
        $product2->uuid = '00000000-0000-0000-0000-000000000002';
        $product2->touchTimestamps();
        $bulk->add($product2);

        $affected = $bulk->flush();

        // Only 1 should be inserted (the non-duplicate)
        $this->assertEquals(1, $affected);
        $this->assertEquals(2, $this->getTableCount('product'));

        // Verify the existing product was not changed
        $this->assertRowExists('product', [
            'product_uuid' => '00000000-0000-0000-0000-000000000001',
            'product_name' => 'Existing Product',
        ]);
    }

    public function testBulkUpsertOnDuplicateKeyUpdate(): void
    {
        $this->seedProducts();

        $bulk = $this->repository->bulkUpsert()
            ->onDuplicateKeyUpdate(['product_price', 'product_stock']);

        // Update existing product (by UUID)
        $existing = $this->repository->findOrFail(1);
        $existing->price = 999.99;
        $existing->stock = 999;
        $bulk->add($existing);

        // Add new product
        $new = $this->repository->create();
        $new->name = 'New Upsert Product';
        $new->price = 50.0;
        $new->stock = 25;
        $new->touchTimestamps();
        $new->generateUuid();
        $bulk->add($new);

        $affected = $bulk->flush();

        // 2 rows affected (1 insert + 1 update)
        $this->assertGreaterThanOrEqual(2, $affected);

        // Verify existing product was updated
        $updated = $this->repository->findOrFail(1);
        $this->assertEquals(999.99, $updated->price);
        $this->assertEquals(999, $updated->stock);

        // Verify new product was inserted
        $this->assertEquals(4, $this->getTableCount('product'));
    }

    public function testBulkUpsertWithIncrementOnDuplicate(): void
    {
        $this->seedProducts();

        $bulk = $this->repository->bulkUpsert()
            ->incrementOnDuplicate('product_stock');

        // Update existing product - stock should be incremented
        $existing = $this->repository->findOrFail(1);
        $originalStock = $existing->stock;
        $existing->stock = 10; // This will be added to existing stock
        $bulk->add($existing);

        $bulk->flush();

        // Verify stock was incremented
        $updated = $this->repository->findOrFail(1);
        $this->assertEquals($originalStock + 10, $updated->stock);
    }

    public function testBulkUpsertCustomExpressionReadsTheNewRowThroughTheAlias(): void
    {
        $this->seedProducts();

        $bulk = $this->repository->bulkUpsert()
            ->updateColumn('product_stock', 'product.product_stock + ' . BulkUpsert::ROW_ALIAS . '.product_stock * 2');

        $existing = $this->repository->findOrFail(1);
        $originalStock = $existing->stock;
        $existing->stock = 5;
        $bulk->add($existing);
        $bulk->flush();

        $this->assertEquals($originalStock + 10, $this->repository->findOrFail(1)->stock);
    }

    /**
     * Bulk statements are ordinary INSERTs, so the client charset check must not run after them and
     * lastInsertId() still reports the first row the statement inserted.
     */
    public function testBulkInsertAndUpsertKeepLastInsertId(): void
    {
        $insert = $this->repository->bulkInsert();

        for ($i = 1; $i <= 3; $i++) {
            $product = $this->repository->create();
            $product->name = "Id Product {$i}";
            $product->price = 1.0;
            $product->stock = 1;
            $product->touchTimestamps();
            $product->generateUuid();
            $insert->add($product);
        }

        $insert->flush();

        // setUp() truncates the table, so the first row of this statement has id 1.
        $this->assertSame('1', $this->connection->lastInsertId());

        $upsert = $this->repository->bulkUpsert()->onDuplicateKeyUpdate(['product_stock']);
        $new = $this->repository->create();
        $new->name = 'Upserted Product';
        $new->price = 2.0;
        $new->stock = 2;
        $new->touchTimestamps();
        $new->generateUuid();
        $upsert->add($new);
        $upsert->flush();

        $this->assertSame('4', $this->connection->lastInsertId());
    }

    public function testBulkInsertWithEntity(): void
    {
        $bulk = $this->repository->bulkInsert();

        $products = [];
        for ($i = 1; $i <= 5; $i++) {
            $product = new Product();
            $product->name = "Entity Product {$i}";
            $product->price = $i * 15.0;
            $product->stock = $i * 3;
            $product->touchTimestamps();
            $product->generateUuid();
            $products[] = $product;
        }

        $bulk->addMany($products);
        $affected = $bulk->flush();

        $this->assertEquals(5, $affected);
        $this->assertEquals(5, $this->getTableCount('product'));
    }

    public function testBulkInsertPerformance(): void
    {
        // Test that bulk insert is faster than individual inserts
        $bulk = $this->repository->bulkInsert();

        $start = microtime(true);

        for ($i = 1; $i <= 100; $i++) {
            $product = $this->repository->create();
            $product->name = "Performance Test Product {$i}";
            $product->price = $i * 1.5;
            $product->stock = $i;
            $product->touchTimestamps();
            $product->generateUuid();
            $bulk->add($product);
        }
        $bulk->flush();

        $bulkTime = microtime(true) - $start;

        // Verify all rows were inserted
        $this->assertEquals(100, $this->getTableCount('product'));

        // Should complete quickly (< 1 second for 100 rows)
        $this->assertLessThan(1.0, $bulkTime, 'Bulk insert took too long');
    }
}

<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Bulk;

use InvalidArgumentException;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use PHPUnit\Framework\TestCase;

/**
 * BulkInsert refuses rows that would silently insert other data than given, and stays below the placeholder limit
 */
final class BulkInsertValidationTest extends TestCase
{
    public function testRowWithAnExtraColumnIsRefused(): void
    {
        $bulk = $this->bulk();
        $bulk->add(['a' => 1, 'b' => 2]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('`c`');

        $bulk->add(['a' => 3, 'b' => 4, 'c' => 5]);
    }

    public function testRowWithAMissingColumnIsRefused(): void
    {
        $bulk = $this->bulk();
        $bulk->add(['a' => 1, 'b' => 2]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('`b`');

        $bulk->add(['a' => 3]);
    }

    public function testRefusedRowIsNotAddedAndTheBatchStaysUsable(): void
    {
        $bulk = $this->bulk();
        $bulk->add(['a' => 1, 'b' => 2]);

        try {
            $bulk->add(['a' => 3]);
            self::fail('The incomplete row must be refused');
        } catch (InvalidArgumentException) {
            // expected
        }

        $bulk->add(['b' => 5, 'a' => 4]);

        self::assertSame(2, $bulk->getPendingCount());
        self::assertSame([1, 2, 4, 5], $bulk->pendingParams());
    }

    public function testKeyOrderOfLaterRowsDoesNotMatter(): void
    {
        $bulk = $this->bulk();
        $bulk->addMany([['a' => 1, 'b' => 2], ['b' => 4, 'a' => 3]]);

        self::assertSame([1, 2, 3, 4], $bulk->pendingParams());
    }

    public function testExplicitNullIsStillAllowed(): void
    {
        $bulk = $this->bulk();
        $bulk->addMany([['a' => 1, 'b' => null], ['a' => 2, 'b' => 3]]);

        self::assertSame([1, null, 2, 3], $bulk->pendingParams());
    }

    public function testEmptyRowIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->bulk()->add([]);
    }

    public function testListRowWithoutColumnNamesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // The declared contract is a string-keyed row; this checks the runtime guard against a list
        $this->bulk()->add([1, 2, 3]); // @phpstan-ignore argument.type
    }

    public function testValueThatCannotBeEncodedAsJsonIsRefused(): void
    {
        $bulk = $this->bulk();

        try {
            $bulk->add(['a' => ['broken' => "\xB1\x31"]]);
            self::fail('Invalid UTF-8 cannot be stored as JSON');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('`a`', $e->getMessage());
            self::assertInstanceOf(\JsonException::class, $e->getPrevious());
        }

        self::assertSame(0, $bulk->getPendingCount());
    }

    public function testArrayValuesAreStoredAsJson(): void
    {
        $bulk = $this->bulk();
        $bulk->add(['a' => ['x' => 1]]);

        self::assertSame(['{"x":1}'], $bulk->pendingParams());
    }

    public function testBatchIsFlushedBeforeItExceedsTheServersPlaceholderLimit(): void
    {
        // 70 columns x 1000 rows would be 70000 placeholders; MySQL accepts at most 65535 per statement
        $columns = array_map(static fn (int $i): string => 'c' . $i, range(1, 70));
        $row = array_fill_keys($columns, 1);
        $bulk = $this->bulk(1000);

        for ($i = 0; $i < 1000; $i++) {
            $bulk->add($row);
        }
        $bulk->flush();

        self::assertSame([936 * 70, 64 * 70], $bulk->executedPlaceholders);
        self::assertSame(1000, $bulk->getTotalAffected());
    }

    public function testBatchSizeBelowThePlaceholderLimitStillApplies(): void
    {
        $bulk = $this->bulk(3);
        $bulk->addMany(array_fill(0, 7, ['a' => 1]));
        $bulk->flush();

        self::assertSame([3, 3, 1], $bulk->executedPlaceholders);
    }

    public function testMoreColumnsThanPlaceholdersAreRefused(): void
    {
        $row = array_fill_keys(array_map(static fn (int $i): string => 'c' . $i, range(1, 65536)), 1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65535');

        $this->bulk()->add($row);
    }

    private function bulk(int $batchSize = 1000): RecordingBulkInsert
    {
        $connection = new Connection(new ConnectionConfig('mysql:host=localhost;dbname=test', 'test', 'test'));

        return new RecordingBulkInsert($connection, 'product', $batchSize);
    }
}

<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Repository;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\DeadlockException;
use MethorZ\SwiftDb\Exception\DuplicateEntryException;
use MethorZ\SwiftDb\Exception\QueryException;
use MethorZ\SwiftDb\Tests\Entity\TestProduct;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Server errors reach the caller of a repository as the exception type that names them, with the PDOException chained
 *
 * SQLite file database; the MySQL errors are simulated by FailingStatement. Real-server behaviour:
 * RepositoryIntegrationTest.
 */
final class AbstractRepositoryErrorMappingTest extends TestCase
{
    private string $databaseFile;

    private Connection $connection;

    private TestProductRepository $repository;

    protected function setUp(): void
    {
        FailingStatement::reset();

        $file = tempnam(sys_get_temp_dir(), 'swiftdb-errors-');
        self::assertIsString($file);
        $this->databaseFile = $file;
        $this->connection = new Connection(
            new ConnectionConfig('sqlite:' . $file, '', '', [PDO::ATTR_STATEMENT_CLASS => [FailingStatement::class]]),
            'sqlite-file',
        );
        $this->connection->getPdo()->exec(
            'CREATE TABLE product (product_id INTEGER PRIMARY KEY, product_name TEXT, product_price REAL, '
            . 'product_uuid TEXT, product_created TEXT, product_updated TEXT)',
        );
        $this->repository = new TestProductRepository($this->connection);
    }

    protected function tearDown(): void
    {
        FailingStatement::reset();
        $this->connection->disconnect();

        if (is_file($this->databaseFile)) {
            unlink($this->databaseFile);
        }
    }

    public function testInsertThrowsDuplicateEntryExceptionForADuplicateKey(): void
    {
        $failure = FailingStatement::duplicateEntry();
        FailingStatement::$failNextExecute = $failure;
        $product = new TestProduct();
        $product->name = 'Widget';

        $thrown = self::thrown(fn () => $this->repository->save($product));

        self::assertInstanceOf(DuplicateEntryException::class, $thrown);
        self::assertSame($failure, $thrown->getPrevious(), 'The PDOException stays chained');
        self::assertStringStartsWith('INSERT INTO `product`', $thrown->getSql());
        self::assertContains('Widget', $thrown->getParams());
        self::assertFalse($product->isPersisted());
    }

    public function testExecuteThrowsDuplicateEntryExceptionForEveryDuplicateErrorCode(): void
    {
        foreach ([1062, 1569, 1586] as $code) {
            FailingStatement::$failNextExecute = FailingStatement::mysqlError('23000', $code, 'Duplicate entry');

            self::assertInstanceOf(
                DuplicateEntryException::class,
                self::thrown(fn (): int => $this->repository->exposeExecute('DELETE FROM product')),
                'MySQL error ' . $code,
            );
        }
    }

    public function testOtherErrorsStayAPlainQueryExceptionWithThePdoExceptionChained(): void
    {
        $failure = FailingStatement::mysqlError('42S22', 1054, "Unknown column 'x' in 'field list'");
        FailingStatement::$failNextExecute = $failure;

        $thrown = self::thrown(fn (): int => $this->repository->exposeExecute('DELETE FROM product'));

        self::assertSame(QueryException::class, $thrown::class);
        self::assertSame($failure, $thrown->getPrevious());
    }

    public function testDeadlockInExecuteKeepsThePdoExceptionChained(): void
    {
        $failure = FailingStatement::deadlock();
        FailingStatement::$failNextExecute = $failure;

        $thrown = self::thrown(fn (): int => $this->repository->exposeExecute('DELETE FROM product'));

        self::assertInstanceOf(DeadlockException::class, $thrown);
        self::assertSame($failure, $thrown->getPrevious());
    }

    public function testFetchMethodsMapADeadlockToDeadlockException(): void
    {
        FailingStatement::$failNextExecute = FailingStatement::deadlock();
        self::assertInstanceOf(
            DeadlockException::class,
            self::thrown(fn (): mixed => $this->repository->exposeFetchOne('SELECT * FROM product')),
        );

        FailingStatement::$failNextExecute = FailingStatement::deadlock();
        self::assertInstanceOf(
            DeadlockException::class,
            self::thrown(fn (): mixed => $this->repository->exposeFetchAll('SELECT * FROM product')),
        );
    }

    public function testFetchMethodsKeepThePdoExceptionChained(): void
    {
        $failure = FailingStatement::mysqlError('42S22', 1054, "Unknown column 'x' in 'field list'");
        FailingStatement::$failNextExecute = $failure;

        $thrown = self::thrown(fn (): mixed => $this->repository->exposeFetchAll('SELECT * FROM product'));

        self::assertSame(QueryException::class, $thrown::class);
        self::assertSame($failure, $thrown->getPrevious());
    }

    private static function thrown(callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('Expected an exception, nothing was thrown');
    }
}

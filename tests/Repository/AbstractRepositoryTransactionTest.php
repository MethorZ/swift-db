<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Repository;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\DatabaseException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * AbstractRepository::transaction() runs a unit of work in one transaction and never masks the callback's own error
 *
 * SQLite file database; the MySQL specifics (DDL ending a transaction) are covered by RepositoryIntegrationTest.
 */
final class AbstractRepositoryTransactionTest extends TestCase
{
    private string $databaseFile;

    private Connection $connection;

    private TestProductRepository $repository;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'swiftdb-transaction-');
        self::assertIsString($file);
        $this->databaseFile = $file;
        $this->connection = new Connection(new ConnectionConfig('sqlite:' . $file, '', ''), 'sqlite-file');
        $this->connection->getPdo()->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
        $this->repository = new TestProductRepository($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->acknowledgeTransactionLoss();
        $this->connection->disconnect();

        if (is_file($this->databaseFile)) {
            unlink($this->databaseFile);
        }
    }

    public function testTransactionCommitsAndReturnsTheCallbackResult(): void
    {
        $result = $this->repository->transaction(function (): string {
            $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['kept']);

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame([['name' => 'kept']], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testTransactionRollsBackAndRethrowsTheOriginalException(): void
    {
        $original = new RuntimeException('callback failed');

        $thrown = self::thrown(fn (): mixed => $this->repository->transaction(function () use ($original): never {
            $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['discarded']);

            throw $original;
        }));

        self::assertSame($original, $thrown);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testTransactionRethrowsTheOriginalExceptionWhenTheTransactionAlreadyEnded(): void
    {
        // A statement that commits implicitly (DDL on MySQL) leaves nothing to roll back: ROLLBACK would only fail
        // with "no active transaction" and hide the callback's error
        $original = new RuntimeException('callback failed after the transaction ended');

        $thrown = self::thrown(fn (): mixed => $this->repository->transaction(function () use ($original): never {
            $this->connection->getPdo()->exec('COMMIT');

            throw $original;
        }));

        self::assertSame($original, $thrown);
        self::assertFalse($this->connection->inTransaction());
    }

    public function testNestedTransactionThrowsAClearExceptionAndLeavesTheOuterTransactionIntact(): void
    {
        $nested = null;

        $this->repository->transaction(function () use (&$nested): void {
            $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['outer']);
            $nested = self::thrown(fn (): mixed => $this->repository->transaction(
                static fn (): int => 1,
            ));
            self::assertTrue($this->connection->inTransaction(), 'The refused nested call must not end the outer one');
        });

        self::assertInstanceOf(DatabaseException::class, $nested);
        self::assertStringContainsString('does not nest', $nested->getMessage());
        self::assertSame([['name' => 'outer']], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testTransactionInsideAManualTransactionIsRefusedWithoutEndingIt(): void
    {
        $this->repository->beginTransaction();
        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['manual']);

        $thrown = self::thrown(fn (): mixed => $this->repository->transaction(static fn (): int => 1));

        self::assertInstanceOf(DatabaseException::class, $thrown);
        self::assertTrue($this->connection->inTransaction());
        self::assertTrue($this->repository->commit());
        self::assertSame([['name' => 'manual']], $this->connection->fetchAll('SELECT name FROM items'));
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

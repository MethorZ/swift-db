<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\DeadlockException;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use MethorZ\SwiftDb\Tests\Repository\TestProductRepository;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A deadlock (1213), or a lock wait timeout (1205) under innodb_rollback_on_timeout, rolls the whole transaction
 * back on the server while the session stays alive
 *
 * SQLite file database; the MySQL errors are simulated. Real-server behaviour: DeadlockIntegrationTest.
 */
final class ConnectionServerRollbackTest extends TestCase
{
    private string $databaseFile;

    private Connection $connection;

    protected function setUp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'swiftdb-rollback-');
        self::assertIsString($file);
        $this->databaseFile = $file;
        $this->connection = new Connection(new ConnectionConfig('sqlite:' . $file, '', ''), 'sqlite-file');
        $this->connection->getPdo()->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
    }

    protected function tearDown(): void
    {
        $this->connection->acknowledgeTransactionLoss();
        $this->connection->disconnect();

        if (is_file($this->databaseFile)) {
            unlink($this->databaseFile);
        }
    }

    public function testDeadlockInsideATransactionRethrowsTheErrorAndMarksTheTransactionLost(): void
    {
        $this->connection->beginTransaction();
        $deadlock = self::deadlock();

        $thrown = self::thrown(
            fn (): mixed => $this->connection->executeWithReconnect(static fn (): mixed => throw $deadlock),
        );

        self::assertSame($deadlock, $thrown, 'The original deadlock error reaches the caller');
        self::assertTrue($this->connection->isTransactionLost());
        self::assertInstanceOf(
            TransactionLostException::class,
            self::thrown(fn (): int => $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['x'])),
        );
        self::assertInstanceOf(
            TransactionLostException::class,
            self::thrown(fn (): bool => $this->connection->commit()),
        );
    }

    public function testRollbackAfterADeadlockKeepsTheLiveSession(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['inside']);
        $generation = $this->connection->getSessionGeneration();
        self::thrown(fn (): mixed => $this->connection->executeWithoutReconnect(
            static fn (): mixed => throw self::deadlock(),
        ));

        self::assertTrue($this->connection->rollback());
        self::assertFalse($this->connection->isTransactionLost());
        self::assertFalse($this->connection->inTransaction());
        self::assertSame($generation, $this->connection->getSessionGeneration(), 'Session state (locks) survives');
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testDeadlockOutsideATransactionIsUnchanged(): void
    {
        $deadlock = self::deadlock();

        self::assertSame($deadlock, self::thrown(
            fn (): mixed => $this->connection->executeWithReconnect(static fn (): mixed => throw $deadlock),
        ));
        self::assertFalse($this->connection->isTransactionLost());
    }

    public function testLockWaitTimeoutWhoseRollbackScopeIsUnknownCountsAsLost(): void
    {
        // SQLite cannot answer @@innodb_rollback_on_timeout: the conservative reading is "transaction rolled back"
        $this->connection->beginTransaction();

        self::thrown(fn (): mixed => $this->connection->executeWithReconnect(
            static fn (): mixed => throw self::lockWaitTimeout(),
        ));

        self::assertTrue($this->connection->isTransactionLost());
    }

    public function testDeadlockRetryDoesNotRepeatAStatementInsideATransaction(): void
    {
        $repository = new TestProductRepository($this->connection);
        $this->connection->beginTransaction();
        $calls = 0;
        $operation = static function () use (&$calls): mixed {
            $calls++;

            throw DeadlockException::fromPdoException(self::deadlock());
        };

        $thrown = self::thrown(static fn (): mixed => $repository->exposeExecuteWithDeadlockRetry($operation));

        self::assertInstanceOf(DeadlockException::class, $thrown);
        self::assertSame(1, $calls);
    }

    public function testDeadlockRetryStillRetriesOutsideATransaction(): void
    {
        $repository = new TestProductRepository($this->connection);
        $calls = 0;
        $operation = static function () use (&$calls): string {
            if (++$calls < 3) {
                throw DeadlockException::fromPdoException(self::deadlock());
            }

            return 'done';
        };

        self::assertSame('done', $repository->exposeExecuteWithDeadlockRetry($operation));
        self::assertSame(3, $calls);
    }

    private static function deadlock(): PDOException
    {
        $exception = new PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; '
            . 'try restarting transaction',
        );
        $exception->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

        return $exception;
    }

    private static function lockWaitTimeout(): PDOException
    {
        $exception = new PDOException(
            'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction',
        );
        $exception->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];

        return $exception;
    }

    /**
     * @param callable(): mixed $action
     */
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

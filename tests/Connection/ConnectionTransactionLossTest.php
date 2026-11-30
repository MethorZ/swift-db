<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use MethorZ\SwiftDb\Bulk\BulkInsert;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use MethorZ\SwiftDb\Query\QueryBuilder;
use MethorZ\SwiftDb\Tests\Repository\TestProductRepository;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A lost connection inside a transaction is never retried or silently reconnected
 *
 * Uses an SQLite file database, so a reconnect sees the same data. The connection loss itself is simulated with the
 * PDOException MySQL raises (2006 server has gone away); the real-server behaviour is covered by the integration test.
 */
final class ConnectionTransactionLossTest extends TestCase
{
    private string $databaseFile;

    private Connection $connection;

    protected function setUp(): void
    {
        LosingStatement::reset();

        $file = tempnam(sys_get_temp_dir(), 'swiftdb-loss-');
        self::assertIsString($file);
        $this->databaseFile = $file;
        $this->connection = $this->newConnection();
        $this->connection->getPdo()->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
    }

    protected function tearDown(): void
    {
        LosingStatement::reset();
        $this->connection->acknowledgeTransactionLoss();
        $this->connection->disconnect();

        if (is_file($this->databaseFile)) {
            unlink($this->databaseFile);
        }
    }

    public function testLossInsideTransactionIsNotRetriedAndThrowsTransactionLostException(): void
    {
        $this->connection->beginTransaction();
        $generation = $this->connection->getSessionGeneration();
        $calls = 0;

        $operation = static function () use (&$calls): mixed {
            $calls++;

            throw LosingStatement::goneAway();
        };

        $e = self::thrown(
            TransactionLostException::class,
            fn (): mixed => $this->connection->executeWithReconnect($operation),
        );

        self::assertTrue($e->isCommitOutcomeUnknown(), 'SwiftDb cannot see which statement failed: it may commit');
        self::assertInstanceOf(PDOException::class, $e->getPrevious());
        self::assertSame(1, $calls, 'The statement must not be repeated');
        self::assertSame($generation + 1, $this->connection->getSessionGeneration(), 'The session end is recorded');
        self::assertFalse($this->connection->isConnected(), 'No silent reconnect');
        self::assertTrue($this->connection->isTransactionLost());
        self::assertTrue($this->connection->inTransaction(), 'The lost transaction still needs a rollback');
    }

    public function testTransactionLostExceptionIsAConnectionException(): void
    {
        $this->loseTransaction();

        $this->expectException(ConnectionException::class);

        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['x']);
    }

    /**
     * @return iterable<string, array{callable(Connection): mixed}>
     */
    public static function statementPaths(): iterable
    {
        yield 'getPdo' => [static fn (Connection $c): mixed => $c->getPdo()];
        yield 'prepare' => [static fn (Connection $c): mixed => $c->prepare('SELECT 1')];
        yield 'query' => [static fn (Connection $c): mixed => $c->query('SELECT 1')];
        yield 'execute' => [
            static fn (Connection $c): mixed => $c->execute('INSERT INTO items (name) VALUES (?)', ['x']),
        ];
        yield 'fetchOne' => [static fn (Connection $c): mixed => $c->fetchOne('SELECT 1 AS one')];
        yield 'fetchAll' => [static fn (Connection $c): mixed => $c->fetchAll('SELECT 1 AS one')];
        yield 'beginTransaction' => [static fn (Connection $c): mixed => $c->beginTransaction()];
        yield 'lastInsertId' => [static fn (Connection $c): mixed => $c->lastInsertId()];
        yield 'executeWithReconnect' => [
            static fn (Connection $c): mixed => $c->executeWithReconnect(static fn (): int => 1),
        ];
        yield 'executeWithoutReconnect' => [
            static fn (Connection $c): mixed => $c->executeWithoutReconnect(static fn (): int => 1),
        ];
        yield 'query builder select' => [
            static fn (Connection $c): mixed => (new QueryBuilder($c))->table('items')->get(),
        ];
        yield 'query builder insert' => [
            static fn (Connection $c): mixed => (new QueryBuilder($c))->table('items')->insert(['name' => 'x']),
        ];
        yield 'query builder update' => [
            static fn (Connection $c): mixed => (new QueryBuilder($c))->table('items')->where('id', 1)
                ->update(['name' => 'y']),
        ];
        yield 'query builder delete' => [
            static fn (Connection $c): mixed => (new QueryBuilder($c))->table('items')->where('id', 1)->delete(),
        ];
        yield 'bulk insert' => [
            static fn (Connection $c): mixed => (new BulkInsert($c, 'items'))->add(['name' => 'x'])->flush(),
        ];
        yield 'repository transaction helper' => [
            static fn (Connection $c): mixed => (new TestProductRepository($c))->transaction(static fn (): int => 1),
        ];
    }

    /**
     * @param callable(Connection): mixed $path
     */
    #[DataProvider('statementPaths')]
    public function testEveryPathRefusesToRunAfterALoss(callable $path): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['inside the lost transaction']);
        $this->loseTransaction();

        self::thrown(TransactionLostException::class, fn (): mixed => $path($this->connection));

        self::assertTrue($this->connection->isTransactionLost(), 'The loss stays until the caller rolls back');

        $this->connection->rollback();

        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'), 'Nothing may have been committed');
    }

    public function testCommitAfterALossFailsLoudlyAndCommitsNothing(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['inside the lost transaction']);
        $this->loseTransaction();

        $e = self::thrown(TransactionLostException::class, fn (): bool => $this->connection->commit());

        // The simulated loss gives SwiftDb no statement, so the refusal keeps the unknown outcome
        self::assertTrue($e->isCommitOutcomeUnknown());
        self::assertStringContainsString('nothing was repeated', $e->getMessage());

        self::assertTrue($this->connection->isTransactionLost());
        self::assertTrue($this->connection->rollback());
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testRollbackAcknowledgesTheLossAndTheNextStatementOpensANewSession(): void
    {
        $this->connection->beginTransaction();
        $this->loseTransaction();
        $generation = $this->connection->getSessionGeneration();

        self::assertTrue($this->connection->rollback());
        self::assertFalse($this->connection->isTransactionLost());
        self::assertFalse($this->connection->inTransaction());

        self::assertSame(['one' => 1], $this->connection->fetchOne('SELECT 1 AS one'));
        self::assertSame($generation + 1, $this->connection->getSessionGeneration());
    }

    public function testAcknowledgeTransactionLossIsAnExplicitReset(): void
    {
        $this->connection->beginTransaction();
        $this->loseTransaction();

        $this->connection->acknowledgeTransactionLoss();

        self::assertFalse($this->connection->isTransactionLost());
        self::assertSame(1, $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['after reset']));
    }

    public function testAcknowledgeWithoutALossKeepsTheSession(): void
    {
        $this->connection->getPdo();
        $generation = $this->connection->getSessionGeneration();

        $this->connection->acknowledgeTransactionLoss();

        self::assertTrue($this->connection->isConnected());
        self::assertSame($generation, $this->connection->getSessionGeneration());
    }

    public function testTransactionStartedDirectlyOnThePdoIsProtected(): void
    {
        $this->connection->getPdo()->beginTransaction();

        $this->expectException(TransactionLostException::class);

        $this->connection->executeWithReconnect(static fn (): mixed => throw LosingStatement::goneAway());
    }

    public function testRepositoryTransactionHelperRethrowsTheLossAndLeavesAUsableConnection(): void
    {
        $repository = new TestProductRepository($this->connection);

        // The loss reaches the caller, not masked by the rollback
        self::thrown(TransactionLostException::class, fn (): mixed => $repository->transaction(function (): void {
            $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['inside']);
            $this->connection->executeWithReconnect(static fn (): mixed => throw LosingStatement::goneAway());
        }));

        self::assertFalse($this->connection->isTransactionLost());
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testOtherErrorsInsideATransactionAreUnchanged(): void
    {
        $this->connection->beginTransaction();
        $syntaxError = new PDOException('SQLSTATE[HY000]: General error: 1 near "x": syntax error');

        $e = self::thrown(
            PDOException::class,
            fn (): mixed => $this->connection->executeWithReconnect(static fn (): mixed => throw $syntaxError),
        );

        self::assertSame($syntaxError, $e);

        self::assertFalse($this->connection->isTransactionLost());
        self::assertTrue($this->connection->inTransaction());
    }

    public function testDisconnectInsideATransactionCountsAsALoss(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['inside']);

        $this->connection->disconnect();

        self::assertTrue($this->connection->isTransactionLost());
        $this->expectException(TransactionLostException::class);

        $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['would autocommit']);
    }

    public function testReconnectInsideATransactionCountsAsALoss(): void
    {
        $this->connection->beginTransaction();

        $this->connection->reconnect();

        self::assertTrue($this->connection->isTransactionLost());
        self::assertTrue($this->connection->inTransaction());
    }

    public function testDisconnectOutsideATransactionIsNoLoss(): void
    {
        $this->connection->getPdo();

        $this->connection->disconnect();

        self::assertFalse($this->connection->isTransactionLost());
    }

    public function testLossOutsideATransactionStillReconnectsAndRetries(): void
    {
        $this->connection->getPdo();
        $generation = $this->connection->getSessionGeneration();
        $calls = 0;

        $result = $this->connection->executeWithReconnect(static function () use (&$calls): string {
            if ($calls++ === 0) {
                throw LosingStatement::goneAway();
            }

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(2, $calls);
        self::assertSame($generation + 2, $this->connection->getSessionGeneration(), 'Session end, then new session');
    }

    public function testRetriesOutsideATransactionAreBounded(): void
    {
        $calls = 0;

        $operation = static function () use (&$calls): mixed {
            if (++$calls > 20) {
                throw new LogicException('unbounded retry loop');
            }

            throw LosingStatement::goneAway();
        };

        $e = self::thrown(PDOException::class, fn (): mixed => $this->connection->executeWithReconnect($operation));

        self::assertTrue($this->connection->isConnectionLost($e));

        self::assertSame(4, $calls, 'One attempt plus three reconnects');
    }

    public function testSessionGenerationCountsEverySession(): void
    {
        self::assertSame(1, $this->connection->getSessionGeneration(), 'setUp opened the first session');

        $this->connection->reconnect();
        self::assertSame(3, $this->connection->getSessionGeneration(), 'Session end, then new session');

        $fresh = $this->newConnection();
        self::assertSame(0, $fresh->getSessionGeneration(), 'Not connected yet');
    }

    public function testExecuteDoesNotRepeatAWriteWhoseReplyWasLost(): void
    {
        $connection = $this->newConnection([PDO::ATTR_STATEMENT_CLASS => [LosingStatement::class, []]]);
        $connection->getPdo();
        $generation = $connection->getSessionGeneration();
        LosingStatement::$failNextExecutes = 1;

        $e = self::thrown(
            PDOException::class,
            static fn (): int => $connection->execute('INSERT INTO items (name) VALUES (?)', ['once']),
        );

        self::assertTrue($connection->isConnectionLost($e));

        self::assertSame(1, LosingStatement::$executions, 'The write may already be applied: never repeated');
        self::assertSame($generation + 1, $connection->getSessionGeneration(), 'Session end recorded, no reconnect');
        $connection->disconnect();
    }

    public function testReadsStillRetryAfterALostReply(): void
    {
        $connection = $this->newConnection([PDO::ATTR_STATEMENT_CLASS => [LosingStatement::class, []]]);
        $connection->getPdo()->exec("INSERT INTO items (name) VALUES ('a')");
        $generation = $connection->getSessionGeneration();
        LosingStatement::$failNextExecutes = 1;

        self::assertSame(['name' => 'a'], $connection->fetchOne('SELECT name FROM items'));
        self::assertSame(2, LosingStatement::$executions);
        self::assertSame($generation + 2, $connection->getSessionGeneration(), 'Session end, then new session');
        $connection->disconnect();
    }

    public function testExecuteWithoutReconnectReportsALossOutsideATransactionUnchanged(): void
    {
        $this->connection->getPdo();
        $generation = $this->connection->getSessionGeneration();
        $loss = LosingStatement::goneAway();

        $e = self::thrown(
            PDOException::class,
            fn (): mixed => $this->connection->executeWithoutReconnect(static fn (): mixed => throw $loss),
        );

        self::assertSame($loss, $e);

        self::assertFalse($this->connection->isTransactionLost());
        self::assertSame($generation + 1, $this->connection->getSessionGeneration(), 'Session end recorded');
    }

    public function testPersistentConnectionsStayUsableAndGuarded(): void
    {
        $connection = $this->newConnection([PDO::ATTR_PERSISTENT => true]);

        self::assertSame(['one' => 1], $connection->fetchOne('SELECT 1 AS one'));

        $connection->beginTransaction();
        $calls = 0;

        $operation = static function () use (&$calls): mixed {
            $calls++;

            throw LosingStatement::goneAway();
        };

        self::thrown(
            TransactionLostException::class,
            static fn (): mixed => $connection->executeWithReconnect($operation),
        );

        self::assertSame(1, $calls, 'The statement must not be repeated');
        self::assertTrue($connection->isTransactionLost());
        self::assertTrue($connection->rollback());
        self::assertFalse($connection->isTransactionLost());
        $connection->disconnect();
    }

    /**
     * @param array<int, mixed> $options
     */
    private function newConnection(array $options = []): Connection
    {
        return new Connection(new ConnectionConfig('sqlite:' . $this->databaseFile, '', '', $options), 'sqlite-file');
    }

    private function loseTransaction(): void
    {
        if (!$this->connection->inTransaction()) {
            $this->connection->beginTransaction();
        }

        self::thrown(
            TransactionLostException::class,
            fn (): mixed => $this->connection->executeWithReconnect(
                static fn (): mixed => throw LosingStatement::goneAway(),
            ),
        );
    }

    /**
     * Run an action that must throw and return what it threw
     *
     * @template T of Throwable
     *
     * @param class-string<T> $expected
     * @param callable(): mixed $action
     *
     * @return T
     */
    private static function thrown(string $expected, callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            self::assertInstanceOf($expected, $e, sprintf('Unexpected %s: %s', $e::class, $e->getMessage()));

            return $e;
        }

        self::fail(sprintf('Expected %s, nothing was thrown', $expected));
    }
}

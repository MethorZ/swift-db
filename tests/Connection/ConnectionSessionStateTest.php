<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use MethorZ\SwiftDb\Bulk\BulkInsert;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Session generation timing, BulkInsert leftovers, and server rollbacks other than deadlocks
 *
 * SQLite file database; losses are simulated with LosingStatement (the statement reached the server, its reply was
 * lost), real-server behaviour is covered by the integration tests.
 */
final class ConnectionSessionStateTest extends TestCase
{
    private string $databaseFile;

    private Connection $connection;

    protected function setUp(): void
    {
        LosingStatement::reset();
        $file = tempnam(sys_get_temp_dir(), 'swiftdb-state-');
        self::assertIsString($file);
        $this->databaseFile = $file;
        $this->connection = new Connection(
            new ConnectionConfig(
                'sqlite:' . $file,
                '',
                '',
                [PDO::ATTR_STATEMENT_CLASS => [LosingStatement::class, []]],
            ),
            'sqlite-file',
        );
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

    public function testSessionGenerationChangesWhenTheSessionIsDisconnected(): void
    {
        $generation = $this->connection->getSessionGeneration();

        $this->connection->disconnect();

        self::assertNotSame($generation, $this->connection->getSessionGeneration());
    }

    public function testSessionGenerationChangesAsSoonAsALossIsSeen(): void
    {
        $this->connection->beginTransaction();
        $generation = $this->connection->getSessionGeneration();

        $this->loseTransaction();

        self::assertNotSame($generation, $this->connection->getSessionGeneration(), 'Before any reconnect');
    }

    public function testPlainStatementLossReportsNothingCommitted(): void
    {
        $this->connection->beginTransaction();

        self::assertFalse($this->loseTransaction()->isCommitOutcomeUnknown());
    }

    public function testCommitAfterAKnownLossSaysNothingWasCommitted(): void
    {
        $this->connection->beginTransaction();
        $this->loseTransaction();

        $refusal = $this->thrown(fn (): bool => $this->connection->commit());

        self::assertInstanceOf(TransactionLostException::class, $refusal);
        self::assertFalse($refusal->isCommitOutcomeUnknown());
        self::assertStringContainsString('nothing was committed', $refusal->getMessage());
    }

    public function testCommitStatementLossHasAnUnknownOutcome(): void
    {
        $this->connection->beginTransaction();
        $this->connection->getPdo()->exec("INSERT INTO items (name) VALUES ('inside')");
        LosingStatement::$failNextExecutes = 1;

        $thrown = $this->thrown(fn (): int => $this->connection->execute('COMMIT'));

        self::assertInstanceOf(TransactionLostException::class, $thrown);
        self::assertTrue($thrown->isCommitOutcomeUnknown());
    }

    public function testWriteThroughAReadMethodIsNotRepeatedAfterALostReply(): void
    {
        LosingStatement::$failNextExecutes = 1;

        $thrown = $this->thrown(
            fn (): mixed => $this->connection->fetchOne('INSERT INTO items (name) VALUES (?)', ['x']),
        );

        self::assertInstanceOf(PDOException::class, $thrown);
        self::assertSame(1, LosingStatement::$executions, 'Sent once: the server may already have applied it');
    }

    public function testReadIsStillRepeatedAfterALostReply(): void
    {
        LosingStatement::$failNextExecutes = 1;

        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
        self::assertSame(2, LosingStatement::$executions);
    }

    public function testBulkLeftoversAfterARollbackAreDiscarded(): void
    {
        $this->connection->beginTransaction();
        $bulk = new BulkInsert($this->connection, 'items');
        $bulk->add(['name' => 'leftover']);
        $this->connection->rollback();

        unset($bulk);

        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'), 'Never written in autocommit');
    }

    public function testBulkLeftoversAfterALossAreDiscardedWithoutThrowing(): void
    {
        $this->connection->beginTransaction();
        $bulk = new BulkInsert($this->connection, 'items');
        $bulk->add(['name' => 'leftover']);
        $this->loseTransaction();

        unset($bulk);

        $this->connection->rollback();
        self::assertSame([], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testBulkLeftoversOutsideATransactionAreStillWrittenOnDestruct(): void
    {
        $bulk = new BulkInsert($this->connection, 'items');
        $bulk->add(['name' => 'flushed by the destructor']);

        unset($bulk);

        self::assertSame(
            [['name' => 'flushed by the destructor']],
            $this->connection->fetchAll('SELECT name FROM items'),
        );
    }

    public function testBulkLeftoversInsideTheSameTransactionAreStillWrittenOnDestruct(): void
    {
        $this->connection->beginTransaction();
        $bulk = new BulkInsert($this->connection, 'items');
        $bulk->add(['name' => 'same transaction']);

        unset($bulk);

        $this->connection->commit();
        self::assertSame([['name' => 'same transaction']], $this->connection->fetchAll('SELECT name FROM items'));
    }

    public function testLockTableFullInsideATransactionCountsAsAServerRollback(): void
    {
        $this->connection->beginTransaction();
        $lockTableFull = new PDOException(
            'SQLSTATE[HY000]: General error: 1206 The total number of locks exceeds the lock table size',
        );
        $lockTableFull->errorInfo = ['HY000', 1206, 'The total number of locks exceeds the lock table size'];

        $thrown = $this->thrown(
            fn (): mixed => $this->connection->executeWithoutReconnect(static fn (): mixed => throw $lockTableFull),
        );

        self::assertSame($lockTableFull, $thrown);
        self::assertTrue($this->connection->isTransactionLost());
    }

    private function loseTransaction(): TransactionLostException
    {
        LosingStatement::$failNextExecutes = 1;
        $thrown = $this->thrown(
            fn (): int => $this->connection->execute('INSERT INTO items (name) VALUES (?)', ['lost']),
        );
        self::assertInstanceOf(TransactionLostException::class, $thrown);

        return $thrown;
    }

    /**
     * @param callable(): mixed $action
     */
    private function thrown(callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('Expected an exception, nothing was thrown');
    }
}

<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Connection;

use MethorZ\SwiftDb\Bulk\BulkInsert;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\DeadlockException;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use MethorZ\SwiftDb\Tests\Integration\Entity\Product;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use MethorZ\SwiftDb\Tests\Integration\Repository\LockProbeRepository;
use PDO;
use PDOException;
use Throwable;

/**
 * A deadlock (1213) rolls the whole InnoDB transaction back, and so does a lock wait timeout (1205) when the server
 * runs with innodb_rollback_on_timeout=ON. Repeating the failed statement would run it in autocommit.
 *
 * The second session that deadlocks with the connection under test is a MySQL event (its own session), so the test
 * needs no process control. The event's transaction writes more rows, so InnoDB picks the connection under test as
 * the deadlock victim.
 */
final class DeadlockIntegrationTest extends IntegrationTestCase
{
    private const LOCK_TABLE = 'swiftdb_lock_probe';

    private const EVENT = 'swiftdb_deadlock_probe';

    private PDO $admin;

    private Connection $victim;

    private LockProbeRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = new PDO($this->dsn(), $this->username(), $this->password(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->admin->exec('DROP EVENT IF EXISTS ' . self::EVENT);
        $this->admin->exec('DROP TABLE IF EXISTS ' . self::LOCK_TABLE);
        $this->admin->exec('CREATE TABLE ' . self::LOCK_TABLE . ' (id INT PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
        $this->admin->exec('INSERT INTO ' . self::LOCK_TABLE . ' (id, v) VALUES (1, 0), (2, 0)');

        $this->victim = new Connection(
            new ConnectionConfig($this->dsn(), $this->username(), $this->password()),
            'victim',
        );
        $this->repository = new LockProbeRepository($this->victim);
    }

    protected function tearDown(): void
    {
        $this->victim->acknowledgeTransactionLoss();

        if ($this->victim->inTransaction()) {
            $this->victim->rollback();
        }

        $this->victim->disconnect();
        $this->waitForEvent();

        if ($this->admin->inTransaction()) {
            $this->admin->rollBack();
        }

        $this->admin->exec('DROP EVENT IF EXISTS ' . self::EVENT);
        $this->admin->exec('DROP TABLE IF EXISTS ' . self::LOCK_TABLE);

        parent::tearDown();
    }

    public function testDeadlockRetryInsideATransactionDoesNotRepeatTheStatement(): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['deadlock-marker', 'Marker']);
        $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');
        $this->scheduleDeadlockingSession('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');

        $thrown = $this->thrown(fn (): int => $this->repository->retrying(
            fn (): int => $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2'),
        ));

        self::assertInstanceOf(DeadlockException::class, $thrown, 'The deadlock reaches the caller unretried');
        $this->assertNoLaterStatementAutocommits();
        $this->waitForEvent();
        self::assertSame(1, $this->lockValue(2), 'Only the other session changed row 2: no autocommitted retry');
        self::assertSame(0, $this->countProducts('deadlock-marker', 'after-loss'));
    }

    public function testSaveInsideATransactionIsNotRepeatedAfterADeadlock(): void
    {
        $this->victim->execute($this->insertSql(), ['save-target', 'Original']);
        $product = $this->repository->find((int) $this->victim->lastInsertId());
        self::assertInstanceOf(Product::class, $product);

        $this->victim->beginTransaction();
        $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');
        $this->scheduleDeadlockingSession(
            "UPDATE product SET product_stock = product_stock + 1 WHERE product_uuid = 'save-target'",
        );

        $product->name = 'Changed in the lost transaction';
        $thrown = $this->thrown(function () use ($product): void {
            $this->repository->save($product);
        });

        self::assertInstanceOf(DeadlockException::class, $thrown);
        $this->assertNoLaterStatementAutocommits();
        $this->waitForEvent();
        $stmt = $this->admin->query("SELECT product_name FROM product WHERE product_uuid = 'save-target'");
        self::assertNotFalse($stmt);
        self::assertSame('Original', $stmt->fetchColumn(), 'The save was not repeated in autocommit');
    }

    public function testWholeTransactionIsStillRetriedOutsideATransaction(): void
    {
        $attempts = 0;

        $this->repository->retrying(function () use (&$attempts): void {
            $this->repository->transaction(function () use (&$attempts): void {
                $attempts++;
                $this->victim->execute($this->insertSql(), ['unit-' . $attempts, 'Unit']);
                $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');

                if ($attempts === 1) {
                    $this->scheduleDeadlockingSession('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
                }

                $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
            });
        });

        $this->waitForEvent();
        self::assertSame(2, $attempts, 'The whole unit was retried once');
        self::assertSame(0, $this->countProducts('unit-1'), 'The deadlocked attempt was rolled back');
        self::assertSame(1, $this->countProducts('unit-2'));
        self::assertSame(2, $this->lockValue(1));
        self::assertSame(2, $this->lockValue(2));
    }

    public function testDeadlockOnAHeldStatementIsRecordedAndTheHeldPdoRefusesAfterwards(): void
    {
        $pdo = $this->victim->getPdo();
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['held-marker', 'Marker']);
        $stmt = $this->victim->prepare('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
        $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');
        $this->scheduleDeadlockingSession('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');

        $thrown = $this->thrown(static fn (): bool => $stmt->execute());

        self::assertInstanceOf(PDOException::class, $thrown, 'The original deadlock error');
        self::assertSame(1213, ($thrown->errorInfo ?? [])[1] ?? null);
        self::assertTrue($this->victim->isTransactionLost(), 'Seen although the statement ran outside Connection');
        $refused = $this->thrown(
            static fn (): int|false => $pdo->exec(
                "INSERT INTO product (product_uuid, product_name) VALUES ('held-after', 'x')",
            ),
        );
        self::assertInstanceOf(TransactionLostException::class, $refused, 'The held PDO cannot autocommit');
        self::assertInstanceOf(TransactionLostException::class, $this->thrown(static fn (): bool => $stmt->execute()));
        $this->waitForEvent();
        self::assertSame(0, $this->countProducts('held-marker', 'held-after'));
    }

    public function testSqlRollbackClearsARecordedDeadlock(): void
    {
        $this->deadlockTheVictim();
        $generation = $this->victim->getSessionGeneration();

        $this->victim->execute('ROLLBACK');

        self::assertFalse($this->victim->isTransactionLost());
        self::assertSame($generation, $this->victim->getSessionGeneration(), 'The live session is kept');
        self::assertSame(['one' => 1], $this->victim->fetchOne('SELECT 1 AS one'));
    }

    public function testRollBackOnAHeldPdoClearsARecordedDeadlock(): void
    {
        $pdo = $this->victim->getPdo();
        $this->deadlockTheVictim();

        self::assertTrue($pdo->rollBack());

        self::assertFalse($this->victim->isTransactionLost());
        self::assertSame(['one' => 1], $this->victim->fetchOne('SELECT 1 AS one'));
    }

    public function testWholeUnitRetryIsNotBrokenByPendingBulkRows(): void
    {
        $attempts = 0;

        $this->repository->retrying(function () use (&$attempts): void {
            $this->repository->transaction(function () use (&$attempts): void {
                $attempts++;
                $bulk = new BulkInsert($this->victim, 'product');
                $bulk->add(['product_uuid' => 'bulk-' . $attempts, 'product_name' => 'Bulk']);
                $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');

                if ($attempts === 1) {
                    $this->scheduleDeadlockingSession('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
                }

                $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
                $bulk->flush();
            });
        });

        $this->waitForEvent();
        self::assertSame(2, $attempts);
        self::assertSame(0, $this->countProducts('bulk-1'), 'The rows of the deadlocked attempt were discarded');
        self::assertSame(1, $this->countProducts('bulk-2'));
    }

    public function testLockWaitTimeoutKeepsTheTransactionWhenTheServerRollsBackOnlyTheStatement(): void
    {
        if ($this->rollbackOnTimeout()) {
            self::markTestSkipped('Server runs with innodb_rollback_on_timeout=ON');
        }

        $this->victim->execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['timeout-kept', 'Kept']);
        $this->admin->beginTransaction();
        $this->admin->exec('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');

        $thrown = $this->thrown(fn (): int => $this->repository->retrying(
            fn (): int => $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2'),
        ));

        self::assertInstanceOf(DeadlockException::class, $thrown);
        self::assertFalse($this->victim->isTransactionLost(), 'Only the statement was rolled back');
        $this->admin->rollBack();
        self::assertTrue($this->victim->commit());
        self::assertSame(1, $this->countProducts('timeout-kept'));
    }

    public function testLockWaitTimeoutThatRolledBackTheTransactionIsNotRetried(): void
    {
        if (!$this->rollbackOnTimeout()) {
            self::markTestSkipped('Needs a server with innodb_rollback_on_timeout=ON');
        }

        $this->victim->execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['timeout-lost', 'Lost']);
        $this->admin->beginTransaction();
        $this->admin->exec('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');

        $started = microtime(true);
        $thrown = $this->thrown(fn (): int => $this->repository->retrying(
            fn (): int => $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2'),
        ));

        self::assertInstanceOf(DeadlockException::class, $thrown);
        self::assertLessThan(1.9, microtime(true) - $started, 'One lock wait, no retry');
        $this->admin->rollBack();
        $this->assertNoLaterStatementAutocommits();
        self::assertSame(0, $this->countProducts('timeout-lost', 'after-loss'));
    }

    private function deadlockTheVictim(): void
    {
        $this->victim->beginTransaction();
        $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1');
        $this->scheduleDeadlockingSession('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2');
        $thrown = $this->thrown(
            fn (): int => $this->repository->run('UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 2'),
        );
        self::assertInstanceOf(DeadlockException::class, $thrown);
        self::assertTrue($this->victim->isTransactionLost());
        $this->waitForEvent();
    }

    private function assertNoLaterStatementAutocommits(): void
    {
        self::assertTrue($this->victim->isTransactionLost(), 'The rolled-back transaction counts as lost');
        self::assertInstanceOf(
            TransactionLostException::class,
            $this->thrown(fn (): int => $this->victim->execute($this->insertSql(), ['after-loss', 'After'])),
        );
        self::assertInstanceOf(TransactionLostException::class, $this->thrown(fn (): bool => $this->victim->commit()));
        $generation = $this->victim->getSessionGeneration();
        self::assertTrue($this->victim->rollback());
        self::assertSame($generation, $this->victim->getSessionGeneration(), 'The live session is kept');
        self::assertSame(['one' => 1], $this->victim->fetchOne('SELECT 1 AS one'));
    }

    /**
     * Starts a second session (MySQL event) that locks $secondLock, then waits for the first row lock of the
     * connection under test, so the next statement of the connection under test on $secondLock deadlocks
     */
    private function scheduleDeadlockingSession(string $secondLock): void
    {
        $this->admin->exec(
            'CREATE EVENT ' . self::EVENT . ' ON SCHEDULE AT CURRENT_TIMESTAMP + INTERVAL 1 SECOND '
            . 'ON COMPLETION NOT PRESERVE DO BEGIN '
            . 'START TRANSACTION; '
            . 'INSERT INTO ' . self::LOCK_TABLE . ' (id, v) WITH RECURSIVE seq (n) AS '
            . '(SELECT 100 UNION ALL SELECT n + 1 FROM seq WHERE n < 199) SELECT n, 0 FROM seq; '
            . $secondLock . '; '
            . 'DO SLEEP(3); '
            . 'UPDATE ' . self::LOCK_TABLE . ' SET v = v + 1 WHERE id = 1; '
            . 'COMMIT; '
            . 'END',
        );
        // The event fires within two seconds and then holds $secondLock for three
        sleep(3);
    }

    private function waitForEvent(): void
    {
        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline) {
            $stmt = $this->admin->query(
                "SELECT COUNT(*) FROM information_schema.events WHERE event_name = '" . self::EVENT . "'",
            );
            $pending = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
            $ballast = $this->admin->query('SELECT COUNT(*) FROM ' . self::LOCK_TABLE . ' WHERE id >= 100');
            $done = $ballast !== false && (int) $ballast->fetchColumn() > 0;

            if ($pending === 0 && ($done || !$this->eventStarted())) {
                return;
            }

            usleep(200000);
        }

        self::fail('The deadlocking session did not finish');
    }

    private function eventStarted(): bool
    {
        $stmt = $this->admin->query(
            'SELECT COUNT(*) FROM information_schema.processlist WHERE id <> CONNECTION_ID() '
            . "AND (info LIKE 'DO SLEEP(3)%' OR info LIKE 'UPDATE " . self::LOCK_TABLE . "%' "
            . "OR info LIKE 'INSERT INTO " . self::LOCK_TABLE . "%')",
        );

        return $stmt !== false && (int) $stmt->fetchColumn() > 0;
    }

    private function rollbackOnTimeout(): bool
    {
        $stmt = $this->admin->query('SELECT @@innodb_rollback_on_timeout');

        return $stmt !== false && (int) $stmt->fetchColumn() === 1;
    }

    private function lockValue(int $id): int
    {
        $stmt = $this->admin->prepare('SELECT v FROM ' . self::LOCK_TABLE . ' WHERE id = ?');
        $stmt->execute([$id]);

        return (int) $stmt->fetchColumn();
    }

    private function thrown(callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('Expected an exception, nothing was thrown');
    }

    private function insertSql(): string
    {
        return 'INSERT INTO product (product_uuid, product_name) VALUES (?, ?)';
    }

    private function countProducts(string ...$uuids): int
    {
        $placeholders = implode(', ', array_fill(0, count($uuids), '?'));
        $stmt = $this->admin->prepare("SELECT COUNT(*) FROM product WHERE product_uuid IN ({$placeholders})");
        $stmt->execute($uuids);

        return (int) $stmt->fetchColumn();
    }

    private function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            getenv('DB_HOST') ?: '127.0.0.1',
            getenv('DB_PORT') ?: '33066',
            getenv('DB_DATABASE') ?: 'methorz_test',
        );
    }

    private function username(): string
    {
        return getenv('DB_USERNAME') ?: 'methorz';
    }

    private function password(): string
    {
        return getenv('DB_PASSWORD') ?: 'methorz';
    }
}

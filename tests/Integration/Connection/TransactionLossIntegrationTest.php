<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Connection;

use MethorZ\SwiftDb\Bulk\BulkInsert;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use MethorZ\SwiftDb\Query\QueryBuilder;
use MethorZ\SwiftDb\Tests\Integration\Entity\Product;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use MethorZ\SwiftDb\Tests\Integration\Repository\ProductRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Transaction loss against a real MySQL server: the session of the connection under test is killed
 * from a second session (KILL <id>), exactly what a server restart, a network drop or a timeout does.
 */
final class TransactionLossIntegrationTest extends IntegrationTestCase
{
    private const PROBE_TABLE = 'swiftdb_loss_probe';

    private const PROBE_PROCEDURE = 'swiftdb_loss_probe_write';

    private const PROBE_EVENT = 'swiftdb_loss_probe_kill';

    private const PROBE_HOLD_LOCK = 'swiftdb_loss_probe_hold';

    private PDO $admin;

    private Connection $victim;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = new PDO($this->dsn(), $this->username(), $this->password(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->victim = new Connection(
            new ConnectionConfig($this->dsn(), $this->username(), $this->password()),
            'victim',
        );
    }

    protected function tearDown(): void
    {
        $this->victim->acknowledgeTransactionLoss();

        if ($this->victim->inTransaction()) {
            $this->victim->rollback();
        }

        $this->victim->disconnect();
        $this->admin->exec('DROP EVENT IF EXISTS ' . self::PROBE_EVENT);
        $this->admin->exec('DROP PROCEDURE IF EXISTS ' . self::PROBE_PROCEDURE);
        $this->admin->exec('DROP TABLE IF EXISTS ' . self::PROBE_TABLE);

        parent::tearDown();
    }

    public function testReproductionAWriteAfterAKilledSessionNeverAutocommits(): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['before-loss', 'Before loss']);
        $this->killVictimSession();

        try {
            $this->victim->execute($this->insertSql(), ['failed-stmt', 'Failed statement']);
            self::fail('The statement after the loss must not be repeated on a new session');
        } catch (TransactionLostException $e) {
            self::assertFalse($e->isCommitOutcomeUnknown());
        }

        try {
            $this->victim->execute($this->insertSql(), ['after-loss', 'After loss']);
            self::fail('Later statements must be refused until the rollback');
        } catch (TransactionLostException) {
            // expected
        }

        try {
            $this->victim->commit();
            self::fail('commit() after the loss must fail loudly');
        } catch (TransactionLostException $e) {
            self::assertFalse($e->isCommitOutcomeUnknown());
        }

        self::assertSame(0, $this->countProducts('before-loss', 'failed-stmt', 'after-loss'), 'Nothing committed');
        self::assertTrue($this->victim->rollback());
        self::assertSame(0, $this->countProducts('before-loss', 'failed-stmt', 'after-loss'));
    }

    /**
     * @return iterable<string, array{callable(Connection, string): mixed}>
     */
    public static function writePaths(): iterable
    {
        yield 'Connection::execute' => [
            static fn (Connection $c, string $uuid): mixed => $c->execute(
                'INSERT INTO product (product_uuid, product_name) VALUES (?, ?)',
                [$uuid, 'x'],
            ),
        ];
        yield 'Connection::fetchOne' => [
            static fn (Connection $c, string $uuid): mixed => $c->fetchOne('SELECT ? AS uuid', [$uuid]),
        ];
        yield 'Connection::fetchAll' => [
            static fn (Connection $c, string $uuid): mixed => $c->fetchAll('SELECT ? AS uuid', [$uuid]),
        ];
        yield 'Connection::query' => [
            static fn (Connection $c, string $uuid): mixed => $c->query('SELECT 1'),
        ];
        yield 'Connection::prepare' => [
            static fn (Connection $c, string $uuid): mixed => $c->prepare('SELECT 1'),
        ];
        yield 'QueryBuilder::insert' => [
            static fn (Connection $c, string $uuid): mixed => (new QueryBuilder($c))->table('product')
                ->insert(['product_uuid' => $uuid, 'product_name' => 'x']),
        ];
        yield 'QueryBuilder::get' => [
            static fn (Connection $c, string $uuid): mixed => (new QueryBuilder($c))->table('product')->get(),
        ];
        yield 'BulkInsert::flush' => [
            static fn (Connection $c, string $uuid): mixed => (new BulkInsert($c, 'product'))
                ->add(['product_uuid' => $uuid, 'product_name' => 'x'])
                ->flush(),
        ];
        yield 'AbstractRepository::save' => [
            static function (Connection $c, string $uuid): mixed {
                $product = new Product();
                $product->uuid = $uuid;
                $product->name = 'x';
                (new ProductRepository($c))->save($product);

                return $product;
            },
        ];
        yield 'AbstractRepository::find' => [
            static fn (Connection $c, string $uuid): mixed => (new ProductRepository($c))->find(1),
        ];
    }

    /**
     * @param callable(Connection, string): mixed $path
     */
    #[DataProvider('writePaths')]
    public function testEveryPathReportsTheLossAndCommitsNothing(callable $path): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['before-loss', 'Before loss']);
        $this->killVictimSession();

        try {
            $path($this->victim, 'via-path');
            self::fail('The loss must be reported');
        } catch (TransactionLostException) {
            // expected
        }

        self::assertTrue($this->victim->isTransactionLost());
        self::assertTrue($this->victim->rollback());
        self::assertSame(0, $this->countProducts('before-loss', 'via-path'));
    }

    public function testRepositoryTransactionHelperReportsTheLoss(): void
    {
        $repository = new ProductRepository($this->victim);

        try {
            $repository->transaction(function () use ($repository): void {
                $first = new Product();
                $first->uuid = 'repo-first';
                $first->name = 'First';
                $repository->save($first);

                $this->killVictimSession();

                $second = new Product();
                $second->uuid = 'repo-second';
                $second->name = 'Second';
                $repository->save($second);
            });
            self::fail('The loss must reach the caller of transaction()');
        } catch (TransactionLostException) {
            // expected
        }

        self::assertFalse($this->victim->isTransactionLost(), 'transaction() rolled back, which acknowledges the loss');
        self::assertSame(0, $this->countProducts('repo-first', 'repo-second'));
    }

    public function testLossDuringCommitIsNeverReportedAsSuccess(): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['commit-loss', 'Commit loss']);
        $this->killVictimSession();

        try {
            $this->victim->commit();
            self::fail('A COMMIT whose reply was lost must not report success');
        } catch (TransactionLostException $e) {
            self::assertTrue($e->isCommitOutcomeUnknown());
            self::assertInstanceOf(PDOException::class, $e->getPrevious());
        }

        self::assertTrue($this->victim->isTransactionLost());

        try {
            $this->victim->commit();
            self::fail('The COMMIT must not be repeated');
        } catch (TransactionLostException) {
            // expected
        }

        self::assertTrue($this->victim->rollback(), 'The catch block can still roll back without masking the error');
    }

    public function testTransactionStartedDirectlyOnThePdoIsProtected(): void
    {
        $pdo = $this->victim->getPdo();
        $pdo->beginTransaction();
        $pdo->prepare($this->insertSql())->execute(['direct-before', 'Direct before']);
        $this->killVictimSession();

        try {
            $pdo->prepare($this->insertSql())->execute(['direct-during', 'Direct during']);
            self::fail('The dead session cannot run a statement');
        } catch (TransactionLostException $e) {
            // The PDO from getPdo() is guarded too: the loss is reported on the statement that saw it
            self::assertInstanceOf(PDOException::class, $e->getPrevious());
        }

        try {
            $this->victim->execute($this->insertSql(), ['direct-after', 'Direct after']);
            self::fail('A reconnecting method must not autocommit after a direct transaction was lost');
        } catch (TransactionLostException) {
            // expected
        }

        self::assertTrue($this->victim->rollback());
        self::assertSame(0, $this->countProducts('direct-before', 'direct-during', 'direct-after'));
    }

    public function testTransactionStartedWithSqlIsProtected(): void
    {
        $this->victim->getPdo()->exec('START TRANSACTION');
        $this->victim->execute($this->insertSql(), ['sql-before', 'SQL before']);
        $this->killVictimSession();

        $this->expectException(TransactionLostException::class);

        $this->victim->execute($this->insertSql(), ['sql-after', 'SQL after']);
    }

    public function testRollbackAfterAnUnnoticedLossDoesNotThrow(): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute($this->insertSql(), ['unnoticed', 'Unnoticed']);
        $this->killVictimSession();

        self::assertTrue($this->victim->rollback(), 'The server already discarded the transaction');
        self::assertFalse($this->victim->inTransaction());
        self::assertSame(['one' => 1], $this->victim->fetchOne('SELECT 1 AS one'));
    }

    public function testInactivityDisconnectInsideATransactionIsALoss(): void
    {
        $this->victim->beginTransaction();
        $this->victim->execute('SET SESSION wait_timeout = 1');
        sleep(3);

        $this->expectException(TransactionLostException::class);

        $this->victim->fetchOne('SELECT 1 AS one');
    }

    public function testSessionGenerationRevealsAReplacedSession(): void
    {
        $lock = $this->victim->fetchOne("SELECT GET_LOCK('swiftdb_loss_probe', 0) AS got");
        self::assertSame(['got' => 1], $lock);
        $lockSession = $this->victim->getSessionGeneration();

        $this->killVictimSession();
        $this->victim->fetchOne('SELECT 1 AS one');

        self::assertNotSame(
            $lockSession,
            $this->victim->getSessionGeneration(),
            'The lock holder can see the lock is gone',
        );
        $released = $this->victim->fetchOne("SELECT RELEASE_LOCK('swiftdb_loss_probe') AS released");
        self::assertNull($released['released'] ?? null, 'The new session does not hold the lock');
    }

    public function testOutsideATransactionReadsStillReconnect(): void
    {
        $this->victim->getPdo();
        $generation = $this->victim->getSessionGeneration();
        $this->killVictimSession();

        self::assertSame(['one' => 1], $this->victim->fetchOne('SELECT 1 AS one'));
        self::assertSame($generation + 2, $this->victim->getSessionGeneration(), 'Session end, then new session');
    }

    public function testOutsideATransactionAWriteToADeadSessionIsSentOnceAfterReconnecting(): void
    {
        $this->victim->getPdo();
        $generation = $this->victim->getSessionGeneration();
        $this->killVictimSession();

        self::assertSame(1, $this->victim->execute($this->insertSql(), ['idle-kill', 'Idle kill']));
        self::assertSame($generation + 2, $this->victim->getSessionGeneration(), 'Session end, then new session');
        self::assertSame(1, $this->countProducts('idle-kill'));
    }

    public function testOutsideATransactionAWriteTheServerAppliedIsNotRepeated(): void
    {
        $this->admin->exec(
            'CREATE TABLE ' . self::PROBE_TABLE
            . ' (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(20)) ENGINE=InnoDB',
        );
        $this->admin->exec(
            'CREATE PROCEDURE ' . self::PROBE_PROCEDURE . '() BEGIN '
            . 'INSERT INTO ' . self::PROBE_TABLE . " (note) VALUES ('once'); "
            . "DO GET_LOCK('" . self::PROBE_HOLD_LOCK . "', 30); END",
        );
        // The procedure blocks on this lock after its write; the event kills it only once it waits there
        $held = $this->admin->query("SELECT GET_LOCK('" . self::PROBE_HOLD_LOCK . "', 0)");
        self::assertNotFalse($held);
        self::assertSame(1, (int) $held->fetchColumn());
        $this->armKillWhenWaiting($this->admin, self::PROBE_EVENT, $this->victimSessionId(), ['User lock']);

        try {
            $this->victim->execute('CALL ' . self::PROBE_PROCEDURE . '()');
            self::fail('The lost write must be reported');
        } catch (PDOException $e) {
            self::assertTrue($this->victim->isConnectionLost($e));
        } finally {
            $this->admin->exec("DO RELEASE_LOCK('" . self::PROBE_HOLD_LOCK . "')");
        }

        $count = $this->admin->query('SELECT COUNT(*) FROM ' . self::PROBE_TABLE);
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn(), 'The server applied the write once; it was not repeated');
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

    private function victimSessionId(): int
    {
        $stmt = $this->victim->getPdo()->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function killVictimSession(): void
    {
        $sessionId = $this->victimSessionId();
        $this->admin->exec('KILL ' . $sessionId);
        $this->awaitSessionEnd($this->admin, $sessionId);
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

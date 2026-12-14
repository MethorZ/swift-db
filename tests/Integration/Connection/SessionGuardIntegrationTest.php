<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Connection;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use PDO;
use PDOException;
use Throwable;

/**
 * Losses seen on every way into the session: statements whose commit effect is unknown, statements prepared earlier,
 * the PDO from getPdo(), sessions with autocommit switched off
 */
final class SessionGuardIntegrationTest extends IntegrationTestCase
{
    private const DDL_TABLE = 'swiftdb_guard_ddl';

    private PDO $admin;

    /** @var list<Connection> */
    private array $victims = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = new PDO($this->dsn(), $this->username(), $this->password(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->admin->exec('DROP TABLE IF EXISTS ' . self::DDL_TABLE);
    }

    protected function tearDown(): void
    {
        foreach ($this->victims as $victim) {
            $victim->acknowledgeTransactionLoss();

            if ($victim->inTransaction()) {
                $victim->rollback();
            }

            $victim->disconnect();
        }

        $this->admin->exec('DROP TABLE IF EXISTS ' . self::DDL_TABLE);

        parent::tearDown();
    }

    public function testCommitStatementLostMidWayHasAnUnknownOutcome(): void
    {
        $victim = $this->victim();
        $victim->beginTransaction();
        $victim->execute($this->insertSql(), ['commit-sql', 'Commit SQL']);
        $this->kill($victim);

        $loss = $this->loss(static fn (): mixed => $victim->query('COMMIT'));

        self::assertTrue($loss->isCommitOutcomeUnknown(), 'A COMMIT that was sent may have been applied');
        self::assertStringNotContainsString('nothing of it was committed', $loss->getMessage());
    }

    public function testCommitThroughExecuteWithEmulatedPreparesHasAnUnknownOutcome(): void
    {
        $victim = $this->victim([PDO::ATTR_EMULATE_PREPARES => true]);
        $victim->beginTransaction();
        $victim->execute($this->insertSql(), ['commit-emulated', 'Commit emulated']);
        $this->kill($victim);

        self::assertTrue($this->loss(static fn (): int => $victim->execute('COMMIT'))->isCommitOutcomeUnknown());
    }

    public function testImplicitlyCommittingStatementLostMidWayHasAnUnknownOutcome(): void
    {
        $victim = $this->victim();
        $victim->beginTransaction();
        $victim->execute($this->insertSql(), ['ddl', 'DDL']);
        $this->kill($victim);

        $loss = $this->loss(static fn (): mixed => $victim->query('CREATE TABLE ' . self::DDL_TABLE . ' (id INT)'));

        self::assertTrue($loss->isCommitOutcomeUnknown());
    }

    public function testCommitInsideExecuteWithoutReconnectHasAnUnknownOutcome(): void
    {
        $victim = $this->victim();
        $victim->beginTransaction();
        $victim->execute($this->insertSql(), ['commit-raw', 'Commit raw']);
        $this->kill($victim);

        $loss = $this->loss(static fn (): mixed => $victim->executeWithoutReconnect(
            static fn (): int|false => $victim->getPdo()->exec('COMMIT'),
        ));

        self::assertTrue($loss->isCommitOutcomeUnknown());
    }

    public function testDirectPdoCommitLostIsReportedAndLaterStatementsAreRefused(): void
    {
        $victim = $this->victim();
        $pdo = $victim->getPdo();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO product (product_uuid, product_name) VALUES ('pdo-commit', 'PDO commit')");
        $this->kill($victim);

        $loss = $this->loss(static fn (): bool => $pdo->commit());

        self::assertTrue($loss->isCommitOutcomeUnknown());
        $refusal = $this->loss(fn (): int => $victim->execute($this->insertSql(), ['pdo-after', 'After']));
        self::assertTrue($refusal->isCommitOutcomeUnknown(), 'The refusal keeps the unknown outcome');
        self::assertSame(0, $this->countProducts('pdo-after'));
    }

    public function testStatementPreparedEarlierRecordsTheLossWhenExecutedLater(): void
    {
        $victim = $this->victim();
        $victim->beginTransaction();
        $stmt = $victim->prepare($this->insertSql());
        $stmt->execute(['prepared-before', 'Before']);
        $this->kill($victim);

        $loss = $this->loss(static fn (): bool => $stmt->execute(['prepared-after', 'After']));

        self::assertFalse($loss->isCommitOutcomeUnknown(), 'An INSERT cannot commit: nothing was committed');
        self::assertTrue($victim->isTransactionLost());
        self::assertTrue($victim->rollback());
        self::assertSame(0, $this->countProducts('prepared-before', 'prepared-after'));
    }

    public function testSessionGenerationChangesAsSoonAsALossIsSeenOnTheHeldPdo(): void
    {
        $victim = $this->victim();
        $pdo = $victim->getPdo();
        $generation = $victim->getSessionGeneration();
        $this->kill($victim);

        try {
            $pdo->query('SELECT 1');
            self::fail('The dead session cannot answer');
        } catch (PDOException $e) {
            self::assertTrue($victim->isConnectionLost($e));
        }

        self::assertNotSame($generation, $victim->getSessionGeneration(), 'Seen before any reconnect');
    }

    public function testAutocommitOffSessionIsNotReconnectedAfterALoss(): void
    {
        $victim = $this->victim();
        $victim->execute('SET autocommit = 0');
        $this->kill($victim);

        $this->loss(fn (): int => $victim->execute($this->insertSql(), ['autocommit-off', 'Autocommit off']));

        self::assertSame(0, $this->countProducts('autocommit-off'), 'Never autocommitted on a new session');
    }

    public function testAutocommitOffThroughThePdoAttributeIsNotReconnectedAfterALoss(): void
    {
        $victim = $this->victim([PDO::ATTR_AUTOCOMMIT => false]);
        $victim->getPdo();
        $this->kill($victim);

        $this->loss(fn (): int => $victim->execute($this->insertSql(), ['autocommit-attr', 'Autocommit attribute']));

        self::assertSame(0, $this->countProducts('autocommit-attr'));
    }

    public function testAutocommitSwitchedBackOnIsReconnectedAsBefore(): void
    {
        $victim = $this->victim();
        $victim->execute('SET autocommit = 0');
        $victim->execute('SET autocommit = 1');
        $this->kill($victim);

        self::assertSame(1, $victim->execute($this->insertSql(), ['autocommit-on', 'Autocommit on']));
        self::assertSame(1, $this->countProducts('autocommit-on'));
    }

    /**
     * @param array<int, mixed> $options
     */
    private function victim(array $options = []): Connection
    {
        $victim = new Connection(
            new ConnectionConfig($this->dsn(), $this->username(), $this->password(), $options),
            'victim',
        );
        $this->victims[] = $victim;

        return $victim;
    }

    private function loss(callable $action): TransactionLostException
    {
        try {
            $action();
        } catch (Throwable $e) {
            self::assertInstanceOf(
                TransactionLostException::class,
                $e,
                sprintf('Unexpected %s: %s', $e::class, $e->getMessage()),
            );

            return $e;
        }

        self::fail('Expected TransactionLostException, nothing was thrown');
    }

    private function kill(Connection $victim): void
    {
        $idStmt = $victim->getPdo()->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($idStmt);
        $sessionId = (int) $idStmt->fetchColumn();
        $this->admin->exec('KILL ' . $sessionId);
        $this->awaitSessionEnd($this->admin, $sessionId);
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

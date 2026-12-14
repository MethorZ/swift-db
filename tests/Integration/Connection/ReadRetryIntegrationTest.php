<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Connection;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use PDO;
use PDOException;

/**
 * Outside a transaction only clear reads are repeated after a lost reply; everything else is sent once. A
 * statement that failed while it was prepared (dead session) was not executed and may still be repeated.
 *
 * The session is killed while the statement runs by a MySQL event (its own session). The event kills only once the
 * statement waits at a known point (a lock the test holds, or SLEEP()), so the kill never lands before the write.
 */
final class ReadRetryIntegrationTest extends IntegrationTestCase
{
    private const PROBE_TABLE = 'swiftdb_retry_probe';

    private const PROBE_PROCEDURE = 'swiftdb_retry_probe_write';

    private const EVENT = 'swiftdb_retry_probe_kill';

    /**
     * Held by the admin session: the statement under test blocks on it after its write until it is killed
     */
    private const HOLD_LOCK = 'swiftdb_retry_probe_hold';

    private PDO $admin;

    private Connection $victim;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = new PDO($this->dsn(), $this->username(), $this->password(), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->dropProbe();
        $this->holdLock();
        $this->admin->exec(
            'CREATE TABLE ' . self::PROBE_TABLE
            . ' (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(20)) ENGINE=InnoDB',
        );
        $this->admin->exec(
            'CREATE PROCEDURE ' . self::PROBE_PROCEDURE . '() BEGIN '
            . 'INSERT INTO ' . self::PROBE_TABLE . " (note) VALUES ('once'); "
            . "SELECT GET_LOCK('" . self::HOLD_LOCK . "', 30) AS held; END",
        );
        $this->victim = new Connection(
            new ConnectionConfig($this->dsn(), $this->username(), $this->password()),
            'victim',
        );
    }

    protected function tearDown(): void
    {
        $this->victim->disconnect();
        $this->admin->exec("DO RELEASE_LOCK('" . self::HOLD_LOCK . "')");
        $this->dropProbe();

        parent::tearDown();
    }

    public function testWriteThroughQueryIsNotRepeatedAfterALostReply(): void
    {
        $this->killWhenWaiting('User lock');

        $this->expectLostConnection(fn (): mixed => $this->victim->query('CALL ' . self::PROBE_PROCEDURE . '()'));

        self::assertSame(1, $this->probeRows(), 'The server applied the write once; it was not sent again');
    }

    public function testWriteThroughFetchOneIsNotRepeatedAfterALostReply(): void
    {
        $this->killWhenWaiting('User lock');

        $this->expectLostConnection(fn (): mixed => $this->victim->fetchOne('CALL ' . self::PROBE_PROCEDURE . '()'));

        self::assertSame(1, $this->probeRows());
    }

    public function testSelectWithALockFunctionIsNotRepeatedAfterALostReply(): void
    {
        $this->killWhenWaiting('User lock');

        // A repeated statement would take the first lock on the new session, wait out the held one and return a row
        $this->expectLostConnection(fn (): mixed => $this->victim->fetchOne(
            "SELECT GET_LOCK('swiftdb_retry', 0) AS got, GET_LOCK('" . self::HOLD_LOCK . "', 30) AS held",
        ));
    }

    public function testPlainSelectIsStillRepeatedAfterALostReply(): void
    {
        $this->killWhenWaiting('User sleep');
        $generation = $this->victim->getSessionGeneration();

        self::assertSame(['slept' => 0], $this->victim->fetchOne('SELECT SLEEP(3) AS slept'));
        self::assertGreaterThan($generation, $this->victim->getSessionGeneration(), 'Killed, then run again');
    }

    public function testStatementThatFailedWhilePreparingIsStillRepeated(): void
    {
        $sessionId = $this->victimSessionId();
        $this->admin->exec('KILL ' . $sessionId);
        $this->awaitSessionEnd($this->admin, $sessionId);

        $row = $this->victim->fetchOne("SELECT GET_LOCK('swiftdb_retry_idle', 0) AS got");

        self::assertSame(['got' => 1], $row, 'The dead session failed at prepare: the statement never ran');
        $this->victim->fetchOne("SELECT RELEASE_LOCK('swiftdb_retry_idle') AS released");
    }

    private function killWhenWaiting(string $state): void
    {
        $this->armKillWhenWaiting($this->admin, self::EVENT, $this->victimSessionId(), [$state]);
    }

    private function holdLock(): void
    {
        $stmt = $this->admin->query("SELECT GET_LOCK('" . self::HOLD_LOCK . "', 0)");
        self::assertNotFalse($stmt);
        self::assertSame(1, (int) $stmt->fetchColumn(), 'The admin session holds the lock the statements wait on');
    }

    private function expectLostConnection(callable $action): void
    {
        try {
            $action();
        } catch (PDOException $e) {
            self::assertTrue($this->victim->isConnectionLost($e), $e->getMessage());

            return;
        }

        self::fail('The lost reply must be reported, not answered by a repeated statement');
    }

    private function victimSessionId(): int
    {
        $stmt = $this->victim->getPdo()->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function probeRows(): int
    {
        $stmt = $this->admin->query('SELECT COUNT(*) FROM ' . self::PROBE_TABLE);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function dropProbe(): void
    {
        $this->admin->exec('DROP EVENT IF EXISTS ' . self::EVENT);
        $this->admin->exec('DROP PROCEDURE IF EXISTS ' . self::PROBE_PROCEDURE);
        $this->admin->exec('DROP TABLE IF EXISTS ' . self::PROBE_TABLE);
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

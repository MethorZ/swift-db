<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Security;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Connection\GuardedStatement;
use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A statement that switches the session to a client character set in which a multi-byte character can swallow the
 * backtick that closes a quoted identifier (big5, cp932, gb18030, gbk, sjis) is undone and refused, however it is
 * spelled; ordinary statements run without any extra query
 *
 * The check of the session's character set when it opens is in ClientCharsetSessionIntegrationTest.
 */
final class ClientCharsetIntegrationTest extends IntegrationTestCase
{
    use ClientCharsetAssertions;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function charsetSwitches(): iterable
    {
        foreach (self::UNSAFE as $charset) {
            yield "SET NAMES {$charset} on Connection::execute()" => ['connection-execute', "SET NAMES {$charset}"];
            yield "SET CHARACTER SET {$charset} on the PDO" => ['pdo-exec', "SET CHARACTER SET {$charset}"];
            yield "SET character_set_client on the PDO ({$charset})" => [
                'pdo-query',
                "SET SESSION character_set_client = '{$charset}'",
            ];
            yield "prepared SET @@character_set_client ({$charset})" => [
                'pdo-prepare',
                "SET @@character_set_client = {$charset}",
            ];
            yield "executable comment SET NAMES {$charset}" => ['pdo-exec', "/*!40101 SET NAMES {$charset} */"];
            yield "SET CHAR SET {$charset}" => ['connection-execute', "SET CHAR SET {$charset}"];
            yield "versioned comment SET /*!50000NAMES {$charset} */" => [
                'connection-execute',
                "SET /*!50000NAMES {$charset} */",
            ];
        }

        yield 'comments between tokens' => ['pdo-exec', 'SET/**/NAMES/**/gbk'];
        yield 'lower case over lines after comments' => ['pdo-exec', "/* x */ -- y\nset\nnames\ngbk"];
        yield 'SET @@session.character_set_client' => [
            'connection-execute',
            "SET @@session.character_set_client = 'gbk'",
        ];
        yield 'character_set_client from a user variable' => [
            'pdo-exec-sequence',
            "SET @swiftdb_cs = 'gbk'; SET character_set_client = @swiftdb_cs",
        ];
        yield 'multi-statement behind a statement without result' => ['pdo-exec', 'DO 1; SET NAMES gbk'];
        yield 'multi-statement behind a quoted semicolon' => ['pdo-exec', "DO 'a;b'; SET NAMES gbk"];
        yield 'multi-statement behind -- and a control character' => ['pdo-exec', "DO 1 --\x01'\n; SET NAMES gbk"];
        yield 'multi-statement behind -- and a delete character' => ['pdo-exec', "DO 1 --\x7F'\n; SET NAMES gbk"];

        yield 'server-side prepared statement' => [
            'pdo-exec-sequence',
            "PREPARE swiftdb_cs FROM 'SET NAMES gbk'; EXECUTE swiftdb_cs",
        ];
    }

    #[DataProvider('charsetSwitches')]
    public function testSwitchingToUnsafeCharsetIsRefusedAndUndone(string $via, string $sql): void
    {
        $before = $this->sessionCharsets($this->connection);

        try {
            match ($via) {
                'connection-execute' => $this->connection->execute($sql),
                'pdo-exec' => $this->connection->getPdo()->exec($sql),
                'pdo-query' => $this->connection->getPdo()->query($sql),
                'pdo-prepare' => $this->connection->getPdo()->prepare($sql)->execute(),
                'pdo-exec-sequence' => array_map(
                    fn (string $statement): int|false => $this->connection->getPdo()->exec($statement),
                    explode('; ', $sql),
                ),
                default => self::fail('Unknown way ' . $via),
            };
            // A switch whose effect cannot be seen right away is refused before the next statement runs
            $this->connection->query('SELECT 1');
            self::fail('Switching the client character set to an unsafe one must be refused: ' . $sql);
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('utf8mb4', $e->getMessage());
        }

        $this->assertSame($before, $this->sessionCharsets($this->connection));
        $this->assertPayloadStaysOneIdentifier($this->connection);
    }

    /**
     * Statements of the caller's own statement class are not GuardedStatement: the switch is caught before the next
     * statement SwiftDb prepares or runs
     */
    public function testSwitchThroughUnguardedStatementClassIsRefusedBeforeTheNextStatement(): void
    {
        $connection = new Connection(new ConnectionConfig(
            $this->dsn(';charset=utf8mb4'),
            $this->username(),
            $this->password(),
            [PDO::ATTR_STATEMENT_CLASS => [PDOStatement::class]],
        ), 'own-statement-class');

        $this->assertNotInstanceOf(GuardedStatement::class, $connection->getPdo()->prepare('SELECT 1'));

        try {
            $connection->execute('SET NAMES gbk');
            $connection->query('SELECT 1');
            self::fail('SET NAMES gbk must be refused before the next statement');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('gbk', $e->getMessage());
        }

        $this->assertSame('utf8mb4', $this->clientCharset($connection));
        $this->assertPayloadStaysOneIdentifier($connection);
    }

    /**
     * The check query would reset lastInsertId(), ROW_COUNT() and FOUND_ROWS(): ordinary statements trigger none,
     * also when a table, column or literal is named like a character set statement
     */
    public function testOrdinaryStatementsKeepLastInsertIdAndRowCount(): void
    {
        $this->connection->execute(
            'CREATE TEMPORARY TABLE swiftdb_cs_names '
            . '(id INT AUTO_INCREMENT PRIMARY KEY, `names` VARCHAR(40), `charset` VARCHAR(40), `character` INT)',
        );

        try {
            $this->connection->execute(
                'INSERT INTO swiftdb_cs_names (`names`, `charset`, `character`) VALUES (?, ?, 1)',
                ['SET NAMES gbk', 'CHARACTER SET gbk'],
            );
            $this->connection->execute(
                "INSERT INTO swiftdb_cs_names (`names`, `charset`, `character`) VALUES ('a; SET NAMES gbk', ?, 2)",
                ['EXECUTE x'],
            );
            $this->assertSame('2', $this->connection->lastInsertId());

            $this->assertSame(2, $this->connection->execute("UPDATE swiftdb_cs_names SET `charset` = 'names'"));
            $this->assertEquals(2, $this->connection->query('SELECT ROW_COUNT()')->fetchColumn());

            $this->connection->fetchAll('SELECT SQL_CALC_FOUND_ROWS `names` FROM swiftdb_cs_names LIMIT 1');
            $this->assertEquals(2, $this->connection->query('SELECT FOUND_ROWS()')->fetchColumn());
        } finally {
            $this->connection->execute('DROP TEMPORARY TABLE swiftdb_cs_names');
        }
    }

    /**
     * With emulated prepares query() can send several statements: the check waits until the caller has read the
     * results, then runs before the next statement
     */
    public function testMultiStatementQueryKeepsItsResults(): void
    {
        $connection = new Connection(
            $this->config(';charset=utf8mb4', [PDO::ATTR_EMULATE_PREPARES => true]),
            'multi-statement',
        );

        $statement = $connection->query('SET NAMES utf8mb4; SELECT 1 AS one');
        $this->assertTrue($statement->nextRowset());
        $this->assertEquals(1, $statement->fetchColumn());
        $statement->closeCursor();
        $this->assertEquals(2, $connection->query('SELECT 2')->fetchColumn());

        $statement = $connection->query('SET NAMES gbk; SELECT 1 AS one');
        $this->assertTrue($statement->nextRowset());
        $this->assertEquals(1, $statement->fetchColumn());
        $statement->closeCursor();
        $this->assertRefused(static fn () => $connection->query('SELECT 2'), 'gbk');
        $this->assertSame('utf8mb4', $this->clientCharset($connection));
        $this->assertPayloadStaysOneIdentifier($connection);
    }

    /**
     * A failing check does not report a statement as failed that already ran: the check is repeated before the
     * next statement, which fails as it would without SwiftDb (PDO leaves the second result of exec() unread)
     */
    public function testFailingCheckAfterAStatementIsRepeatedBeforeTheNextOne(): void
    {
        $connection = new Connection($this->config(';charset=utf8mb4'), 'unread-result');

        $this->assertSame(0, $connection->getPdo()->exec('SELECT 1; SET NAMES utf8mb4'));

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('2014');

        $connection->query('SELECT 2');
    }

    public function testRefusedSwitchRestoresTheCollationSetBefore(): void
    {
        $this->connection->execute('SET collation_connection = utf8mb4_bin');

        try {
            $this->assertRefused(fn () => $this->connection->execute('SET NAMES gbk'), 'gbk');
            $this->assertSame(['utf8mb4', 'utf8mb4', 'utf8mb4_bin'], $this->sessionCharsets($this->connection));
        } finally {
            $this->connection->execute('SET NAMES utf8mb4');
        }
    }

    /**
     * A literal with a backslash before a quote is one statement or several depending on the SQL mode: the check of
     * such an ordinary statement waits until before the next statement, so lastInsertId() describes the INSERT
     */
    public function testUnclearLiteralKeepsLastInsertId(): void
    {
        $pdo = $this->connection->getPdo();
        $pdo->exec('CREATE TEMPORARY TABLE swiftdb_cs_literal (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(40))');

        try {
            $pdo->exec("INSERT INTO swiftdb_cs_literal (v) VALUES ('C:\\\\x; y')");
            $this->assertSame('1', $pdo->lastInsertId());

            $quoted = $pdo->quote("it's; fine");
            $this->assertIsString($quoted);
            $pdo->exec('INSERT INTO swiftdb_cs_literal (v) VALUES (' . $quoted . ')');
            $this->assertSame('2', $pdo->lastInsertId());

            $this->assertSame(
                [['C:\\x; y'], ["it's; fine"]],
                $this->connection->query('SELECT v FROM swiftdb_cs_literal ORDER BY id')->fetchAll(PDO::FETCH_NUM),
            );
        } finally {
            $pdo->exec('DROP TEMPORARY TABLE swiftdb_cs_literal');
        }
    }

    /**
     * Read with backslash escapes this is one statement; with NO_BACKSLASH_ESCAPES the literal 'a\' ends at its
     * second quote and SET NAMES runs. The waiting check refuses the switch before the next statement.
     */
    public function testSwitchBehindAnUnclearLiteralIsRefusedBeforeTheNextStatement(): void
    {
        $connection = new Connection($this->config(';charset=utf8mb4'), 'no-backslash-escapes');
        $connection->execute("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'");

        $this->assertRefused(static function () use ($connection): void {
            $connection->getPdo()->exec("DO 'a\\'; SET NAMES gbk; DO '1'");
            $connection->query('SELECT 1');
        }, 'gbk');

        $this->assertSame('utf8mb4', $this->clientCharset($connection));
    }

    /**
     * PDO::NULL_TO_STRING turns a results character set of NULL into '': the session stays usable, and a refused
     * switch restores NULL
     */
    public function testResultsCharsetNullWithNullToString(): void
    {
        $connection = new Connection(
            $this->config(';charset=utf8mb4', [PDO::ATTR_ORACLE_NULLS => PDO::NULL_TO_STRING]),
            'null-to-string',
        );
        $connection->execute('SET character_set_results = NULL');
        $this->assertEquals(1, $connection->query('SELECT 1')->fetchColumn());

        $this->assertRefused(static fn () => $connection->execute('SET NAMES gbk'), 'gbk');

        $this->assertEquals(1, $connection->query('SELECT @@character_set_results IS NULL')->fetchColumn());
        $this->assertSame('utf8mb4', $this->clientCharset($connection));
    }

    /**
     * The server restores the client character set when a stored procedure returns, also after SET NAMES or a
     * prepared statement inside it, so CALL is not checked (the results character set is not restored, but it does
     * not change how statements are read)
     */
    public function testStoredProcedureCannotLeaveAnUnsafeCharset(): void
    {
        $this->connection->execute('DROP PROCEDURE IF EXISTS swiftdb_cs_switch');
        $this->connection->execute(
            "CREATE PROCEDURE swiftdb_cs_switch() BEGIN SET NAMES gbk; SET @swiftdb_cs_q = 'SET NAMES sjis'; "
            . 'PREPARE swiftdb_cs_s FROM @swiftdb_cs_q; EXECUTE swiftdb_cs_s; DEALLOCATE PREPARE swiftdb_cs_s; END',
        );

        try {
            $this->connection->execute('CALL swiftdb_cs_switch()');
            $this->assertSame('utf8mb4', $this->clientCharset($this->connection));
            $this->assertPayloadStaysOneIdentifier($this->connection);
        } finally {
            $this->connection->execute('DROP PROCEDURE swiftdb_cs_switch');
            $this->connection->execute('SET NAMES utf8mb4');
        }
    }

    public function testDirectSetIsRefusedAtOnce(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('switched the client character set to gbk');

        $this->connection->getPdo()->exec('SET NAMES gbk');
    }

    public function testStatementsMentioningCharsetsKeepWorking(): void
    {
        $rows = $this->connection->fetchAll(
            "SELECT CONVERT('x' USING utf8mb4) AS names, 'CHARACTER SET gbk' AS charset",
        );

        $this->assertSame([['names' => 'x', 'charset' => 'CHARACTER SET gbk']], $rows);
        $this->assertSame('utf8mb4', $this->clientCharset($this->connection));
    }

    public function testSwitchInsideATransactionKeepsTheTransaction(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute(
            'INSERT INTO product (product_uuid, product_name) VALUES (?, ?)',
            ['44444444-4444-4444-4444-444444444444', 'kept'],
        );

        try {
            $this->connection->execute('SET NAMES gbk');
            self::fail('SET NAMES gbk must be refused');
        } catch (ConnectionException) {
            // Refused and undone; the transaction goes on
        }

        $this->assertTrue($this->connection->inTransaction());
        $this->assertFalse($this->connection->isTransactionLost());
        $this->assertSame('utf8mb4', $this->clientCharset($this->connection));
        $this->connection->rollback();
        $this->assertSame(0, $this->getTableCount('product'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function safeSwitches(): iterable
    {
        yield 'latin1' => ['SET NAMES latin1', 'latin1'];
        yield 'utf8mb3' => ['SET NAMES utf8mb3', 'utf8mb3'];
        yield 'ascii character_set_client' => ["SET character_set_client = 'ascii'", 'ascii'];
    }

    #[DataProvider('safeSwitches')]
    public function testSwitchingToSafeCharsetStillWorks(string $sql, string $expected): void
    {
        $this->connection->execute($sql);

        $this->assertSame($expected, $this->clientCharset($this->connection));

        // A later unsafe switch goes back to the last safe character set, not the one of the connect
        try {
            $this->connection->execute('SET NAMES sjis');
            self::fail('SET NAMES sjis must be refused');
        } catch (ConnectionException) {
            $this->assertSame($expected, $this->sessionCharsets($this->connection)[0]);
        } finally {
            $this->connection->execute('SET NAMES utf8mb4');
        }
    }
}

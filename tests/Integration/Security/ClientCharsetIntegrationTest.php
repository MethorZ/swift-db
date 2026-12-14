<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Security;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Connection\ConnectionManager;
use MethorZ\SwiftDb\Connection\GuardedStatement;
use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Query\QueryBuilder;
use MethorZ\SwiftDb\Tests\Integration\IntegrationTestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * No session runs with a client character set in which a multi-byte character can swallow the backtick that
 * closes a quoted identifier (big5, cp932, gb18030, gbk, sjis), wherever that character set comes from
 *
 * The server-default cases depend on how the server is configured: against a server whose default character set is
 * one of these, the connection must be refused; against any other server it must work unchanged.
 */
final class ClientCharsetIntegrationTest extends IntegrationTestCase
{
    private const UNSAFE = ['big5', 'cp932', 'gb18030', 'gbk', 'sjis'];

    /**
     * "中" is E4 B8 AD in UTF-8; read as gbk, big5, cp932 or sjis, AD and the next backtick form one character
     */
    private const PAYLOAD = '`中`` DESC#`';

    /**
     * @return iterable<string, array{string}>
     */
    public static function dsnCharsets(): iterable
    {
        yield 'no charset in the DSN (server default)' => [''];
        yield 'charset=utf8mb4 in the DSN' => [';charset=utf8mb4'];
    }

    #[DataProvider('dsnCharsets')]
    public function testSessionCharsetDecidesWhetherTheConnectionIsUsable(string $dsnSuffix): void
    {
        $actual = $this->plainSessionCharset($dsnSuffix);
        $connection = new Connection($this->config($dsnSuffix), 'server-default');

        if (!in_array($actual, self::UNSAFE, true)) {
            $this->assertSame($actual, $this->clientCharset($connection));
            $this->assertPayloadStaysOneIdentifier($connection);

            return;
        }

        $this->assertRefused(static fn () => $connection->query('SELECT 1'), $actual);
        $this->assertRefused(static fn () => $connection->getPdo(), $actual);
        $this->assertRefused(static fn () => (new QueryBuilder($connection))->table('product')
            ->orderBy(self::PAYLOAD)->get(), $actual);
        $this->assertRefused(static fn () => $connection->reconnect(), $actual);
        $this->assertFalse($connection->isConnected());
    }

    #[DataProvider('dsnCharsets')]
    public function testReadReplicaWithUnsafeSessionCharsetIsRefused(string $dsnSuffix): void
    {
        $actual = $this->plainSessionCharset($dsnSuffix);
        $manager = new ConnectionManager([
            'default' => 'primary',
            'read_from' => 'replica',
            'connections' => [
                'primary' => $this->configArray(';charset=utf8mb4'),
                'replica' => $this->configArray($dsnSuffix),
            ],
        ]);

        $this->assertSame('utf8mb4', $this->clientCharset($manager->getWriteConnection()));

        if (!in_array($actual, self::UNSAFE, true)) {
            $this->assertSame($actual, $this->clientCharset($manager->getReadConnection()));

            return;
        }

        $this->assertRefused(static fn () => $manager->getReadConnection()->fetchAll('SELECT 1'), $actual);
    }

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
        }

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

    private function assertPayloadStaysOneIdentifier(Connection $connection): void
    {
        try {
            (new QueryBuilder($connection))->table('product')->orderBy(self::PAYLOAD)->get();
            self::fail('The crafted column must be one unknown column');
        } catch (PDOException $e) {
            // The whole value stayed one identifier: DESC is part of the unknown column name, not SQL
            $this->assertStringContainsString('Unknown column', $e->getMessage());
            $this->assertStringContainsString('DESC#', $e->getMessage());
        }
    }

    /**
     * @param callable(): mixed $operation
     */
    private function assertRefused(callable $operation, string $charset): void
    {
        try {
            $operation();
        } catch (ConnectionException $e) {
            $this->assertStringContainsString($charset, $e->getMessage());
            $this->assertStringContainsString('utf8mb4', $e->getMessage());

            return;
        } catch (Throwable $e) {
            self::fail(
                sprintf('Expected ConnectionException for %s, got %s: %s', $charset, $e::class, $e->getMessage()),
            );
        }

        self::fail(sprintf('A session with client character set %s must be refused', $charset));
    }

    private function clientCharset(Connection $connection): string
    {
        $value = $connection->query('SELECT @@character_set_client')->fetchColumn();
        $this->assertIsString($value);

        return $value;
    }

    /**
     * @return array<int, mixed>
     */
    private function sessionCharsets(Connection $connection): array
    {
        $row = $connection
            ->query('SELECT @@character_set_client, @@character_set_results, @@collation_connection')
            ->fetch(PDO::FETCH_NUM);
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * The client character set a plain PDO (no SwiftDb) gets with this DSN
     */
    private function plainSessionCharset(string $dsnSuffix): string
    {
        $pdo = new PDO($this->dsn($dsnSuffix), $this->username(), $this->password());
        $statement = $pdo->query('SELECT @@character_set_client');
        $this->assertNotFalse($statement);
        $value = $statement->fetchColumn();
        $this->assertIsString($value);

        return $value;
    }

    private function config(string $dsnSuffix): ConnectionConfig
    {
        return new ConnectionConfig($this->dsn($dsnSuffix), $this->username(), $this->password());
    }

    /**
     * @return array<string, string>
     */
    private function configArray(string $dsnSuffix): array
    {
        return ['dsn' => $this->dsn($dsnSuffix), 'username' => $this->username(), 'password' => $this->password()];
    }

    private function dsn(string $suffix): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST') ?: '127.0.0.1',
            getenv('DB_PORT') ?: '33066',
            getenv('DB_DATABASE') ?: 'methorz_test',
        ) . $suffix;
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

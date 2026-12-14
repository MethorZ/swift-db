<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Security;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionManager;
use MethorZ\SwiftDb\Query\QueryBuilder;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The client character set a session really gets is checked when it opens, wherever it comes from (DSN, server
 * default, init_connect on the server)
 *
 * These cases depend on how the server is configured: against a server that hands out one of the unsafe character
 * sets, the connection must be refused; against any other server it must work unchanged. Not an IntegrationTestCase,
 * whose utf8mb4 connection is itself refused on such a server.
 */
final class ClientCharsetSessionIntegrationTest extends TestCase
{
    use ClientCharsetAssertions;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            new PDO($this->dsn(''), $this->username(), $this->password());
        } catch (PDOException $e) {
            $this->markTestSkipped('Database connection not available: ' . $e->getMessage());
        }
    }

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

        $primary = $this->plainSessionCharset(';charset=utf8mb4');

        if (in_array($primary, self::UNSAFE, true)) {
            // The server overrides the DSN (init_connect): the primary is refused as well
            $this->assertRefused(static fn () => $manager->getWriteConnection()->fetchAll('SELECT 1'), $primary);
        } else {
            $this->assertSame('utf8mb4', $this->clientCharset($manager->getWriteConnection()));
        }

        if (!in_array($actual, self::UNSAFE, true)) {
            $this->assertSame($actual, $this->clientCharset($manager->getReadConnection()));

            return;
        }

        $this->assertRefused(static fn () => $manager->getReadConnection()->fetchAll('SELECT 1'), $actual);
    }
}

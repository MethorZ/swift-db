<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Security;

use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Query\QueryBuilder;
use PDO;
use PDOException;
use Throwable;

/**
 * Shared checks of the client character set tests
 */
trait ClientCharsetAssertions
{
    private const UNSAFE = ['big5', 'cp932', 'gb18030', 'gbk', 'sjis'];

    /**
     * "中" is E4 B8 AD in UTF-8; read as gbk, big5, cp932 or sjis, AD and the next backtick form one character
     */
    private const PAYLOAD = '`中`` DESC#`';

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

    /**
     * @param array<int, mixed> $options
     */
    private function config(string $dsnSuffix, array $options = []): ConnectionConfig
    {
        return new ConnectionConfig($this->dsn($dsnSuffix), $this->username(), $this->password(), $options);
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

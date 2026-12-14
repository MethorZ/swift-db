<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use InvalidArgumentException;
use MethorZ\SwiftDb\Connection\ConnectionConfig;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionConfigTest extends TestCase
{
    public function testConstructor(): void
    {
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'root',
            password: 'secret',
        );

        $this->assertEquals('mysql:host=localhost;dbname=test', $config->dsn);
        $this->assertEquals('root', $config->username);
        $this->assertEquals('secret', $config->password);
    }

    public function testFromArray(): void
    {
        $config = ConnectionConfig::fromArray([
            'dsn' => 'mysql:host=db;dbname=mydb',
            'username' => 'app_user',
            'password' => 'app_pass',
        ]);

        $this->assertEquals('mysql:host=db;dbname=mydb', $config->dsn);
        $this->assertEquals('app_user', $config->username);
        $this->assertEquals('app_pass', $config->password);
    }

    public function testFromArrayWithDefaults(): void
    {
        $config = ConnectionConfig::fromArray([
            'dsn' => 'mysql:host=localhost;dbname=test',
        ]);

        $this->assertEquals('mysql:host=localhost;dbname=test', $config->dsn);
        $this->assertEquals('', $config->username);
        $this->assertEquals('', $config->password);
    }

    public function testFromArrayThrowsExceptionWithoutDsn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DSN is required');

        ConnectionConfig::fromArray([
            'username' => 'user',
        ]);
    }

    /**
     * Client character sets in which 0x60 (backtick) can be the second byte of a multi-byte character:
     * doubling backticks does not keep an identifier quoted there.
     *
     * @return iterable<string, array{string}>
     */
    public static function unsafeCharsets(): iterable
    {
        yield 'gbk' => ['gbk'];
        yield 'upper case GBK' => ['GBK'];
        yield 'gb18030' => ['gb18030'];
        yield 'big5' => ['big5'];
        yield 'sjis' => ['sjis'];
        yield 'cp932' => ['cp932'];
    }

    #[DataProvider('unsafeCharsets')]
    public function testRejectsDsnCharsetWhereBacktickCanBeATrailByte(string $charset): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('utf8mb4');

        new ConnectionConfig("mysql:host=localhost;dbname=test;charset={$charset}", 'root', '');
    }

    #[DataProvider('unsafeCharsets')]
    public function testRejectsUnsafeCharsetInALaterDsnCharsetKey(string $charset): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('utf8mb4');

        new ConnectionConfig("mysql:host=localhost;charset=utf8mb4;dbname=test;charset={$charset}", 'root', '');
    }

    #[DataProvider('unsafeCharsets')]
    public function testRejectsInitCommandSettingUnsafeCharset(string $charset): void
    {
        $this->expectException(InvalidArgumentException::class);

        ConnectionConfig::fromArray([
            'dsn' => 'mysql:host=localhost;dbname=test;charset=utf8mb4',
            'options' => [Mysql::ATTR_INIT_COMMAND => "SET NAMES {$charset}"],
        ]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeDsns(): iterable
    {
        yield 'utf8mb4' => ['mysql:host=localhost;dbname=test;charset=utf8mb4'];
        yield 'latin1' => ['mysql:host=localhost;dbname=test;charset=latin1'];
        yield 'no charset' => ['mysql:host=localhost;dbname=test'];
        yield 'database named like a charset' => ['mysql:host=localhost;dbname=gbk;charset=utf8mb4'];
    }

    #[DataProvider('safeDsns')]
    public function testAcceptsAsciiSafeCharsets(string $dsn): void
    {
        $config = new ConnectionConfig($dsn, 'root', '');

        $this->assertSame($dsn, $config->dsn);
    }

    public function testGetPdoOptionsReturnsDefaults(): void
    {
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'root',
            password: '',
        );

        $options = $config->getPdoOptions();

        $this->assertArrayHasKey(\PDO::ATTR_ERRMODE, $options);
        $this->assertEquals(\PDO::ERRMODE_EXCEPTION, $options[\PDO::ATTR_ERRMODE]);

        $this->assertArrayHasKey(\PDO::ATTR_DEFAULT_FETCH_MODE, $options);
        $this->assertEquals(\PDO::FETCH_ASSOC, $options[\PDO::ATTR_DEFAULT_FETCH_MODE]);

        $this->assertArrayHasKey(\PDO::ATTR_EMULATE_PREPARES, $options);
        $this->assertFalse($options[\PDO::ATTR_EMULATE_PREPARES]);

        $this->assertArrayHasKey(\Pdo\Mysql::ATTR_FOUND_ROWS, $options);
        $this->assertTrue($options[\Pdo\Mysql::ATTR_FOUND_ROWS]);
    }

    public function testGetPdoOptionsMergesCustomOptions(): void
    {
        $config = new ConnectionConfig(
            dsn: 'mysql:host=localhost;dbname=test',
            username: 'root',
            password: '',
            options: [
                \PDO::ATTR_TIMEOUT => 30,
            ],
        );

        $options = $config->getPdoOptions();

        // Custom option should be present
        $this->assertArrayHasKey(\PDO::ATTR_TIMEOUT, $options);
        $this->assertEquals(30, $options[\PDO::ATTR_TIMEOUT]);

        // Default options should still be present
        $this->assertArrayHasKey(\PDO::ATTR_ERRMODE, $options);
    }
}

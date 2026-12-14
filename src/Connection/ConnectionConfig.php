<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

/**
 * Configuration for a single database connection
 */
final readonly class ConnectionConfig
{
    /**
     * Default PDO options for MySQL
     */
    private const DEFAULT_OPTIONS = [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \Pdo\Mysql::ATTR_FOUND_ROWS => true,
    ];

    /**
     * Client character sets in which 0x60 (backtick) and 0x5C (backslash) can be the second byte of a
     * multi-byte character. With them, doubling a backtick does not keep an identifier quoted.
     */
    private const UNSAFE_CHARSETS = ['big5', 'cp932', 'gb18030', 'gbk', 'sjis'];

    /**
     * @param array<int, mixed> $options
     * @throws \InvalidArgumentException When the DSN charset or the init command selects a character set in
     *                                   which identifier quoting is not safe (big5, cp932, gb18030, gbk, sjis)
     */
    public function __construct(
        public string $dsn,
        public string $username,
        public string $password,
        public array $options = [],
    ) {
        self::assertSafeCharset($dsn, $options);
    }

    /**
     * Create from array configuration
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            dsn: isset($config['dsn']) && is_string($config['dsn'])
                ? $config['dsn']
                : throw new \InvalidArgumentException('DSN is required'),
            username: isset($config['username']) && is_string($config['username'])
                ? $config['username']
                : '',
            password: isset($config['password']) && is_string($config['password'])
                ? $config['password']
                : '',
            options: isset($config['options']) && is_array($config['options'])
                ? $config['options']
                : [],
        );
    }

    /**
     * Get merged PDO options with defaults
     *
     * @return array<int, mixed>
     */
    public function getPdoOptions(): array
    {
        return $this->options + self::DEFAULT_OPTIONS;
    }

    /**
     * @param array<int, mixed> $options
     * @throws \InvalidArgumentException When an unsafe client character set is configured
     */
    private static function assertSafeCharset(string $dsn, array $options): void
    {
        $unsafe = implode('|', self::UNSAFE_CHARSETS);
        $sources = [];

        // Every charset key counts: a later one may be the one the driver applies
        if (preg_match_all('/(?:^|[:;])\s*charset\s*=\s*([^;]*)/i', $dsn, $matches) > 0) {
            $sources['DSN charset'] = implode(';', $matches[1]);
        }

        $initCommand = $options[\Pdo\Mysql::ATTR_INIT_COMMAND] ?? null;

        if (is_string($initCommand)) {
            $sources['init command'] = $initCommand;
        }

        foreach ($sources as $source => $value) {
            if (preg_match('/(?<![\w$])(?:' . $unsafe . ')(?![\w$])/i', $value) === 1) {
                throw new \InvalidArgumentException(sprintf(
                    'The %s selects a character set in which SwiftDb cannot quote identifiers safely'
                    . ' (%s). Use utf8mb4.',
                    $source,
                    implode(', ', self::UNSAFE_CHARSETS),
                ));
            }
        }
    }
}

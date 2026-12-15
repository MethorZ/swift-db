<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Repository;

use PDOException;
use PDOStatement;

/**
 * Statement class (PDO::ATTR_STATEMENT_CLASS) whose next execute() fails with a chosen MySQL error
 *
 * Simulates server errors that an SQLite test database cannot raise. The real-server behaviour is covered by the
 * integration tests.
 */
final class FailingStatement extends PDOStatement
{
    public static ?PDOException $failNextExecute = null;

    protected function __construct()
    {
    }

    public static function reset(): void
    {
        self::$failNextExecute = null;
    }

    public static function duplicateEntry(): PDOException
    {
        return self::mysqlError(
            '23000',
            1062,
            "Duplicate entry '11111111-1111-1111-1111-111111111111' for key 'product.idx_uq_uuid'",
        );
    }

    public static function deadlock(): PDOException
    {
        return self::mysqlError('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction');
    }

    public static function mysqlError(string $sqlState, int $code, string $message): PDOException
    {
        $exception = new PDOException(sprintf('SQLSTATE[%s]: %d %s', $sqlState, $code, $message));
        $exception->errorInfo = [$sqlState, $code, $message];

        return $exception;
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    public function execute(?array $params = null): bool
    {
        if (self::$failNextExecute !== null) {
            $failure = self::$failNextExecute;
            self::$failNextExecute = null;

            throw $failure;
        }

        return parent::execute($params);
    }
}

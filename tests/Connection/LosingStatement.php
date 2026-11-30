<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Connection;

use PDOException;
use PDOStatement;

/**
 * Statement class (PDO::ATTR_STATEMENT_CLASS) that can lose the connection while executing
 *
 * Simulates a statement that reached the server but whose reply never arrived.
 */
final class LosingStatement extends PDOStatement
{
    public static int $failNextExecutes = 0;

    public static int $executions = 0;

    protected function __construct()
    {
    }

    public static function reset(): void
    {
        self::$failNextExecutes = 0;
        self::$executions = 0;
    }

    public static function goneAway(): PDOException
    {
        $exception = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $exception->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];

        return $exception;
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    public function execute(?array $params = null): bool
    {
        self::$executions++;

        if (self::$failNextExecutes > 0) {
            self::$failNextExecutes--;

            throw self::goneAway();
        }

        return parent::execute($params);
    }
}

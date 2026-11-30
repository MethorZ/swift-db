<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use PDOException;

/**
 * Classification of driver errors by what they did to the session and its transaction
 *
 * @internal
 */
final class ConnectionErrors
{
    /**
     * Patterns that indicate a connection was lost
     */
    private const GONE_AWAY_PATTERNS = [
        'server has gone away',
        'Lost connection',
        'Error while sending',
        'decryption failed or bad record mac',
        'Connection timed out',
        'Connection refused',
        'Broken pipe',
    ];

    /**
     * MySQL error codes that indicate connection loss (reconnect triggers outside a transaction)
     */
    private const GONE_AWAY_CODES = [
        2006, // CR_SERVER_GONE_ERROR
        2013, // CR_SERVER_LOST
    ];

    /**
     * MySQL error codes that end the session without being reconnect triggers
     */
    private const SESSION_ENDED_CODES = [
        1053, // ER_SERVER_SHUTDOWN
        4031, // ER_CLIENT_INTERACTION_TIMEOUT (wait_timeout disconnect, MySQL 8.0.24+)
    ];

    /**
     * InnoDB errors after which the whole transaction is rolled back while the session stays alive
     */
    private const WHOLE_TRANSACTION_ROLLBACK_CODES = [
        1213, // ER_LOCK_DEADLOCK
        1206, // ER_LOCK_TABLE_FULL (InnoDB marks the whole transaction for rollback)
    ];

    private const ER_LOCK_WAIT_TIMEOUT = 1205;

    private function __construct()
    {
    }

    public static function isConnectionLost(PDOException $e): bool
    {
        if (in_array((int) $e->getCode(), self::GONE_AWAY_CODES, true)) {
            return true;
        }

        if (in_array(self::driverCode($e), self::GONE_AWAY_CODES, true)) {
            return true;
        }

        $message = $e->getMessage();
        foreach (self::GONE_AWAY_PATTERNS as $pattern) {
            if (str_contains($message, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The error ended the session: a reconnect trigger, an inactivity disconnect or a server shutdown
     */
    public static function isSessionEnded(PDOException $e): bool
    {
        return self::isConnectionLost($e) || in_array(self::driverCode($e), self::SESSION_ENDED_CODES, true);
    }

    /**
     * Deadlock or lock table full: InnoDB rolled the whole transaction back, the session is alive
     */
    public static function rollsBackWholeTransaction(PDOException $e): bool
    {
        return in_array(self::driverCode($e), self::WHOLE_TRANSACTION_ROLLBACK_CODES, true);
    }

    /**
     * Lock wait timeout: rolls back only the statement, or the whole transaction under innodb_rollback_on_timeout
     */
    public static function isLockWaitTimeout(PDOException $e): bool
    {
        return self::driverCode($e) === self::ER_LOCK_WAIT_TIMEOUT;
    }

    private static function driverCode(PDOException $e): int
    {
        $code = ($e->errorInfo ?? [])[1] ?? 0;

        return is_int($code) ? $code : 0;
    }
}

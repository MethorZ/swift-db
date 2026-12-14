<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Exception;

use MethorZ\SwiftDb\Connection\ClientCharset;
use Throwable;

/**
 * Exception thrown when database connection fails
 */
class ConnectionException extends DatabaseException
{
    public static function failedToConnect(string $dsn, string $reason): self
    {
        return new self(
            sprintf('Failed to connect to database [%s]: %s', $dsn, $reason),
        );
    }

    public static function connectionLost(string $reason): self
    {
        return new self(
            sprintf('Database connection lost: %s', $reason),
        );
    }

    public static function invalidConfiguration(string $message): self
    {
        return new self(
            sprintf('Invalid database configuration: %s', $message),
        );
    }

    /**
     * The session opened with a client character set in which identifiers cannot be quoted safely
     */
    public static function unsafeClientCharset(string $charset): self
    {
        return new self(sprintf(
            'The database session runs with client character set %s, in which SwiftDb cannot quote identifiers'
            . ' safely (%s). Set charset=utf8mb4 in the DSN; if the server ignores it, change the server\'s'
            . ' character set configuration.',
            $charset,
            implode(', ', ClientCharset::UNSAFE),
        ));
    }

    /**
     * A statement switched the session to such a character set; the previous one was restored
     */
    public static function clientCharsetSwitchRefused(string $charset, ?Throwable $previous = null): self
    {
        return new self(sprintf(
            'A statement switched the client character set to %s, in which SwiftDb cannot quote identifiers safely'
            . ' (%s). The previous client character set was restored. Use utf8mb4.',
            $charset,
            implode(', ', ClientCharset::UNSAFE),
        ), 0, $previous);
    }

    /**
     * The client character set of the session could not be read or restored; the session is not used again
     */
    public static function clientCharsetUnverified(?Throwable $previous = null): self
    {
        return new self(
            'Could not verify the client character set of the database session, so it is not used again. '
            . 'SwiftDb requires a client character set other than ' . implode(', ', ClientCharset::UNSAFE)
            . ' (use utf8mb4).',
            0,
            $previous,
        );
    }
}

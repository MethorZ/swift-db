<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Exception;

use PDOException;
use Throwable;

/**
 * Exception thrown when the database session of an open transaction ended
 *
 * The server discards an uncommitted transaction (and the session state such as named locks, temporary tables and
 * session variables) when its session ends. It also rolls the whole transaction back on a deadlock, and on a lock wait
 * timeout when it runs with innodb_rollback_on_timeout; then the session survives, the original deadlock error is
 * rethrown and this exception refuses the statements after it.
 *
 * The Connection therefore never reconnects or repeats a statement inside a transaction: it throws this exception
 * and refuses every further statement until the caller has called rollback() (or acknowledgeTransactionLoss()), so
 * nothing of a half-written transaction can be autocommitted.
 *
 * isCommitOutcomeUnknown() is true when the session ended while COMMIT was running: the server may or may not have
 * committed the transaction, so the data must be checked before the work is repeated.
 */
final class TransactionLostException extends ConnectionException
{
    private function __construct(
        string $message,
        private readonly bool $commitOutcomeUnknown,
        ?Throwable $previous,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The session ended while a statement of the transaction ran; the statement was not repeated
     *
     * $commitOutcomeUnknown is set when the statement could have committed (COMMIT, an implicitly committing
     * statement such as DDL, CALL, SET, or a statement SwiftDb could not see); then nothing is claimed about the data.
     */
    public static function duringStatement(PDOException $cause, bool $commitOutcomeUnknown = false): self
    {
        if ($commitOutcomeUnknown) {
            return new self(
                sprintf(
                    'Database connection lost inside a transaction while a statement that can commit was running '
                    . '(COMMIT, an implicitly committing statement such as DDL, CALL, SET, or a statement SwiftDb '
                    . 'could not see): %s. Whether the transaction was committed is unknown; check the data before '
                    . 'repeating the work. The statement was not repeated. '
                    . 'Call rollback() before using the connection again.',
                    $cause->getMessage(),
                ),
                true,
                $cause,
            );
        }

        return new self(
            sprintf(
                'Database connection lost inside a transaction: %s. The server rolled the transaction back; '
                . 'nothing of it was committed and the statement was not repeated. '
                . 'Call rollback() before using the connection again.',
                $cause->getMessage(),
            ),
            false,
            $cause,
        );
    }

    /**
     * The session ended while COMMIT ran; the server may or may not have committed the transaction
     */
    public static function duringCommit(PDOException $cause): self
    {
        return new self(
            sprintf(
                'Database connection lost during COMMIT: %s. Whether the transaction was committed is unknown; '
                . 'check the data before repeating the work. Call rollback() before using the connection again.',
                $cause->getMessage(),
            ),
            true,
            $cause,
        );
    }

    /**
     * The server rolled the whole transaction back on a live session: a deadlock, or a lock wait timeout under
     * innodb_rollback_on_timeout. The original error is rethrown to the caller; this record makes every further
     * statement wait for rollback(), because it would otherwise run in autocommit.
     */
    public static function rolledBackByServer(PDOException $cause): self
    {
        return new self(
            sprintf(
                'The server rolled the transaction back: %s. Nothing of it was committed and the statement was not '
                . 'repeated. Call rollback() before using the connection again.',
                $cause->getMessage(),
            ),
            false,
            $cause,
        );
    }

    /**
     * The connection was closed or replaced (disconnect(), reconnect(), connect()) while a transaction was open
     */
    public static function closedInTransaction(): self
    {
        return new self(
            'The database connection was closed while a transaction was open. The server rolled the transaction '
            . 'back; nothing of it was committed. Call rollback() before using the connection again.',
            false,
            null,
        );
    }

    /**
     * A statement was refused because an earlier loss has not been acknowledged yet
     */
    public static function connectionUnusable(self $loss): self
    {
        return new self(
            'The transaction of this database connection was lost and has not been rolled back yet; the statement '
            . 'was refused so that it cannot run outside the transaction. Call rollback() (or '
            . 'acknowledgeTransactionLoss()) first.',
            $loss->commitOutcomeUnknown,
            $loss,
        );
    }

    /**
     * commit() was called after the loss: nothing was sent to the server
     */
    public static function commitRefused(self $loss): self
    {
        return new self(
            $loss->commitOutcomeUnknown
                ? 'commit() refused: the connection was lost while a COMMIT or another statement that can commit '
                    . 'was running; whether the transaction was committed is unknown and nothing was repeated. '
                    . 'Call rollback() first.'
                : 'commit() refused: the transaction of this database connection was lost, nothing was committed. '
                    . 'Call rollback() first.',
            $loss->commitOutcomeUnknown,
            $loss,
        );
    }

    /**
     * True when the session ended during COMMIT, so the server may already have committed the transaction
     */
    public function isCommitOutcomeUnknown(): bool
    {
        return $this->commitOutcomeUnknown;
    }
}

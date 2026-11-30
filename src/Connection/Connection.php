<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Single database connection wrapper with lazy initialization and reconnection support
 *
 * Reconnection only happens outside a transaction. Inside a transaction (begun through this class, directly on the
 * PDO from getPdo(), with SQL, or implied by autocommit switched off) a lost session is never retried or silently
 * replaced, and neither is a statement after the server rolled the transaction back (deadlock). Every further
 * statement, on this class, on the PDO from getPdo() and on statements prepared earlier, is refused with
 * TransactionLostException until rollback(), a ROLLBACK statement or acknowledgeTransactionLoss(), so nothing of a
 * lost transaction can be autocommitted.
 */
final class Connection
{
    private ?GuardedPdo $pdo = null;

    private readonly SessionState $state;

    /**
     * Reconnects per operation before the loss is rethrown
     */
    private const MAX_RECONNECT_ATTEMPTS = 3;

    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly string $name = 'default',
    ) {
        $this->state = new SessionState();
    }

    /**
     * Get the PDO connection (lazy initialization)
     *
     * Statements run directly on the returned PDO are not reconnected, but they are guarded: after a transaction
     * loss the PDO refuses statements until it is rolled back. While a loss is pending no PDO is handed out.
     */
    public function getPdo(): PDO
    {
        $this->state->assertUsable();

        return $this->pdo();
    }

    /**
     * Get the connection name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Check if the connection is established (a session that was seen to end does not count)
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null && $this->pdo->guard()->isCurrent();
    }

    /**
     * Session generation: changes when a session opens and as soon as SwiftDb sees it end (disconnect, a lost
     * connection on any statement); compare for equality only
     *
     * A holder of session state (GET_LOCK, temporary tables, session variables) records the generation after
     * taking it and compares before relying on it, e.g. before committing: a different value means the session that
     * held the state is gone.
     */
    public function getSessionGeneration(): int
    {
        return $this->state->generation();
    }

    /**
     * Changes at every transaction boundary SwiftDb sees (begin, commit, rollback, acknowledged loss); compare for
     * equality only
     */
    public function getTransactionSerial(): int
    {
        return $this->state->transactionSerial();
    }

    /**
     * Check whether a lost transaction is waiting for rollback() or acknowledgeTransactionLoss()
     */
    public function isTransactionLost(): bool
    {
        return $this->state->loss() !== null;
    }

    /**
     * Accept a transaction loss without rollback(): the next statement runs in autocommit. Does nothing when no loss
     * is pending.
     *
     * A dead session is discarded (the next statement opens a new one). After a server-side rollback (deadlock, lock
     * wait timeout) the live session is kept, so its session state survives, and receives a ROLLBACK.
     */
    public function acknowledgeTransactionLoss(): void
    {
        if ($this->state->loss() === null) {
            return;
        }

        if ($this->pdo !== null && $this->state->lossKeepsSession() && $this->pdo->guard()->isCurrent()) {
            $this->pdo->rollBack();

            return;
        }

        $this->state->clearLoss();

        if ($this->pdo !== null && !$this->pdo->guard()->isCurrent()) {
            $this->pdo = null;
        }
    }

    /**
     * Establish the connection
     *
     * Replacing a session with an open transaction counts as a transaction loss.
     */
    public function connect(): void
    {
        $this->closeSession();

        try {
            $this->pdo = new GuardedPdo(
                $this->state,
                $this->config->dsn,
                $this->config->username,
                $this->config->password,
                $this->config->getPdoOptions(),
            );
        } catch (PDOException $e) {
            throw ConnectionException::failedToConnect($this->config->dsn, $e->getMessage());
        }
    }

    /**
     * Disconnect from the database
     *
     * Closing a session with an open transaction counts as a transaction loss: the server rolls it back, and further
     * statements are refused until rollback() or acknowledgeTransactionLoss().
     */
    public function disconnect(): void
    {
        $this->closeSession();
    }

    /**
     * Reconnect to the database
     */
    public function reconnect(): void
    {
        $this->disconnect();
        $this->connect();
    }

    /**
     * Execute an operation with automatic reconnection on connection loss
     *
     * Outside a transaction a lost connection is reconnected and the operation repeated (at most
     * MAX_RECONNECT_ATTEMPTS times). Inside a transaction it is never repeated: the transaction counts as lost and
     * TransactionLostException is thrown. Only pass operations that are safe to repeat (reads, prepares).
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function executeWithReconnect(callable $operation): mixed
    {
        return $this->run(null, $operation, true);
    }

    /**
     * Execute an operation without reconnection, but with transaction-loss detection
     *
     * For statements that must not be repeated (writes, whose effect may already be applied when the reply is lost).
     * Outside a transaction any error is rethrown unchanged; inside a transaction a lost session marks the
     * transaction lost and throws TransactionLostException, a server-side rollback marks it lost and rethrows.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function executeWithoutReconnect(callable $operation): mixed
    {
        return $this->run(null, $operation, false);
    }

    /**
     * Check if the exception indicates a lost connection
     */
    public function isConnectionLost(PDOException $e): bool
    {
        return ConnectionErrors::isConnectionLost($e);
    }

    /**
     * Begin a transaction
     */
    public function beginTransaction(): bool
    {
        return $this->getPdo()->beginTransaction();
    }

    /**
     * Commit a transaction
     *
     * Never reports success for a lost transaction: after a loss it throws without sending anything, and a session
     * that ends during COMMIT throws TransactionLostException with isCommitOutcomeUnknown() (the COMMIT is not
     * repeated).
     */
    public function commit(): bool
    {
        $loss = $this->state->loss();

        if ($loss !== null) {
            throw TransactionLostException::commitRefused($loss);
        }

        return $this->pdo()->commit();
    }

    /**
     * Rollback a transaction
     *
     * After a transaction loss the server has already discarded the transaction: rollback() acknowledges the loss
     * and returns true instead of failing (so it never masks the original error in a catch block). After a lost
     * session the next statement opens a new one; after a deadlock the live session is kept.
     */
    public function rollback(): bool
    {
        if ($this->state->loss() !== null) {
            $this->acknowledgeTransactionLoss();

            return true;
        }

        return $this->pdo()->rollBack();
    }

    /**
     * Check if a transaction is active
     *
     * Also true while a lost transaction waits for rollback(), so cleanup code of the form
     * "if (inTransaction()) rollback()" releases it.
     */
    public function inTransaction(): bool
    {
        if ($this->state->loss() !== null) {
            return true;
        }

        return $this->pdo !== null && $this->pdo->guard()->isCurrent() && $this->pdo->inTransaction();
    }

    /**
     * Get the last inserted ID
     */
    public function lastInsertId(?string $name = null): string|false
    {
        return $this->getPdo()->lastInsertId($name);
    }

    /**
     * Prepare a SQL statement with automatic reconnection on connection loss
     *
     * Preparing never runs the statement, so a prepare that loses the connection is always reconnected and repeated
     * (outside a transaction). The returned statement stays guarded when it is executed later.
     */
    public function prepare(string $sql): PDOStatement
    {
        return $this->run($sql, function () use ($sql): PDOStatement {
            $stmt = $this->getPdo()->prepare($sql);

            if ($stmt === false) {
                throw new PDOException('Failed to prepare statement: ' . $sql);
            }

            return $stmt;
        }, true, static fn (): bool => false);
    }

    /**
     * Execute a raw SQL query and return the statement (for SELECT without parameters)
     *
     * For parameterized queries, use prepare() + execute() or the convenience
     * methods execute(), fetchOne(), fetchAll() instead.
     *
     * Outside a transaction a lost reply is only answered by reconnecting and repeating the statement when it
     * clearly only reads (SELECT, SHOW, DESCRIBE, EXPLAIN, TABLE, VALUES without INTO, ANALYZE or lock functions);
     * any other statement is sent once and the PDOException is rethrown.
     */
    public function query(string $sql): PDOStatement
    {
        return $this->run($sql, function () use ($sql): PDOStatement {
            $stmt = $this->getPdo()->query($sql);

            if ($stmt === false) {
                throw new PDOException('Failed to execute query: ' . $sql);
            }

            return $stmt;
        }, true, static fn (): bool => true);
    }

    /**
     * Execute a parameterized statement and return the number of affected rows
     *
     * Convenience method for INSERT, UPDATE, DELETE operations.
     *
     * Outside a transaction a connection that is already lost when the statement is prepared is reconnected (with
     * native prepares the statement has not reached the server yet). A connection lost while the statement executes
     * is not repeated, because the server may already have applied the write: the PDOException is rethrown.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->prepare($sql);

        return $this->run($sql, static function () use ($stmt, $params): int {
            $stmt->execute($params);

            return $stmt->rowCount();
        }, false);
    }

    /**
     * Execute a parameterized SELECT and return the first row or null
     *
     * Retry outside a transaction as for query(); a statement whose prepare lost the connection never ran and is
     * always repeated.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $sent = false;

        return $this->run($sql, function () use ($sql, $params, &$sent): ?array {
            $sent = false;
            $stmt = $this->getPdo()->prepare($sql);

            if ($stmt === false) {
                throw new PDOException('Failed to prepare statement: ' . $sql);
            }

            $sent = true;
            $stmt->execute($params);

            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result === false) {
                return null;
            }

            /** @var array<string, mixed> $result */
            return $result;
        }, true, static function () use (&$sent): bool {
            return $sent;
        });
    }

    /**
     * Execute a parameterized SELECT and return all matching rows
     *
     * Retry outside a transaction as for fetchOne().
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $sent = false;

        return $this->run($sql, function () use ($sql, $params, &$sent): array {
            $sent = false;
            $stmt = $this->getPdo()->prepare($sql);

            if ($stmt === false) {
                throw new PDOException('Failed to prepare statement: ' . $sql);
            }

            $sent = true;
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }, true, static function () use (&$sent): bool {
            return $sent;
        });
    }

    /**
     * Run an operation with transaction-loss detection, reconnecting outside a transaction when $retry is set
     *
     * A ROLLBACK statement while a loss is pending acknowledges the loss first. With $statementSent the retry is
     * fail-closed: a lost connection is only answered by repeating the operation when the statement had not been
     * sent for execution yet (the prepare failed) or when it clearly only reads. Without it (executeWithReconnect())
     * the caller has declared the operation safe to repeat.
     *
     * @template T
     *
     * @param callable(): T $operation
     * @param (callable(): bool)|null $statementSent
     *
     * @return T
     */
    private function run(?string $sql, callable $operation, bool $retry, ?callable $statementSent = null): mixed
    {
        if ($this->state->loss() !== null && SqlInspector::isRollback($sql)) {
            $this->rollback();
        }

        $reconnects = 0;

        while (true) {
            $this->state->assertUsable();
            $guard = $this->pdo()->guard();
            $mayHaveTransaction = $guard->mayHaveTransaction();

            try {
                return $operation();
            } catch (PDOException $e) {
                $loss = $guard->lossFor($e, $mayHaveTransaction, $sql, true);

                if ($loss !== null) {
                    throw $loss;
                }

                if ($mayHaveTransaction || $this->state->loss() !== null) {
                    throw $e;
                }

                $repeatable = $statementSent === null || !$statementSent() || SqlInspector::isRetryableRead($sql);

                if (
                    $retry
                    && $repeatable
                    && $reconnects < self::MAX_RECONNECT_ATTEMPTS
                    && ConnectionErrors::isConnectionLost($e)
                ) {
                    $reconnects++;
                    $this->reconnect();

                    continue;
                }

                throw $e;
            }
        }
    }

    /**
     * The current session's PDO; a session that was seen to end is replaced lazily
     */
    private function pdo(): GuardedPdo
    {
        if ($this->pdo === null || !$this->pdo->guard()->isCurrent()) {
            $this->pdo = null;
            $this->connect();
        }

        /** @var GuardedPdo */
        return $this->pdo;
    }

    /**
     * Closes the current session; an open transaction on it counts as lost
     */
    private function closeSession(): void
    {
        if ($this->pdo === null) {
            return;
        }

        $guard = $this->pdo->guard();

        if ($guard->isCurrent()) {
            if ($this->state->loss() === null && $guard->inTransaction()) {
                $this->state->recordLoss(TransactionLostException::closedInTransaction(), false, $guard->generation());
            }

            $this->state->sessionEnded();
        }

        $this->pdo = null;
    }
}

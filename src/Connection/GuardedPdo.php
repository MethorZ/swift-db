<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use PDO;
use PDOException;
use PDOStatement;

/**
 * The PDO a Connection hands out: every way into the session is guarded
 *
 * After a transaction loss it refuses statements, transaction starts and commits (TransactionLostException) until
 * the loss is acknowledged by rollBack(), a ROLLBACK statement or the Connection. Failures are recorded as they
 * happen, also for statements run directly on this PDO and for statements it prepared (GuardedStatement, unless
 * the configuration sets its own PDO::ATTR_STATEMENT_CLASS or uses PDO::ATTR_PERSISTENT). Behaves like PDO otherwise.
 *
 * @internal
 */
final class GuardedPdo extends PDO
{
    private readonly SessionGuard $guard;

    private ?bool $rollbackOnTimeout = null;

    /**
     * @param array<int, mixed> $options
     */
    public function __construct(
        SessionState $state,
        string $dsn,
        ?string $username,
        ?string $password,
        array $options,
    ) {
        parent::__construct($dsn, $username, $password, $options);

        $this->guard = new SessionGuard($state, $state->advanceGeneration());
        $this->guard->attach($this, $this->autocommitOffAtConnect());

        // PDO refuses a statement class on persistent connections
        $persistent = (bool) ($options[PDO::ATTR_PERSISTENT] ?? false);

        if (!array_key_exists(PDO::ATTR_STATEMENT_CLASS, $options) && !$persistent) {
            parent::setAttribute(PDO::ATTR_STATEMENT_CLASS, [GuardedStatement::class, [$this->guard]]);
        }
    }

    /**
     * @internal
     */
    public function guard(): SessionGuard
    {
        return $this->guard;
    }

    public function exec(string $statement): int|false
    {
        if ($this->acknowledgesLoss($statement)) {
            return 0;
        }

        /** @var int|false */
        return $this->guarded($statement, true, fn (): int|false => parent::exec($statement));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->acknowledgesLoss($query);

        /** @var PDOStatement|false */
        return $this->guarded(
            $query,
            true,
            fn (): PDOStatement|false => $fetchMode === null
                ? parent::query($query)
                : parent::query($query, $fetchMode, ...$fetchModeArgs),
        );
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->guard->state()->loss() !== null && SqlInspector::isRollback($query)) {
            // Runs as an acknowledgement when executed (GuardedStatement)
            return parent::prepare($query, $options);
        }

        /** @var PDOStatement|false */
        return $this->guarded($query, false, fn (): PDOStatement|false => parent::prepare($query, $options));
    }

    public function beginTransaction(): bool
    {
        /** @var bool */
        return $this->guarded('START TRANSACTION', true, fn (): bool => parent::beginTransaction());
    }

    /**
     * Never reports success for a lost transaction; a session that ends during COMMIT has an unknown outcome
     */
    public function commit(): bool
    {
        $this->guard->assertUsable();

        try {
            $committed = parent::commit();
        } catch (PDOException $e) {
            throw $this->guard->lossFor($e, true, 'COMMIT', true, true) ?? $e;
        }

        $this->guard->succeeded('COMMIT');

        return $committed;
    }

    /**
     * Rolls back, or acknowledges a transaction loss
     *
     * After a loss of this session the server has already discarded the transaction: the loss is cleared and true
     * returned (a live session after a deadlock also receives the ROLLBACK). A session that ends during the ROLLBACK
     * has discarded the transaction as well, so that also returns true.
     */
    public function rollBack(): bool
    {
        $state = $this->guard->state();

        if ($state->loss() !== null && $state->lossGeneration() === $this->guard->generation()) {
            $keepSession = $state->lossKeepsSession() && $this->guard->isCurrent();
            $state->clearLoss();

            if ($keepSession && parent::inTransaction()) {
                $this->rollBackEndingSession();
            }

            return true;
        }

        $state->assertUsable();

        return $this->rollBackEndingSession() ?? true;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $set = parent::setAttribute($attribute, $value);

        if ($set && $attribute === PDO::ATTR_AUTOCOMMIT && $this->isMysql()) {
            $this->guard->setAutocommitOff(!(bool) $value);
        }

        return $set;
    }

    /**
     * innodb_rollback_on_timeout of this session (read once); true when it cannot be read
     *
     * @internal
     */
    public function rollsBackOnLockWaitTimeout(): bool
    {
        if ($this->rollbackOnTimeout !== null) {
            return $this->rollbackOnTimeout;
        }

        try {
            $stmt = parent::query('SELECT @@innodb_rollback_on_timeout');
            $value = $stmt === false ? false : $stmt->fetchColumn();
        } catch (PDOException) {
            return true;
        }

        if (!is_numeric($value)) {
            return true;
        }

        return $this->rollbackOnTimeout = (int) $value === 1;
    }

    /**
     * parent::rollBack(), treating a session that ends meanwhile as rolled back
     */
    private function rollBackEndingSession(): ?bool
    {
        try {
            $rolledBack = parent::rollBack();
        } catch (PDOException $e) {
            if (!ConnectionErrors::isSessionEnded($e)) {
                throw $e;
            }

            if ($this->guard->isCurrent()) {
                $this->guard->state()->sessionEnded();
            }

            return null;
        }

        $this->guard->succeeded('ROLLBACK');

        return $rolledBack;
    }

    /**
     * A ROLLBACK statement after a transaction loss acknowledges the loss
     */
    private function acknowledgesLoss(string $sql): bool
    {
        if ($this->guard->state()->loss() === null || !SqlInspector::isRollback($sql)) {
            return false;
        }

        $this->rollBack();

        return true;
    }

    /**
     * @param callable(): mixed $operation
     */
    private function guarded(string $sql, bool $statementSent, callable $operation): mixed
    {
        $this->guard->assertUsable();
        $mayHaveTransaction = $this->guard->mayHaveTransaction();

        try {
            $result = $operation();
        } catch (PDOException $e) {
            throw $this->guard->lossFor($e, $mayHaveTransaction, $sql, $statementSent) ?? $e;
        }

        if ($result !== false && $statementSent) {
            $this->guard->succeeded($sql);
        }

        return $result;
    }

    private function autocommitOffAtConnect(): bool
    {
        return $this->isMysql() && !(bool) parent::getAttribute(PDO::ATTR_AUTOCOMMIT);
    }

    private function isMysql(): bool
    {
        return parent::getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }
}

<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use MethorZ\SwiftDb\Exception\TransactionLostException;
use PDOException;
use WeakReference;

/**
 * Guard of one database session: refuses statements after a transaction loss and records losses as they fail
 *
 * Shared by the GuardedPdo of the session and its GuardedStatements. It references the PDO only weakly, so it
 * never keeps a closed session open.
 *
 * @internal
 */
final class SessionGuard
{
    /** @var WeakReference<GuardedPdo>|null */
    private ?WeakReference $pdo = null;

    private bool $autocommitOff = false;

    private ?PDOException $lastFailure = null;

    private ?TransactionLostException $lastLoss = null;

    public function __construct(
        private readonly SessionState $state,
        private readonly int $generation,
    ) {
    }

    public function attach(GuardedPdo $pdo, bool $autocommitOff): void
    {
        $this->pdo = WeakReference::create($pdo);
        $this->autocommitOff = $autocommitOff;
    }

    public function state(): SessionState
    {
        return $this->state;
    }

    public function pdo(): ?GuardedPdo
    {
        return $this->pdo?->get();
    }

    public function generation(): int
    {
        return $this->generation;
    }

    /**
     * This is the Connection's current session (not one that was closed, lost or replaced)
     */
    public function isCurrent(): bool
    {
        return $this->generation === $this->state->generation();
    }

    public function assertUsable(): void
    {
        $this->state->assertUsable();
    }

    /**
     * Uncommitted work may exist: an open transaction, or autocommit switched off (every statement joins one)
     */
    public function mayHaveTransaction(): bool
    {
        return $this->autocommitOff || $this->inTransaction();
    }

    /**
     * An open transaction on this session (PDO keeps the last server status of a dead session)
     */
    public function inTransaction(): bool
    {
        $pdo = $this->pdo();

        return $pdo !== null && $pdo->inTransaction();
    }

    public function setAutocommitOff(bool $off): void
    {
        $this->autocommitOff = $off;
    }

    /**
     * Records what a failed operation did to the session and its transaction
     *
     * Returns the TransactionLostException to throw instead of the error when the session of a transaction ended;
     * null when the original error is to be rethrown (a server-side rollback is recorded, but rethrown as is, so
     * deadlock handling keeps working). Repeated calls for the same error return the first answer.
     *
     * @param bool $statementSent false when the statement cannot have run (prepare), so it cannot have committed
     */
    public function lossFor(
        PDOException $e,
        bool $mayHaveTransaction,
        ?string $sql,
        bool $statementSent,
        bool $duringCommit = false,
    ): ?TransactionLostException {
        if ($e === $this->lastFailure) {
            return $this->lastLoss;
        }

        $this->lastFailure = $e;
        $this->lastLoss = $this->classify($e, $mayHaveTransaction, $sql, $statementSent, $duringCommit);

        return $this->lastLoss;
    }

    /**
     * Records the success of a statement: transaction boundaries and autocommit changes
     */
    public function succeeded(?string $sql): void
    {
        if (SqlInspector::isTransactionBoundary($sql)) {
            $this->state->advanceTransactionSerial();
        }

        $autocommit = SqlInspector::autocommitAfter($sql);

        if ($autocommit !== null) {
            $this->autocommitOff = !$autocommit;
        }
    }

    private function classify(
        PDOException $e,
        bool $mayHaveTransaction,
        ?string $sql,
        bool $statementSent,
        bool $duringCommit,
    ): ?TransactionLostException {
        if (!$this->isCurrent()) {
            // A session that already ended or was replaced: its failures say nothing about the current one
            return null;
        }

        if (ConnectionErrors::isSessionEnded($e)) {
            $this->state->sessionEnded();

            if (!$mayHaveTransaction) {
                return null;
            }

            $loss = match (true) {
                $duringCommit => TransactionLostException::duringCommit($e),
                $statementSent && !SqlInspector::cannotCommit($sql)
                    => TransactionLostException::duringStatement($e, true),
                default => TransactionLostException::duringStatement($e),
            };
            $this->state->recordLoss($loss, false, $this->generation);

            return $loss;
        }

        if ($mayHaveTransaction && $this->rolledBackWholeTransaction($e)) {
            $this->state->recordLoss(TransactionLostException::rolledBackByServer($e), true, $this->generation);
        }

        return null;
    }

    private function rolledBackWholeTransaction(PDOException $e): bool
    {
        if (ConnectionErrors::rollsBackWholeTransaction($e)) {
            return true;
        }

        if (!ConnectionErrors::isLockWaitTimeout($e)) {
            return false;
        }

        // Without the session the setting cannot be read: assume the transaction was rolled back
        return $this->pdo()?->rollsBackOnLockWaitTimeout() ?? true;
    }
}

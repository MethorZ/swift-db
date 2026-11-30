<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use MethorZ\SwiftDb\Exception\TransactionLostException;

/**
 * Session and transaction-loss state of one Connection, shared with the PDO and statements it hands out
 *
 * Holds no reference to the Connection or a PDO, so closing a session never waits for the garbage collector.
 *
 * @internal
 */
final class SessionState
{
    private int $generation = 0;

    private int $transactionSerial = 0;

    private ?TransactionLostException $loss = null;

    private bool $lossKeepsSession = false;

    private int $lossGeneration = 0;

    /**
     * Changes when a session opens and as soon as one is seen to end
     */
    public function generation(): int
    {
        return $this->generation;
    }

    public function advanceGeneration(): int
    {
        return ++$this->generation;
    }

    /**
     * Changes at every transaction boundary SwiftDb sees (begin, commit, rollback, acknowledged loss)
     */
    public function transactionSerial(): int
    {
        return $this->transactionSerial;
    }

    public function advanceTransactionSerial(): void
    {
        $this->transactionSerial++;
    }

    public function loss(): ?TransactionLostException
    {
        return $this->loss;
    }

    /**
     * The pending loss is a server-side rollback on a session that is still alive
     */
    public function lossKeepsSession(): bool
    {
        return $this->lossKeepsSession;
    }

    /**
     * Generation of the session the pending loss happened on
     */
    public function lossGeneration(): int
    {
        return $this->lossGeneration;
    }

    /**
     * Records a loss unless one is already pending (the first loss is the one the caller must handle)
     */
    public function recordLoss(TransactionLostException $loss, bool $keepsSession, int $generation): void
    {
        if ($this->loss !== null) {
            return;
        }

        $this->loss = $loss;
        $this->lossKeepsSession = $keepsSession;
        $this->lossGeneration = $generation;
    }

    /**
     * The current session ended (lost or closed): a new generation, and a pending loss can no longer keep it
     */
    public function sessionEnded(): void
    {
        $this->generation++;
        $this->lossKeepsSession = false;
    }

    public function clearLoss(): void
    {
        $this->loss = null;
        $this->lossKeepsSession = false;
        $this->transactionSerial++;
    }

    public function assertUsable(): void
    {
        if ($this->loss !== null) {
            throw TransactionLostException::connectionUnusable($this->loss);
        }
    }
}

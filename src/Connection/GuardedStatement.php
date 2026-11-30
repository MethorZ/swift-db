<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use PDOException;
use PDOStatement;

/**
 * Statement class of a GuardedPdo: a statement prepared earlier and executed later is guarded like any other
 *
 * @internal
 */
final class GuardedStatement extends PDOStatement
{
    protected function __construct(private readonly SessionGuard $guard)
    {
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    public function execute(?array $params = null): bool
    {
        $sql = $this->queryString;

        if ($this->guard->state()->loss() !== null && SqlInspector::isRollback($sql)) {
            $pdo = $this->guard->pdo();

            if ($pdo !== null) {
                return $pdo->rollBack();
            }

            $this->guard->state()->clearLoss();

            return true;
        }

        $this->guard->assertUsable();
        $mayHaveTransaction = $this->guard->mayHaveTransaction();

        try {
            $executed = parent::execute($params);
        } catch (PDOException $e) {
            throw $this->guard->lossFor($e, $mayHaveTransaction, $sql, true) ?? $e;
        }

        if ($executed) {
            $this->guard->succeeded($sql);
        }

        return $executed;
    }
}

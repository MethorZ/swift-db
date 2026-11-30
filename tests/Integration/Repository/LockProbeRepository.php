<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration\Repository;

/**
 * Product repository that exposes the deadlock retry for lock tests
 */
final class LockProbeRepository extends ProductRepository
{
    /**
     * @template TResult
     *
     * @param callable(): TResult $operation
     *
     * @return TResult
     */
    public function retrying(callable $operation): mixed
    {
        return $this->executeWithDeadlockRetry($operation);
    }

    /**
     * @param array<mixed> $params
     */
    public function run(string $sql, array $params = []): int
    {
        return $this->execute($sql, $params);
    }
}

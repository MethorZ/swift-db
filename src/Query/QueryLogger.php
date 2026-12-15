<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Query;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Query logger for debugging and monitoring
 *
 * Bound parameter values often hold personal data or secrets (passwords, tokens), so they are replaced with
 * '[REDACTED]' unless $logParameters is enabled. Enable it only in development.
 *
 * The queries kept in memory (getQueries() and the statistics built on them) are limited to the newest $maxQueries,
 * so a long-running worker does not grow without bound. Every query still reaches the PSR-3 logger.
 */
final class QueryLogger
{
    /**
     * @var array<int, array{sql: string, params: array<mixed>, duration: float, time: float}>
     */
    private array $queries = [];

    public const int DEFAULT_MAX_QUERIES = 1000;

    private const REDACTED = '[REDACTED]';

    private bool $enabled = true;

    /**
     * @param bool $logParameters Log bound parameter values in clear text (default: redacted)
     * @param int $maxQueries Number of newest queries kept in memory; 0 keeps none (the PSR-3 logger still gets all)
     * @throws InvalidArgumentException When $maxQueries is negative
     */
    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $logParameters = false,
        private readonly int $maxQueries = self::DEFAULT_MAX_QUERIES,
    ) {
        if ($maxQueries < 0) {
            throw new InvalidArgumentException('maxQueries must not be negative, got ' . $maxQueries . '.');
        }
    }

    /**
     * Enable query logging
     */
    public function enable(): void
    {
        $this->enabled = true;
    }

    /**
     * Disable query logging
     */
    public function disable(): void
    {
        $this->enabled = false;
    }

    /**
     * Check if logging is enabled
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Log a query execution
     *
     * @param array<mixed> $params
     */
    public function log(string $sql, array $params, float $duration): void
    {
        if (!$this->enabled) {
            return;
        }

        if (!$this->logParameters) {
            $params = array_map(static fn (mixed $value): string => self::REDACTED, $params);
        }

        if ($this->maxQueries > 0) {
            $this->queries[] = [
                'sql' => $sql,
                'params' => $params,
                'duration' => $duration,
                'time' => microtime(true),
            ];

            if (count($this->queries) > $this->maxQueries) {
                array_shift($this->queries);
            }
        }

        $this->logger->debug('Query executed', [
            'sql' => $sql,
            'params' => $params,
            'duration_ms' => round($duration * 1000, 2),
        ]);
    }

    /**
     * Get all logged queries
     *
     * @return array<int, array{sql: string, params: array<mixed>, duration: float, time: float}>
     */
    public function getQueries(): array
    {
        return $this->queries;
    }

    /**
     * Get the total number of queries
     */
    public function getQueryCount(): int
    {
        return count($this->queries);
    }

    /**
     * Get the total execution time of all queries
     */
    public function getTotalTime(): float
    {
        return array_sum(array_column($this->queries, 'duration'));
    }

    /**
     * Get the slowest query
     *
     * @return array{sql: string, params: array<mixed>, duration: float, time: float}|null
     */
    public function getSlowestQuery(): ?array
    {
        if (empty($this->queries)) {
            return null;
        }

        $slowest = null;
        foreach ($this->queries as $query) {
            if ($slowest === null || $query['duration'] > $slowest['duration']) {
                $slowest = $query;
            }
        }

        return $slowest;
    }

    /**
     * Get queries slower than the given threshold (in seconds)
     *
     * @return array<int, array{sql: string, params: array<mixed>, duration: float, time: float}>
     */
    public function getSlowQueries(float $thresholdSeconds = 1.0): array
    {
        return array_filter(
            $this->queries,
            fn (array $query) => $query['duration'] >= $thresholdSeconds,
        );
    }

    /**
     * Clear all logged queries
     */
    public function clear(): void
    {
        $this->queries = [];
    }

    /**
     * Get a summary of the logged queries
     *
     * @return array{count: int, total_time_ms: float, avg_time_ms: float, slowest_ms: float|null}
     */
    public function getSummary(): array
    {
        $count = $this->getQueryCount();
        $totalTime = $this->getTotalTime();
        $slowest = $this->getSlowestQuery();

        return [
            'count' => $count,
            'total_time_ms' => round($totalTime * 1000, 2),
            'avg_time_ms' => $count > 0 ? round(($totalTime / $count) * 1000, 2) : 0.0,
            'slowest_ms' => $slowest !== null ? round($slowest['duration'] * 1000, 2) : null,
        ];
    }
}

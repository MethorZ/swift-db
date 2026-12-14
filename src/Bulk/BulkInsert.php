<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Bulk;

use DateTimeInterface;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Entity\EntityInterface;
use MethorZ\SwiftDb\Exception\QueryException;
use MethorZ\SwiftDb\Query\Grammar;
use MethorZ\SwiftDb\Query\QueryLogger;
use PDOException;
use Throwable;

/**
 * High-performance bulk insert with batching support
 *
 * Builds multi-row INSERT statements for maximum performance:
 * INSERT INTO table (a, b, c) VALUES (1, 2, 3), (4, 5, 6), (7, 8, 9)...
 */
class BulkInsert
{
    /**
     * @var array<string>
     */
    protected array $columns = [];

    /**
     * @var array<string>
     */
    protected array $valueSets = [];

    /**
     * @var array<mixed>
     */
    protected array $params = [];

    protected int $pendingCount = 0;

    protected int $totalAffected = 0;

    protected bool $ignoreErrors = false;

    /**
     * Transaction the pending rows were added in (see transactionContext()); null while nothing is pending
     */
    private ?string $pendingContext = null;

    public function __construct(
        protected readonly Connection $connection,
        protected readonly string $table,
        protected readonly int $batchSize = 1000,
        protected readonly ?QueryLogger $logger = null,
    ) {
    }

    /**
     * Enable INSERT IGNORE mode
     */
    public function ignore(bool $ignore = true): self
    {
        $this->ignoreErrors = $ignore;

        return $this;
    }

    /**
     * Add a row to the batch
     *
     * @param array<string, mixed>|EntityInterface $row
     */
    public function add(array|EntityInterface $row): self
    {
        if ($row instanceof EntityInterface) {
            $row = $row->extract();
        }

        // Initialize columns from first row
        if (empty($this->columns)) {
            $this->columns = array_keys($row);
        }

        // Ensure row has same columns
        $values = [];
        foreach ($this->columns as $column) {
            $value = $row[$column] ?? null;
            $values[] = $this->convertValue($value);
        }

        if ($this->pendingCount === 0) {
            $this->pendingContext = $this->transactionContext();
        }

        // Build placeholders
        $placeholders = array_fill(0, count($values), '?');
        $this->valueSets[] = '(' . implode(', ', $placeholders) . ')';
        $this->params = array_merge($this->params, $values);
        $this->pendingCount++;

        // Auto-flush when batch is full
        if ($this->pendingCount >= $this->batchSize) {
            $this->flush();
        }

        return $this;
    }

    /**
     * Add multiple rows
     *
     * @param array<array<string, mixed>|EntityInterface> $rows
     */
    public function addMany(array $rows): self
    {
        foreach ($rows as $row) {
            $this->add($row);
        }

        return $this;
    }

    /**
     * Execute the pending inserts
     *
     * @return int Number of affected rows
     */
    public function flush(): int
    {
        if ($this->pendingCount === 0) {
            return 0;
        }

        $sql = $this->buildSql();
        $affected = $this->execute($sql, $this->params);

        $this->totalAffected += $affected;
        $this->reset();

        return $affected;
    }

    /**
     * Get the total number of affected rows across all batches
     */
    public function getTotalAffected(): int
    {
        return $this->totalAffected;
    }

    /**
     * Get the number of pending rows (not yet flushed)
     */
    public function getPendingCount(): int
    {
        return $this->pendingCount;
    }

    /**
     * Build the INSERT SQL
     *
     * The table and column names are quoted as single identifiers (backticks escaped), so a row key can never
     * change the statement structure.
     */
    protected function buildSql(): string
    {
        $insert = $this->ignoreErrors ? 'INSERT IGNORE' : 'INSERT';
        $columns = implode(', ', array_map(Grammar::quoteName(...), $this->columns));
        $values = implode(', ', $this->valueSets);

        return "{$insert} INTO " . Grammar::quoteName($this->table) . " ({$columns}) VALUES {$values}";
    }

    /**
     * Execute the SQL
     *
     * @param array<mixed> $params
     */
    protected function execute(string $sql, array $params): int
    {
        $startTime = microtime(true);

        try {
            $stmt = $this->connection->prepare($sql);
            // A batch whose reply was lost may already be applied: never repeated
            $affected = $this->connection->executeWithoutReconnect(static function () use ($stmt, $params): int {
                $stmt->execute($params);

                return $stmt->rowCount();
            });
        } catch (PDOException $e) {
            throw QueryException::executionFailed($sql, $params, $e->getMessage());
        }

        $this->logger?->log($sql, $params, microtime(true) - $startTime);

        return $affected;
    }

    /**
     * Reset the batch state
     */
    protected function reset(): void
    {
        $this->valueSets = [];
        $this->params = [];
        $this->pendingCount = 0;
        $this->pendingContext = null;
    }

    /**
     * Convert a value for database storage
     */
    protected function convertValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value)) {
            return json_encode($value);
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value;
    }

    /**
     * Destructor - a best-effort flush of rows that were never flushed; call flush() explicitly
     *
     * Pending rows are only written in the transaction context they were added in. After a rollback, a commit or a
     * transaction loss (or when a transaction was begun since) they are discarded: writing them now would autocommit
     * them outside their transaction. The destructor never throws (it often runs while another exception unwinds
     * the stack, which it must not replace); a failed flush discards the rows and is written to the error log.
     */
    public function __destruct()
    {
        if ($this->pendingCount === 0) {
            return;
        }

        if ($this->connection->isTransactionLost() || $this->pendingContext !== $this->transactionContext()) {
            $this->reset();

            return;
        }

        try {
            $this->flush();
        } catch (Throwable $e) {
            $discarded = $this->pendingCount;
            $this->reset();
            error_log(sprintf(
                'SwiftDb BulkInsert: %d pending row(s) for `%s` could not be written when the object was destroyed '
                . 'and were discarded (%s: %s). Call flush() explicitly.',
                $discarded,
                $this->table,
                $e::class,
                $e->getMessage(),
            ));
        }
    }

    /**
     * Identifies the transaction rows are added in: none, or the transaction serial of the connection
     */
    private function transactionContext(): string
    {
        return $this->connection->inTransaction()
            ? 'transaction:' . $this->connection->getTransactionSerial()
            : 'autocommit';
    }
}

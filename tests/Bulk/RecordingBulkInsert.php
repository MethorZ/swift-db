<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Bulk;

use MethorZ\SwiftDb\Bulk\BulkInsert;

/**
 * BulkInsert that records its batches instead of sending them to a server
 */
final class RecordingBulkInsert extends BulkInsert
{
    /**
     * Number of placeholders of each executed statement
     *
     * @var list<int>
     */
    public array $executedPlaceholders = [];

    /**
     * @param array<mixed> $params
     */
    protected function execute(string $sql, array $params): int
    {
        $this->executedPlaceholders[] = count($params);

        return intdiv(count($params), max(1, count($this->columns)));
    }

    /**
     * @return array<mixed>
     */
    public function pendingParams(): array
    {
        return $this->params;
    }
}

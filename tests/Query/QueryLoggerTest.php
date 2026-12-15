<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Query;

use MethorZ\SwiftDb\Query\QueryLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;

final class QueryLoggerTest extends TestCase
{
    public function testLogAddsQuery(): void
    {
        $logger = new QueryLogger();

        $this->assertEquals(0, $logger->getQueryCount());

        $logger->log('SELECT * FROM users', [], 0.001);

        $this->assertEquals(1, $logger->getQueryCount());
    }

    public function testLogAddsMultipleQueries(): void
    {
        $logger = new QueryLogger();

        $logger->log('SELECT * FROM users', [], 0.001);
        $logger->log('SELECT * FROM products', [], 0.002);
        $logger->log('SELECT * FROM orders', [], 0.003);

        $this->assertEquals(3, $logger->getQueryCount());
    }

    public function testEnableDisable(): void
    {
        $logger = new QueryLogger();

        $this->assertTrue($logger->isEnabled());

        $logger->disable();
        $this->assertFalse($logger->isEnabled());

        $logger->log('SELECT 1', [], 0.001);
        $this->assertEquals(0, $logger->getQueryCount()); // Not logged

        $logger->enable();
        $this->assertTrue($logger->isEnabled());

        $logger->log('SELECT 1', [], 0.001);
        $this->assertEquals(1, $logger->getQueryCount()); // Logged
    }

    public function testGetQueries(): void
    {
        $logger = new QueryLogger();

        $logger->log('SELECT * FROM users WHERE id = ?', [1], 0.001);

        $queries = $logger->getQueries();

        $this->assertCount(1, $queries);
        $this->assertEquals('SELECT * FROM users WHERE id = ?', $queries[0]['sql']);
        $this->assertEquals(['[REDACTED]'], $queries[0]['params']);
        $this->assertEquals(0.001, $queries[0]['duration']);
    }

    public function testGetTotalTime(): void
    {
        $logger = new QueryLogger();

        $logger->log('SELECT 1', [], 0.001);
        $logger->log('SELECT 2', [], 0.002);
        $logger->log('SELECT 3', [], 0.003);

        $totalTime = $logger->getTotalTime();

        $this->assertEqualsWithDelta(0.006, $totalTime, 0.0001);
    }

    public function testGetSlowestQuery(): void
    {
        $logger = new QueryLogger();

        $logger->log('Fast query', [], 0.001);
        $logger->log('Slow query', [], 0.1);
        $logger->log('Medium query', [], 0.01);

        $slowest = $logger->getSlowestQuery();

        $this->assertNotNull($slowest);
        $this->assertEquals('Slow query', $slowest['sql']);
        $this->assertEquals(0.1, $slowest['duration']);
    }

    public function testGetSlowestQueryReturnsNullWhenEmpty(): void
    {
        $logger = new QueryLogger();

        $this->assertNull($logger->getSlowestQuery());
    }

    public function testGetSlowQueries(): void
    {
        $logger = new QueryLogger();

        $logger->log('Fast query', [], 0.001);
        $logger->log('Slow query 1', [], 1.5);
        $logger->log('Medium query', [], 0.5);
        $logger->log('Slow query 2', [], 2.0);

        $slowQueries = $logger->getSlowQueries(1.0); // Threshold: 1 second

        $this->assertCount(2, $slowQueries);
    }

    public function testClear(): void
    {
        $logger = new QueryLogger();

        $logger->log('Query 1', [], 0.001);
        $logger->log('Query 2', [], 0.002);

        $this->assertEquals(2, $logger->getQueryCount());

        $logger->clear();

        $this->assertEquals(0, $logger->getQueryCount());
    }

    public function testGetSummary(): void
    {
        $logger = new QueryLogger();

        $logger->log('Query 1', [], 0.001);
        $logger->log('Query 2', [], 0.002);
        $logger->log('Query 3', [], 0.003);

        $summary = $logger->getSummary();

        $this->assertEquals(3, $summary['count']);
        $this->assertEqualsWithDelta(6.0, $summary['total_time_ms'], 0.1);
        $this->assertEqualsWithDelta(2.0, $summary['avg_time_ms'], 0.1);
        $this->assertEqualsWithDelta(3.0, $summary['slowest_ms'], 0.1);
    }

    public function testGetSummaryWhenEmpty(): void
    {
        $logger = new QueryLogger();

        $summary = $logger->getSummary();

        $this->assertEquals(0, $summary['count']);
        $this->assertEquals(0.0, $summary['total_time_ms']);
        $this->assertEquals(0.0, $summary['avg_time_ms']);
        $this->assertNull($summary['slowest_ms']);
    }

    public function testConstructorWithPsrLogger(): void
    {
        $psrLogger = new NullLogger();
        $logger = new QueryLogger($psrLogger);

        // Should not throw, just verify it accepts a PSR logger
        $logger->log('SELECT 1', [], 0.001);

        $this->assertEquals(1, $logger->getQueryCount());
    }

    public function testParametersAreRedactedByDefault(): void
    {
        $psrLogger = $this->createCapturingLogger();
        $logger = new QueryLogger($psrLogger);

        $logger->log(
            'UPDATE user SET user_password = :password WHERE user_id = :id',
            ['password' => 'hunter2-secret', 'id' => 7],
            0.001,
        );

        $stored = $logger->getQueries()[0]['params'];
        $this->assertSame(['password' => '[REDACTED]', 'id' => '[REDACTED]'], $stored);

        $this->assertCount(1, $psrLogger->records);
        $context = $psrLogger->records[0]['context'];
        $this->assertSame(['password' => '[REDACTED]', 'id' => '[REDACTED]'], $context['params']);
        $this->assertStringNotContainsString('hunter2-secret', (string) json_encode($psrLogger->records));
        $this->assertStringNotContainsString('hunter2-secret', (string) json_encode($logger->getQueries()));
    }

    public function testParametersAreLoggedWhenExplicitlyEnabled(): void
    {
        $psrLogger = $this->createCapturingLogger();
        $logger = new QueryLogger($psrLogger, logParameters: true);

        $logger->log('SELECT * FROM user WHERE user_id = ?', [7], 0.001);

        $this->assertSame([7], $logger->getQueries()[0]['params']);
        $this->assertSame([7], $psrLogger->records[0]['context']['params']);
    }

    public function testEmptyParametersStayEmpty(): void
    {
        $psrLogger = $this->createCapturingLogger();
        $logger = new QueryLogger($psrLogger);

        $logger->log('SELECT 1', [], 0.001);

        $this->assertSame([], $logger->getQueries()[0]['params']);
        $this->assertSame([], $psrLogger->records[0]['context']['params']);
    }

    public function testStoredQueriesAreCappedAndTheOldestAreDropped(): void
    {
        $logger = new QueryLogger(maxQueries: 3);

        foreach (range(1, 5) as $i) {
            $logger->log('SELECT ' . $i, [], 0.001 * $i);
        }

        $this->assertSame(3, $logger->getQueryCount());
        $this->assertSame(['SELECT 3', 'SELECT 4', 'SELECT 5'], array_column($logger->getQueries(), 'sql'));
    }

    public function testCappedQueriesStillReachThePsrLogger(): void
    {
        $psrLogger = $this->createCapturingLogger();
        $logger = new QueryLogger($psrLogger, maxQueries: 1);

        $logger->log('SELECT 1', [], 0.001);
        $logger->log('SELECT 2', [], 0.001);

        $this->assertSame(1, $logger->getQueryCount());
        $this->assertCount(2, $psrLogger->records);
    }

    public function testZeroMaxQueriesKeepsNothingInMemory(): void
    {
        $psrLogger = $this->createCapturingLogger();
        $logger = new QueryLogger($psrLogger, maxQueries: 0);

        $logger->log('SELECT 1', [], 0.001);

        $this->assertSame([], $logger->getQueries());
        $this->assertCount(1, $psrLogger->records);
    }

    public function testStoredQueriesAreCappedByDefault(): void
    {
        $logger = new QueryLogger();

        foreach (range(1, QueryLogger::DEFAULT_MAX_QUERIES + 10) as $i) {
            $logger->log('SELECT ' . $i, [], 0.0);
        }

        $this->assertSame(QueryLogger::DEFAULT_MAX_QUERIES, $logger->getQueryCount());
    }

    public function testNegativeMaxQueriesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new QueryLogger(maxQueries: -1);
    }

    /**
     * @return AbstractLogger&object{records: list<array{level: mixed, message: string, context: array<mixed>}>}
     */
    private function createCapturingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            /**
             * @param array<mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}

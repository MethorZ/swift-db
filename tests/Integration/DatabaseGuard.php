<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Assert;

/**
 * Decides what an unreachable test database means
 *
 * On a developer machine the integration suite skips when no database is running. On CI (CI=true) a missing database
 * is a broken pipeline, so it fails: a green run must never be one that silently tested nothing.
 */
final class DatabaseGuard
{
    private static ?string $probeResult = null;

    private static bool $probed = false;

    public static function requireReachable(): void
    {
        self::require(self::probe(), self::isCi(getenv('CI')));
    }

    /**
     * @param string|null $error Why the database cannot be reached, null when it can
     */
    public static function require(?string $error, bool $ci): void
    {
        if ($error === null) {
            return;
        }

        $message = 'Database connection not available: ' . $error;

        if ($ci) {
            Assert::fail($message . ' (CI=true: the integration suite must run, not skip)');
        }

        Assert::markTestSkipped($message);
    }

    public static function isCi(string|false $value): bool
    {
        return $value === 'true';
    }

    /**
     * Connect once per process
     */
    private static function probe(): ?string
    {
        if (self::$probed) {
            return self::$probeResult;
        }

        self::$probed = true;

        try {
            new PDO(
                sprintf(
                    'mysql:host=%s;port=%s;dbname=%s',
                    getenv('DB_HOST') ?: '127.0.0.1',
                    getenv('DB_PORT') ?: '33066',
                    getenv('DB_DATABASE') ?: 'methorz_test',
                ),
                getenv('DB_USERNAME') ?: 'methorz',
                getenv('DB_PASSWORD') ?: 'methorz',
            );
        } catch (PDOException $e) {
            self::$probeResult = $e->getMessage();
        }

        return self::$probeResult;
    }
}

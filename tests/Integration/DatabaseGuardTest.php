<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests\Integration;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;
use PHPUnit\Framework\TestCase;

/**
 * An unreachable database must fail the integration suite on CI instead of skipping it silently
 *
 * Needs no database itself.
 */
final class DatabaseGuardTest extends TestCase
{
    public function testAReachableDatabaseNeitherSkipsNorFails(): void
    {
        DatabaseGuard::require(null, true);
        DatabaseGuard::require(null, false);

        $this->addToAssertionCount(1);
    }

    public function testAnUnreachableDatabaseFailsOnCi(): void
    {
        try {
            DatabaseGuard::require('connection refused', true);
        } catch (SkippedWithMessageException) {
            $this->fail('On CI an unreachable database must fail, not skip');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('connection refused', $e->getMessage());

            return;
        }

        $this->fail('An unreachable database must not pass on CI');
    }

    public function testAnUnreachableDatabaseSkipsOutsideCi(): void
    {
        $this->expectException(SkippedWithMessageException::class);
        $this->expectExceptionMessage('connection refused');

        DatabaseGuard::require('connection refused', false);
    }

    public function testOnlyTheStringTrueMeansCi(): void
    {
        $this->assertTrue(DatabaseGuard::isCi('true'));
        $this->assertFalse(DatabaseGuard::isCi('false'));
        $this->assertFalse(DatabaseGuard::isCi('1'));
        $this->assertFalse(DatabaseGuard::isCi(false));
    }
}

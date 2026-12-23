<?php

namespace OpenEMR\Tests\Rector\Fixture;

use PHPUnit\Framework\TestCase;

final class AssertionMessageExpressionTest extends TestCase
{
    private int $attempts = 0;

    public function testDecodes(): void
    {
        $raw = base64_decode('YQ==', true);
        self::assertNotFalse($raw, (string) ++$this->attempts);
        self::assertSame('a', $raw);
    }
}

<?php

namespace OpenEMR\Tests\Rector\Fixture;

use PHPUnit\Framework\TestCase;

final class DecodeAssertionTest extends TestCase
{
    public function testDecodes(): void
    {
        $binary = base64_decode('YWJj', true);
        self::assertIsString($binary);
        $payload = base64_decode('ZGVm', true);
        $this->assertNotFalse($payload, 'payload must be strict-base64');
        self::assertSame('abcdef', $binary . $payload);
    }
}

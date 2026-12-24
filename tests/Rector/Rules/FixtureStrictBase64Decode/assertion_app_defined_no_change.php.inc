<?php

namespace OpenEMR\Tests\Rector\Fixture;

final class AppDefinedAssertion
{
    private int $checks = 0;

    public function decode(): string|false
    {
        $raw = base64_decode('YQ==', true);
        $this->assertNotFalse($raw);

        return $raw;
    }

    private function assertNotFalse(string|false $value): void
    {
        $this->checks++;
    }
}

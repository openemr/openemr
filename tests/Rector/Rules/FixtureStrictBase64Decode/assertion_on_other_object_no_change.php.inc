<?php

namespace OpenEMR\Tests\Rector\Fixture;

function assertedElsewhere(object $checker, string $value): string|false
{
    $raw = base64_decode($value, true);
    $checker->assertIsString($raw);

    return $raw;
}

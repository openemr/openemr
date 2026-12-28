<?php

namespace OpenEMR\Tests\Rector\Fixture;

function unguarded(string $value, bool $flag): string|false
{
    // Returned as-is: the caller may rely on false.
    $raw = base64_decode($value, true);
    $other = $flag ? base64_decode($value, true) : false;
    if ($other === false || $other === '') {
        return false;
    }

    return $raw;
}

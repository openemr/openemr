<?php

namespace OpenEMR\Tests\Rector\Fixture;

function readsVariable(string $value): string
{
    $raw = base64_decode($value, true);
    if ($raw === false) {
        throw new \RuntimeException(var_export($raw, true));
    }

    return $raw;
}

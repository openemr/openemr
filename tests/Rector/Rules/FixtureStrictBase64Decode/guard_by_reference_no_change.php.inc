<?php

namespace OpenEMR\Tests\Rector\Fixture;

function byReference(string $value, string|false &$raw): ?string
{
    $raw = base64_decode($value, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}

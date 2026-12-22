<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOptional(?string $value): ?string
{
    $raw = base64_decode($value, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}

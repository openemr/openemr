<?php

namespace OpenEMR\Tests\Rector\Fixture;

function otherBranchCall(string $value): ?string
{
    $raw = $value === '' ? fallback() : base64_decode($value, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}

function fallback(): string|false
{
    return false;
}

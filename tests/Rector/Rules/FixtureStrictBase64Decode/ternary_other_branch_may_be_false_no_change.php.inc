<?php

namespace OpenEMR\Tests\Rector\Fixture;

function otherBranchMayBeFalse(bool $decode, string $value, string|false $fallback): ?string
{
    $raw = $decode ? base64_decode($value, true) : $fallback;
    if ($raw === false) {
        return null;
    }

    return $raw;
}

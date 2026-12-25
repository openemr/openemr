<?php

namespace OpenEMR\Tests\Rector\Fixture;

function otherBranchString(bool $decode, string $value, string $fallback): ?string
{
    $raw = $decode ? base64_decode($value, true) : $fallback;
    if ($raw === false) {
        return null;
    }

    return $raw;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function otherBranchString(bool $decode, string $value, string $fallback): ?string
{
    try {
        $raw = $decode ? \ParagonIE\ConstantTime\Base64::decode($value, true) : $fallback;
    } catch (\RangeException) {
        return null;
    }
    return $raw;
}

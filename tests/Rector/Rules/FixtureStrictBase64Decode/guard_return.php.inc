<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOrNull(string $value): ?string
{
    // Decode the stored value.
    $raw = base64_decode($value, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOrNull(string $value): ?string
{
    // Decode the stored value.
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode($value, true);
    } catch (\RangeException) {
        return null;
    }
    return $raw;
}

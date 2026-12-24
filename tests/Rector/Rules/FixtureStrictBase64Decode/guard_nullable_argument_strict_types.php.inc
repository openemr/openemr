<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOptional(?string $value): ?string
{
    $raw = base64_decode($value, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}
-----
<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOptional(?string $value): ?string
{
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode($value, true);
    } catch (\RangeException) {
        return null;
    }
    return $raw;
}

<?php

namespace OpenEMR\Tests\Rector\Fixture;

function pureArgument(string $token): ?string
{
    $raw = base64_decode(strtr(substr($token, 3), '-_', '+/'), true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function pureArgument(string $token): ?string
{
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode(strtr(substr($token, 3), '-_', '+/'), true);
    } catch (\RangeException) {
        return null;
    }
    return $raw;
}
